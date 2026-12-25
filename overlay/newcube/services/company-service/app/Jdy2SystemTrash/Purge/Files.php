<?php

namespace App\Jdy2SystemTrash\Purge;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * 附件：清单直接读附件表（只读），删除走附件服务现有的「彻底删除」接口，由它按登记的存储位置去删，这里不碰存储密钥。
 * 归属只认上传时的标签：biz_domain = cube-form 且 biz_id = 系统号-栏目号-场景。
 */
final class Files
{
    public const DOMAIN = 'cube-form';

    /** @return list<array{id: int, column: int, size: int, key: string, bucket: string, created_at: ?string}> */
    public function of(int $companyId, int $systemId): array
    {
        $out = [];
        // 1- 和 11- 不会混：LIKE 从头匹配到第一个横线，再用正则核一遍整个格式
        foreach ($this->table()->where('enterprise_id', $companyId)->where('biz_domain', self::DOMAIN)->where('biz_id', 'like', $systemId.'-%')->orderBy('id')->get() as $f) {
            if (preg_match('/^(\d+)-(\d+)-/', (string) $f->biz_id, $m) === 1 && (int) $m[1] === $systemId) {
                $out[] = ['id' => (int) $f->id, 'column' => (int) $m[2], 'size' => (int) $f->size, 'key' => (string) $f->object_key, 'bucket' => (string) $f->bucket, 'created_at' => $f->created_at];
            }
        }

        return $out;
    }

    /** 这家企业里认不出是哪个系统的表单附件 */
    public function unlabelled(int $companyId): int
    {
        return $this->table()->where('enterprise_id', $companyId)->where('biz_domain', self::DOMAIN)
            ->where(static fn ($q) => $q->whereNull('biz_id')->orWhere('biz_id', 'not regexp', '^[1-9][0-9]*-[0-9]+-'))->count();
    }

    /**
     * 内容还被别的登记用着、或带缩略图副本（现有接口清不掉副本）的，不清。
     *
     * @param  list<array{id: int, key: string, bucket: string}>  $files
     * @return array<int, string> 附件号 => 原因
     */
    public function entangled(array $files): array
    {
        $out = [];
        $mine = array_flip(array_column($files, 'id'));
        foreach (array_chunk($files, 200) as $chunk) {
            $owners = [];
            foreach ($this->table()->whereIn('object_key', array_column($chunk, 'key'))->get(['id', 'object_key', 'bucket']) as $r) {
                $owners[$r->bucket.'|'.$r->object_key][] = (int) $r->id;
            }
            $copies = array_flip(array_map('intval', DB::table($this->database().'.oss_file_variants')->whereIn('file_id', array_column($chunk, 'id'))->pluck('file_id')->all()));
            foreach ($chunk as $f) {
                foreach ($owners[$f['bucket'].'|'.$f['key']] ?? [] as $id) {
                    if (! isset($mine[$id])) {
                        $out[$f['id']] = '和别的附件共用同一份内容';
                    }
                }
                isset($copies[$f['id']]) && $out[$f['id']] = '带缩略图副本';
            }
        }

        return $out;
    }

    /** 还在不在、是不是还是这家企业这个系统的 */
    public function stillOurs(int $id, int $companyId, int $systemId): ?bool
    {
        $f = $this->table()->where('id', $id)->first(['enterprise_id', 'biz_domain', 'biz_id']);

        return $f === null ? null : (int) $f->enterprise_id === $companyId && $f->biz_domain === self::DOMAIN && str_starts_with((string) $f->biz_id, $systemId.'-');
    }

    /** 彻底删除一个。返回存储里的内容是否也删掉了；登记还在就算没成，抛错停下。 */
    public function purge(int $id, int $companyId): bool
    {
        $token = (string) config('services.internal.token', '');
        try {
            $r = Http::connectTimeout(3)->timeout(30)->acceptJson()
                ->withHeaders(array_filter(['X-Company-Id' => (string) $companyId, 'X-Internal-Service-Token' => $token, 'X-Service-Name' => 'company-service']))
                ->post($this->url().'/api/v1/oss/files/'.$id.'/purge');
        } catch (Throwable $e) {
            throw new PurgeStop('附件服务连不上（'.class_basename($e).'）');
        }
        if ($this->table()->where('id', $id)->exists()) {
            throw new PurgeStop('附件 #'.$id.' 没删成：附件服务返回 '.$r->status());
        }

        return $r->successful() && $r->json('deleted') === true;
    }

    public function database(): string
    {
        $name = (string) config('jdy2_system_trash_purge.oss_database', '');
        if ($name === '') {
            $name = (string) preg_replace('/company$/', 'oss', (string) DB::connection()->getDatabaseName());
        }
        if (preg_match('/^[A-Za-z0-9_]+$/', $name) !== 1 || $name === DB::connection()->getDatabaseName()) {
            throw new PurgeStop('找不到附件表在哪个库，请配置 JDY2_SYSTEM_TRASH_OSS_DATABASE');
        }

        return $name;
    }

    private function table(): \Illuminate\Database\Query\Builder
    {
        return DB::table($this->database().'.oss_files');
    }

    private function url(): string
    {
        return rtrim((string) config('jdy2_system_close.oss_url', 'http://127.0.0.1:9209'), '/');
    }
}
