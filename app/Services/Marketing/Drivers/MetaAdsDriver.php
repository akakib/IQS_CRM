<?php

namespace App\Services\Marketing\Drivers;

use Illuminate\Support\Facades\Http;
use RuntimeException;

/** Meta Marketing API insights, one row per day (time_increment=1). */
class MetaAdsDriver implements AdsDriver
{
    public function __construct(private string $token, private string $version = 'v21.0') {}

    /** The account as Meta knows it (name, currency, status): the check after a token is saved. */
    public function account(object $account): array
    {
        $res = Http::timeout(20)->get("https://graph.facebook.com/{$this->version}/{$this->id($account)}", [
            'access_token' => $this->token,
            'fields' => 'name,currency,account_status',
        ]);
        if (! $res->successful()) {
            throw new RuntimeException((string) $res->json('error.message', 'Meta answered '.$res->status()));
        }

        return ['name' => (string) $res->json('name'), 'currency' => (string) $res->json('currency'), 'status' => (int) $res->json('account_status')];
    }

    private function id(object $account): string
    {
        $id = trim((string) $account->external_id);

        return str_starts_with($id, 'act_') ? $id : 'act_'.$id;
    }

    public function daily(object $account, string $from, string $to): array
    {
        $id = $this->id($account);
        $res = Http::timeout(30)->get("https://graph.facebook.com/{$this->version}/{$id}/insights", [
            'access_token' => $this->token,
            'time_increment' => 1,
            'time_range' => json_encode(['since' => $from, 'until' => $to]),
            'fields' => 'spend,impressions,clicks,actions,action_values',
            'limit' => 100,
        ]);
        if (! $res->successful()) {
            throw new RuntimeException('Meta insights failed: '.$res->json('error.message', $res->status()));
        }

        $out = [];
        foreach ($res->json('data', []) as $row) {
            $action = fn (string $list, string $type) => (float) (collect($row[$list] ?? [])->firstWhere('action_type', $type)['value'] ?? 0);
            $out[$row['date_start']] = [
                'spend_usd' => (float) ($row['spend'] ?? 0),
                'impressions' => (int) ($row['impressions'] ?? 0),
                'clicks' => (int) ($row['clicks'] ?? 0),
                'messages' => (int) $action('actions', 'onsite_conversion.messaging_conversation_started_7d'),
                'purchases' => (int) $action('actions', 'purchase'),
                'reported_value' => $action('action_values', 'purchase'),
            ];
        }

        return $out;
    }

    public function source(): string
    {
        return 'api';
    }
}
