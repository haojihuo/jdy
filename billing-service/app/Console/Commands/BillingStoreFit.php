<?php

namespace App\Console\Commands;

use App\Billing\Catalog;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * 应用商店用量自检的上线开关。按顺序：migrate → 发代码 → verify → enforce → apply；退：rollback → unenforce（也可以只 unenforce）。
 *   verify     每个版本 × 每个模板号是不是都写了四个新项，列出数值
 *   enforce    打开四个新项的拦截（verify 不过不让开）
 *   unenforce  关掉四个新项的拦截（只关拦截，不动额度）
 *   （apply 之前先在 installer-service 跑 installer:store-fit-ready，确认 docgen 的拦截已上线，拿到放行码）
 *   apply      免费版调到刚好装得下「隐患随手拍」：当前版本和老版本都只升不降；先自动备份
 *   rollback   免费版还原到最近一次 apply 之前
 */
class BillingStoreFit extends Command
{
    protected $signature = 'billing:store-fit {do : verify|enforce|unenforce|apply|rollback} {--file= : rollback 用哪份备份，默认最近一份} {--ready= : apply 的放行码，由 installer:store-fit-ready 给出，半小时到一小时内有效}';

    protected $description = '应用商店用量自检：核对 / 开关拦截 / 免费版额度调整与还原';

    private const KEYS = ['max_docgen_rules', 'max_reports', 'f_docgen_custom', 'f_df_external'];

    /** 免费版至少要有这么多（-1 = 不限，不会被改小） */
    public const FREE_FIT = ['max_cube_systems' => 2, 'max_forms_per_system' => 15, 'data_factory_cards' => 2, 'max_docgen_rules' => 21, 'max_reports' => 1, 'f_data_factory' => 1, 'f_docgen' => 1];

    public function handle(Catalog $catalog): int
    {
        $code = match ((string) $this->argument('do')) {
            'verify' => $this->verify(),
            'enforce' => $this->verify() === self::SUCCESS ? $this->enforce(true) : self::FAILURE,
            'unenforce' => $this->enforce(false),
            'apply' => $this->apply(),
            'rollback' => $this->undo(),
            default => self::INVALID,
        };
        $catalog->flush();

        return $code;
    }

    private function verify(): int
    {
        $bad = 0;
        foreach (self::KEYS as $k) {
            $on = DB::table('meters')->where('key', $k)->value('enforce');
            $this->line($k.'：'.($on === null ? '没有这一项' : ($on ? '拦截已开' : '拦截未开')));
            $bad += $on === null ? 1 : 0;
        }
        foreach (DB::table('edition_quotas')->select('edition_code', 'version')->distinct()->orderBy('edition_code')->orderBy('version')->get() as $t) {
            $q = DB::table('edition_quotas')->where('edition_code', $t->edition_code)->where('version', $t->version)->whereIn('meter_key', self::KEYS)->pluck('limit_value', 'meter_key');
            $miss = array_diff(self::KEYS, $q->keys()->all());
            $bad += count($miss);
            $this->line(sprintf('%-10s v%d  规则 %s  报表 %s  自建规则 %s  外部数据源 %s%s', $t->edition_code, $t->version, $q['max_docgen_rules'] ?? '缺', $q['max_reports'] ?? '缺', $q['f_docgen_custom'] ?? '缺', $q['f_df_external'] ?? '缺', $miss === [] ? '' : '  ← 缺项会按 0 拦人'));
        }
        // 订阅指向的模板号没有额度行时，计费会退回该版本最高的模板号；这里照实报出来
        foreach (DB::table('subscriptions')->select('edition_code', 'edition_version')->distinct()->get() as $s) {
            if (! DB::table('edition_quotas')->where('edition_code', $s->edition_code)->where('version', $s->edition_version)->exists()) {
                $this->warn('订阅在用 '.$s->edition_code.' v'.$s->edition_version.'，但没有它的额度行');
                $bad++;
            }
        }
        $bad === 0 ? $this->info('核对通过') : $this->error('有 '.$bad.' 处缺项，先补齐再开拦截');

        return $bad === 0 ? self::SUCCESS : self::FAILURE;
    }

