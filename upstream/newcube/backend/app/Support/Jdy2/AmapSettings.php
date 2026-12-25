<?php

namespace App\Support\Jdy2;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 高德地图配置的唯一存取处（overlay 新增文件）。全平台一行。
 * 安全密钥只在 pair() 里解开，只给 AmapProxy 用；对外只有「填没填」和后 4 位。
 */
final class AmapSettings
{
    private const TABLE = 'jdy2_amap_settings';

    /** @return array{key: string, code: string}|null 没填全、解不开、表还没建都是 null */
    public static function pair(): ?array
    {
        $row = self::row();
        $key = (string) ($row->web_key ?? '');
        $code = self::open($row);

        return $key !== '' && $code !== '' ? ['key' => $key, 'code' => $code] : null;
    }

    /** 给平台管理页看的状态 @return array<string, mixed> */
    public static function view(): array
    {
        $row = self::row();
        $key = (string) ($row->web_key ?? '');
        $code = self::open($row);

        return [
            'configured' => $key !== '' && $code !== '',
            'key_set' => $key !== '',
            'key_tail' => $key !== '' ? substr($key, -4) : '',
            'security_set' => $code !== '',
            'security_tail' => $code !== '' ? substr($code, -4) : '',
            // 存着但解不开（比如换过服务器的加密口令）：要重新填
            'security_broken' => $code === '' && (string) ($row->security_code ?? '') !== '',
            'updated_at' => isset($row->updated_at) ? date(DATE_ATOM, strtotime($row->updated_at.' UTC')) : null,
        ];
    }

    public static function save(string $key, ?string $code, int $userId): void
    {
        $data = ['web_key' => $key, 'updated_by' => $userId, 'updated_at' => gmdate('Y-m-d H:i:s')];
        if ($code !== null) {
            $data['security_code'] = Crypt::encryptString($code);
        }
        DB::table(self::TABLE)->updateOrInsert(['id' => 1], $data);
    }

    public static function clear(int $userId): void
    {
        DB::table(self::TABLE)->where('id', 1)->update([
            'web_key' => null, 'security_code' => null, 'updated_by' => $userId, 'updated_at' => gmdate('Y-m-d H:i:s'),
        ]);
    }

    private static function row(): ?object
    {
        try {
            return DB::table(self::TABLE)->where('id', 1)->first();
        } catch (Throwable $e) {
            Log::error('jdy2_amap.settings_unreadable', ['type' => $e::class]);

            return null;
        }
    }

    private static function open(?object $row): string
    {
        $sealed = (string) ($row->security_code ?? '');
        if ($sealed === '') {
            return '';
        }
        try {
            return Crypt::decryptString($sealed);
        } catch (Throwable) {
            Log::error('jdy2_amap.security_code_undecryptable');

            return '';
        }
    }
}
