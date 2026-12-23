<?php

namespace App\Console\Commands;

use App\Services\Courier\CourierManager;
use App\Services\Courier\CourierUpdateProcessor;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Webhook fallback: ask the courier for the status of every active, unfinished parcel. */
class ResyncCourierStatus extends Command
{
    protected $signature = 'courier:resync {--limit=300}';

    protected $description = 'Pull current courier status for active parcels and apply changes';

    public function handle(CourierManager $courier, CourierUpdateProcessor $processor, \App\Services\NotificationService $notifications): int
    {
        $shipments = DB::table('shipments as s')->join('orders as o', 'o.id', '=', 's.order_id')
            ->where('s.is_active', true)->whereNull('s.final_at')->whereNotNull('s.consignment_id')
            ->where('s.courier', '!=', \App\Services\Courier\OwnDelivery::COURIER) // our own rider: nothing to ask the courier
            ->orderBy('s.updated_at')->limit((int) $this->option('limit'))
            ->get(['s.id', 's.consignment_id', 's.failed_checks', 'o.order_no']);

        $changed = 0;
        $failed = [];
        $failedIds = [];
        foreach ($shipments as $s) {
            try {
                $update = $courier->driver()->statusByInvoice($s->order_no);
                if (! $update) {
                    continue;
                }
                $eventId = DB::table('courier_events')->insertGetId([
                    'shipment_id' => $s->id, 'courier' => $courier->resolvedName(), 'consignment_id' => $s->consignment_id,
                    'notification_type' => 'resync', 'payload' => json_encode($update->raw ?: ['status' => $update->status]), 'created_at' => now(),
                ]);
                $result = $processor->apply($update, $eventId);
                $changed += in_array($result, ['no_change', 'tracking_note'], true) ? 0 : 1;
            } catch (\Throwable $e) {
                $this->warn("{$s->order_no}: {$e->getMessage()}");
                $failed[] = $s->order_no;
                $failedIds[] = $s->id;
            }
        }

        // No answer three checks in a row: the admins are told about that parcel (owner 2026-12-01). When Steadfast
        // answers for almost nothing (down, or this server blocked), that is Steadfast, not the parcels: one notice to
        // the managers, at most every six hours, and the parcels are not counted against.
        if ($failedIds) {
            $outage = count($failedIds) >= 5 && count($failedIds) * 2 > $shipments->count();
            if ($outage) {
                if (\Illuminate\Support\Facades\Cache::add('courier-outage-told', 1, now()->addHours(6))) {
                    $notifications->send('delivery_issue', __('Steadfast is not answering'), __(':n of :m parcels got no answer at the last check. Their status is not being updated.', ['n' => count($failedIds), 'm' => $shipments->count()]),
                        ['link' => route('issues.index'), 'user_ids' => app(\App\Services\Orders\DeskService::class)->managerIds(), 'group_key' => 'courier-outage']);
                }
            } else {
                DB::table('shipments')->whereIn('id', $failedIds)->update(['failed_checks' => DB::raw('CASE WHEN failed_checks < 255 THEN failed_checks + 1 ELSE 255 END')]);
                foreach (DB::table('shipments')->whereIn('id', $failedIds)->where('failed_checks', CourierUpdateProcessor::TIMES_BEFORE_TELLING)->pluck('id') as $id) {
                    $processor->courierSilent((int) $id);
                }
            }
        }

        $this->info("Checked {$shipments->count()} parcels, {$changed} changed.");
        if ($failed) {
            $this->info('Failed: '.implode(', ', $failed));
        }

        return self::SUCCESS;
    }
}
