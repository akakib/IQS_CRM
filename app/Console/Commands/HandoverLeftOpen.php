<?php

namespace App\Console\Commands;

use App\Services\NotificationService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** At night: a handover still open (Finish not pressed) is told to the manager, so it does not run into the next day. */
class HandoverLeftOpen extends Command
{
    protected $signature = 'handover:left-open';

    protected $description = 'Tell the manager about handovers not finished by night';

    public function handle(NotificationService $notifications): int
    {
        $open = DB::table('handover_sessions as s')->whereNull('s.closed_at')
            ->selectRaw("s.id, s.rider_name, s.started_at, (SELECT COUNT(*) FROM scan_logs l WHERE l.handover_session_id = s.id AND l.result = 'ok') as given")->get();
        foreach ($open as $s) {
            $notifications->send('handover_left_open', __('Handover not finished: :r', ['r' => $s->rider_name ?: __('rider')]),
                __(':n given, started :d. Press Finish so the parcels left go to the next pickup.', ['n' => $s->given, 'd' => date('d M, g:i A', strtotime($s->started_at))]),
                ['link' => route('handover.show', $s->id), 'group_key' => 'handover_open_'.$s->id]);
        }
        $this->info($open->count().' open handover(s).');

        return self::SUCCESS;
    }
}
