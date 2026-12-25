<?php

namespace App\Release;

use App\Jdy2\CustomerStats\TenantProbe;
use Jdy2\Release\Export\Fs;
use Jdy2\Release\Export\Job;
use Jdy2\Release\Export\Names;
use Jdy2\Release\Export\Secrets;
use Jdy2\Release\Export\Unit;
use Jdy2\Release\Export\Workbook;
use RuntimeException;

/**
 * 二维码：一个 xlsx（设置、每一个二维码），图片由问卷服务那一步照这里留下的清单画。
 * 二维码的内容 = 对外网址 + /q/ + 短码，和二维码服务自己拼的一样；对外网址由计费写在任务里。
 */
class ExportQrCodes
{
    private const PURPOSE = ['system_entry' => '进入系统', 'create' => '填一张新单据', 'view_list' => '看数据列表', 'view' => '看数据列表', 'view_single' => '看一条数据', 'jump' => '打开网址'];

    private const MODE = ['entry' => '入口码', 'field' => '字段码'];

    private const STATUS = ['enabled' => '启用', 'disabled' => '停用', 'abnormal' => '有问题', 'active' => '有效', 'invalid' => '已失效'];

    protected int $maxRows = 100000;

    public function __construct(private readonly TenantProbe $probe) {}

    public function run(Job $job): void
    {
        $this->probe->forget();
        if (! $this->probe->exists($job->company)) {
            throw new RuntimeException('export: no tenant db');
        }
        $job->each('qrcodes', fn (): array => $this->probe->hasTable($job->company, 'qr_config') && $this->probe->hasTable($job->company, 'qr_code') ? [['qr' => 1]] : [], fn (array $u, Unit $out) => $this->all($job, $out));
    }

    private function all(Job $job, Unit $out): void
    {
        $cid = $job->company;
        $base = (string) (Fs::json($job->path('job.json'))['qr_base'] ?? '');
        if (preg_match('#^https?://[^\s/]+(/[^\s?\#]*)?$#', $base) !== 1) {
            throw new RuntimeException('export: no qr base');   // 没有对外网址，画出来的二维码扫不开
        }
        $base = rtrim($base, '/').'/q/';
        $tz = $this->tz();
        $t = static fn (mixed $v): string => Job::time($v, $tz);
        $cut = $job->cutoffAt($tz);
        $has = $this->probe->hasTable($cid, 'qr_config_display_field');
        $target = $this->probe->hasTable($cid, 'qr_config_target_record');
        $wb = new Workbook($out->file('二维码/二维码.xlsx'));
        $wb->sheet('设置', ['名称', '生成方式', '扫了做什么', '系统', '表单', '用哪个字段', '打开的网址', '什么时候失效', '状态', '扫过几次', '扫码后显示', '谁建的', '什么时候建的']);
        $this->sheet($wb);
        $dirs = $names = $used = [];
        foreach ($this->probe->table($cid, 'qr_config')->whereNull('deleted_at')->where('created_at', '<=', $cut)->orderBy('id')->get() as $c) {
            $id = (int) $c->id;
            $names[$id] = (string) $c->name;
            $dirs[$id] = Names::unique($used, Names::clean($c->name, '二维码'.$id, 40));
            $show = $has ? $this->probe->table($cid, 'qr_config_display_field')->where('config_id', $id)->whereNull('deleted_at')->orderBy('sort_order')->pluck('display_label')->implode('、') : '';
            $wb->row(0, [$c->name, self::MODE[$c->generation_mode] ?? $c->generation_mode, self::PURPOSE[$c->purpose] ?? $c->purpose, $c->source_system_name, $c->source_form_name, $c->source_field_name, Secrets::strip($c->jump_url), match ($c->expiry_policy) {
                'permanent' => '一直有效', 'form_disabled' => '表单停用时', 'days' => '生成后 '.(int) $c->valid_days.' 天', 'date' => $t($c->expires_at), default => '',
            }, self::STATUS[$c->status] ?? $c->status, (int) $c->scan_count, $show, $c->created_by_name, $t($c->created_at)]);
        }
        $list = Fs::open($out->sharedPath('codes.ndjson'), 'wb');
        $q = fn () => $this->probe->table($cid, 'qr_code')->whereNull('deleted_at')->where('generated_at', '<=', $cut);
        $before = $q()->count();
        $n = $last = $skip = 0;
        $books = 1;
        $inside = [];
        do {
            $rows = $q()->where('id', '>', $last)->orderBy('id')->limit($job->batch)->get();
            $labels = $target ? $this->probe->table($cid, 'qr_config_target_record')->whereIn('id', $rows->pluck('target_record_id')->filter()->all())->pluck('record_label', 'id')->all() : [];
            foreach ($rows as $r) {
                $last = (int) $r->id;
                $cfg = (int) $r->config_id;
                if (! isset($dirs[$cfg])) {
                    $skip++;   // 设置已经删了，二维码也不能用了

                    continue;
                }
                if (preg_match('/^[A-Za-z0-9_-]{4,32}$/', (string) $r->short_code) !== 1) {
                    throw new RuntimeException('export: bad short code');
                }
                if ($wb->rows(1) >= $this->maxRows) {
                    $wb->close();
                    $wb = new Workbook($out->file('二维码/二维码-'.(++$books).'.xlsx'));
                    $wb->sheet('说明', ['接着上一个文件，设置在第一个文件里']);
                    $this->sheet($wb);
                }
                $label = (string) ($labels[$r->target_record_id] ?? '') ?: (string) $r->source_field_value;
                $inside[$cfg] ??= [];
                $png = '二维码/'.$dirs[$cfg].'/'.Names::unique($inside[$cfg], Names::clean($label, $dirs[$cfg], 40).'-'.$r->short_code.'.png');
                $url = $base.$r->short_code;
                Fs::line($list, ['path' => $png, 'url' => $url]);
                $wb->row(1, [$names[$cfg], $label, $url, self::STATUS[$r->status] ?? $r->status, $r->invalid_reason, $t($r->expires_at), (int) $r->scan_count, $r->generated_by_name, $t($r->generated_at), $png]);
                $n++;
            }
            if ($rows->isNotEmpty()) {
                $job->pace();
            }
        } while ($rows->count() === $job->batch);
        $wb->close();
        Fs::close($list);
        if ($n + $skip > $before || $n + $skip < $q()->count()) {
            throw new RuntimeException('export: qr count mismatch');
        }
        $out->add('qrconfigs', count($dirs));
        $out->add('qrcodes', $n);
        $out->counted('二维码', '全部', $n);
    }

    /** 二维码服务和数据库默认值都直接存「那台机器当时的钟点」：正式是北京时间，开发服不是 */
    protected function tz(): string
    {
        $at = @readlink('/etc/localtime');
        $tz = is_string($at) && ($i = strpos($at, 'zoneinfo/')) !== false ? substr($at, $i + 9) : '';

        return in_array($tz, \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC), true) ? $tz : 'Asia/Shanghai';
    }

    private function sheet(Workbook $wb): void
    {
        $wb->sheet('每一个二维码', ['名称', '指向哪条数据', '二维码的内容', '状态', '为什么失效', '什么时候失效', '扫过几次', '谁生成的', '什么时候生成的', '图片']);
    }
}