    private function enforce(bool $on): int
    {
        $n = DB::table('meters')->whereIn('key', self::KEYS)->update(['enforce' => $on, 'updated_at' => now()]);
        $this->info(($on ? '已打开' : '已关闭').' '.$n.' 项的拦截；各服务缓存最多 60 秒后生效');
        if (! $on && DB::table('edition_quotas')->where('edition_code', 'FREE')->where('meter_key', 'f_docgen')->where('limit_value', '>=', 1)->exists()) {
            $this->warn('注意：免费版的单据生成还开着，关了拦截免费版就能随便建规则、接外部数据库；要一起退请再跑 rollback');
        }

        return self::SUCCESS;
    }

    private function apply(): int
    {
        if (DB::table('meters')->whereIn('key', self::KEYS)->where('enforce', true)->count() !== count(self::KEYS)) {
            $this->error('四个新项的拦截还没全开，先 enforce；否则免费版会变成规则、报表不限');

            return self::FAILURE;
        }
        if (! $this->ready((string) $this->option('ready'))) {
            $this->error('没有有效的放行码，没有改动。先在 installer-service 跑 installer:store-fit-ready --company=<免费版企业>，确认 docgen 的自建规则拦截已上线');

            return self::FAILURE;
        }
        $file = $this->dir().'/free-'.now()->format('Ymd-His').'.json';
        $before = DB::table('edition_quotas')->where('edition_code', 'FREE')->whereIn('meter_key', array_keys(self::FREE_FIT))->get(['version', 'meter_key', 'limit_value'])->all();
        if (@file_put_contents($file, json_encode($before)) === false) {
            $this->error('备份写不进去，没有改动：'.$file);

            return self::FAILURE;
        }
        DB::transaction(function () use ($before): void {
            foreach ($before as $r) {
                $want = self::FREE_FIT[$r->meter_key];
                if ((int) $r->limit_value !== -1 && (int) $r->limit_value < $want) {
                    $this->where($r)->update(['limit_value' => $want, 'updated_at' => now()]);
                    $this->line('免费版 v'.$r->version.' '.$r->meter_key.'：'.$r->limit_value.' → '.$want);
                }
            }
        });
        $this->info('完成；改前的值在 '.$file);

        return self::SUCCESS;
    }

    private function ready(string $code): bool
    {
        $token = (string) config('billing.internal_token');
        if ($token === '' || $code === '') {
            return false;
        }
        $now = intdiv(time(), 1800);
        foreach ([$now, $now - 1] as $w) {
            if (hash_equals(substr(hash_hmac('sha256', 'store-fit:'.$w, $token), 0, 24), $code)) {
                return true;
            }
        }

        return false;
    }

    private function undo(): int
    {
        $files = glob($this->dir().'/free-*.json') ?: [];
        $file = (string) ($this->option('file') ?: end($files));
        $rows = $file !== '' && is_file($file) ? json_decode((string) file_get_contents($file)) : null;
        if (! is_array($rows) || $rows === []) {
            $this->error('没有可用的备份');

            return self::FAILURE;
        }
        DB::transaction(function () use ($rows): void {
            foreach ($rows as $r) {
                $this->where($r)->update(['limit_value' => $r->limit_value, 'updated_at' => now()]);
            }
        });
        $this->info('免费版已还原：'.$file);

        return self::SUCCESS;
    }

    private function where(object $r)
    {
        return DB::table('edition_quotas')->where('edition_code', 'FREE')->where('version', $r->version)->where('meter_key', $r->meter_key);
    }

    private function dir(): string
    {
        $d = storage_path('app/store-fit');
        is_dir($d) || mkdir($d, 0770, true);

        return $d;
    }
}
