<?php

namespace App\Release;

use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Jdy2\Release\Export\Fs;
use Jdy2\Release\Export\Job;
use Jdy2\Release\Export\Names;
use Jdy2\Release\Export\OwnFile;
use Jdy2\Release\Export\Unit;
use Jdy2\Release\Export\Workbook;

/** 公众号文章：一篇一个网页，图片一起带上；清单写在 xlsx 里。 */
class ExportArticles
{
    private const TYPE = ['message' => '群发消息', 'publish' => '发布的文章'];

    private const SENT = ['draft' => '没有群发', 'processing' => '群发中', 'success' => '已群发', 'failed' => '群发失败'];

    public function __construct(private readonly TenantConnectionManager $tenants) {}

    public function run(Job $job): void
    {
        $db = $this->db($job);
        $job->each('articles', static fn (): array => $db->getSchemaBuilder()->hasTable('weixin_article') && $db->table('weixin_article')->exists() ? [['all' => 1]] : [], fn (array $u, Unit $out) => $this->all($job, $db, $out));
    }

    public function estimate(Job $job): int
    {
        $db = $this->db($job);

        return $db->getSchemaBuilder()->hasTable('weixin_article') ? $db->table('weixin_article')->count() * 65536 : 0;
    }

    private function db(Job $job): Connection
    {
        $this->tenants->configureMysql($job->company);

        return DB::connection(TenantConnectionManager::MYSQL_CONNECTION);
    }

    private function all(Job $job, Connection $db, Unit $out): void
    {
        $tz = (string) config('app.timezone');
        $wb = new Workbook($out->file('公众号文章/清单.xlsx'));
        $wb->sheet('文章', ['标题', '类型', '摘要', '原文链接', '启用', '群发', '群发时间', '更新时间', '文件']);
        $used = $files = [];
        $n = 0;
        $img = static function (string $u) use ($job, &$files): string {
            $key = OwnFile::key($u, $job->company);
            if ($key === null) {
                return $u;   // 在微信或别的网站上的图，要联网才看得到
            }
            $files[$key] ??= (count($files) + 1).'-'.Names::clean(basename($key), '图片', 60);

            return '图片/'.rawurlencode($files[$key]);
        };
        $e = static fn (mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES);
        foreach ($db->table('weixin_article')->where('created_at', '<=', $job->cutoffAt($tz))->orderBy('id')->pluck('id') as $id) {
            $job->tick();
            $a = $db->table('weixin_article')->where('id', $id)->first();
            if ($a === null) {
                continue;
            }
            $name = '公众号文章/'.Names::unique($used, Names::clean($a->title, '文章'.$id, 60).'.html');
            $body = (string) preg_replace_callback('/(\s(?:src|data-src)\s*=\s*)(["\'])(.*?)\2/is', static fn (array $m): string => $m[1].'"'.htmlspecialchars($img(html_entity_decode($m[3], ENT_QUOTES | ENT_HTML5)), ENT_QUOTES).'"', (string) $a->content);
            $h = Fs::open($out->file($name), 'wb');
            // 不让里面的脚本跑：这是存下来看的，不是网站
            Fs::write($h, '<!DOCTYPE html><html lang="zh-CN"><head><meta charset="utf-8"><meta http-equiv="Content-Security-Policy" content="script-src \'none\'"><meta name="viewport" content="width=device-width, initial-scale=1"><title>'.$e($a->title).'</title>'
                .'<style>body{max-width:680px;margin:24px auto;padding:0 16px;font:16px/1.8 sans-serif}img{max-width:100%}</style></head><body><h1>'.$e($a->title).'</h1>'
                .((string) $a->image_url !== '' ? '<p><img src="'.$e($img((string) $a->image_url)).'" alt="封面"></p>' : '').((string) $a->description !== '' ? '<p>'.$e($a->description).'</p>' : '').$body.'</body></html>');
            Fs::close($h);
            $wb->row(0, [$a->title, self::TYPE[$a->biz_type] ?? $a->biz_type, $a->description, $a->link_url, (bool) $a->enabled, self::SENT[$a->broadcast_status ?? ''] ?? '', Job::time($a->broadcast_at ?? null, $tz), Job::time($a->updated_at, $tz), $name]);
            $n++;
        }
        $wb->close();
        foreach ($files as $key => $name) {
            $out->attach('公众号文章/图片/'.$name, 'key', (string) $key, basename((string) $key), '公众号文章');
        }
        $out->add('articles', $n);
        $out->counted('公众号文章', '全部', $n);
    }
}
