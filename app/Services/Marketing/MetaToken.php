<?php

namespace App\Services\Marketing;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The Meta Marketing API token (ads_read) the ad spend pull uses. The owner pastes it on Settings > Connections >
 * Meta ads; it is kept encrypted in the settings table and never sent back to a browser. A token in the server
 * settings (META_ADS_TOKEN) is used only while none was pasted.
 */
class MetaToken
{
    public const KEY = 'meta.ads_token';

    public static function get(): ?string
    {
        $row = DB::table('settings')->where('key', self::KEY)->value('value');
        if ($row) {
            try {
                return Crypt::decryptString($row);
            } catch (Throwable) {
                return null; // the app key changed: the owner pastes it again
            }
        }

        return config('services.meta.ads_token') ?: null;
    }

    /** When and by whom the pasted token was saved; null when none was pasted. */
    public static function saved(): ?object
    {
        return DB::table('settings as s')->leftJoin('users as u', 'u.id', '=', 's.updated_by')->where('s.key', self::KEY)
            ->first(['s.updated_at', 'u.name as by_name']);
    }

    public static function put(string $token, int $userId): void
    {
        DB::table('settings')->updateOrInsert(['key' => self::KEY], [
            'value' => Crypt::encryptString($token), 'type' => 'string', 'updated_by' => $userId, 'updated_at' => now(),
        ]);
    }

    public static function forget(): void
    {
        DB::table('settings')->where('key', self::KEY)->delete();
    }
}
