<?php

namespace App\Modules\Core\Console;

use Database\Seeders\DatabaseSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * partner:reset-demo（服务商体系 V2 · N1，product/20 V5）：清空合作伙伴的全部演示业务数据，按新种子重建配置。
 *
 *   php artisan partner:reset-demo --dry-run        只打印每张表的行数和处理方式，不写任何东西
 *   php artisan partner:reset-demo --confirm        先整库导出备份（.sql.gz，目录 700、文件 600），再清空，再跑 DatabaseSeeder
 *   --backup-dir=/path                              备份目录（默认 config partner.reset_demo.backup_dir = PARTNER_RESET_BACKUP_DIR，
 *                                                   再默认 storage/app/reset-demo）
 *
 * 处理方式（只处理本服务库里前缀为 pt_ / pd_ / ps_ / pe_ / pf_ / dlg_ / sbx_ / pr_ / pv_ / pml_ / pmf_ 的表；migrations 不动）：
 *   CLEAR   业务数据：清空（主体、身份、申请实例、合作、委托、沙箱、评分、推广绑定、审计与事件……全部）
 *   RESEED  旧体系的配置：清空后由新种子重建（角色 / 套餐 / 权益表 / 礼包 / 等级、门槛组、流程与绑定、评分模型与标签、通知模板）
 *   KEEP    与旧体系无关、平台自己维护的配置：保留（字典、敏感词、合作配置、平台客服、审核岗与成员、表单 / 合同 / 考试 / 培训资源、
 *           评分设置与处罚规则、委托范围模板、推广模板、类目白名单、能力 / 权益字典）
 * 没在 KEEP / RESEED 名单里的前缀表一律按 CLEAR 处理（新加的业务表不会漏清）。
 * 幂等：重复跑 = 再备份一次、再清一次、再种一次，结果相同。备份文件可用 `zcat <文件> | mysql <库>` 恢复（恢复前先清空对应表）。
 * billing 里伙伴相关的订单 / 钱包不在这里处理（交给总控，见 product/v2-handoff/N1.md）。
 */
final class ResetDemoCommand extends Command
{
    protected $signature = 'partner:reset-demo {--confirm : 真正执行（先备份再清空）} {--dry-run : 只打印计数} {--backup-dir= : 备份目录}';

    protected $description = '清空合作伙伴演示数据（先导出备份），按 V2 新种子重建配置';

    public const PREFIXES = ['pt_', 'pd_', 'ps_', 'pe_', 'pf_', 'dlg_', 'sbx_', 'pr_', 'pv_', 'pml_', 'pmf_'];

    public const KEEP = [
        'pt_capabilities', 'pt_entitlement_keys',
        'pd_dicts', 'pd_sensitive_words', 'pd_config', 'pd_platform_staff',
        'pf_review_posts', 'pf_review_post_members', 'pf_forms', 'pf_contract_templates', 'pf_exam_banks', 'pf_exam_questions', 'pf_exam_papers', 'pf_trainings',
        'ps_settings', 'ps_penalty_rules',
        'dlg_scope_templates',
        'pv_templates',
        'pml_category_whitelists',
    ];

    public const RESEED = [
        'pt_role_types', 'pt_role_type_capabilities', 'pt_role_type_relations', 'pt_plans', 'pt_plan_prices', 'pt_plan_entitlements',
        'pt_gift_bundles', 'pt_gift_bundle_items', 'pt_notify_templates', 'pt_tiers', 'pt_tier_versions',
        'pe_threshold_sets', 'pe_threshold_bindings',
        'pf_flows', 'pf_flow_versions', 'pf_bindings',
        'ps_models', 'ps_event_types', 'ps_tag_defs',
    ];

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');
        if (! $dry && ! $this->option('confirm')) {
            $this->error('会清空全部合作伙伴业务数据。先用 --dry-run 看计数，确认后加 --confirm 执行。');

            return self::INVALID;
        }
        $plan = $this->plan();
        $rows = [];
        $totals = ['CLEAR' => 0, 'RESEED' => 0, 'KEEP' => 0];
        foreach ($plan as $t => $action) {
            $n = DB::table($t)->count();
            $rows[] = [$t, $action, $n];
            $totals[$action] += $n;
        }
        $this->table(['表', '处理', '行数'], $rows);
        $this->line(sprintf('合计：清空 %d 行，重建前清掉 %d 行，保留 %d 行（%d 张表）', $totals['CLEAR'], $totals['RESEED'], $totals['KEEP'], count($plan)));
        if ($dry) {
            $this->line(json_encode(['dry_run' => true, 'tables' => count($plan), 'totals' => $totals], JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        }

        $file = $this->backup(array_keys($plan));
        $this->info('备份完成：'.$file);

        $cleared = 0;
        Schema::disableForeignKeyConstraints();
        try {
            foreach ($plan as $t => $action) {
                if ($action === 'KEEP') {
                    continue;
                }
                DB::table($t)->truncate();
                $cleared++;
            }
        } finally {
            Schema::enableForeignKeyConstraints();
        }
        $this->info("已清空 {$cleared} 张表，开始按新种子重建配置");
        $this->call('db:seed', ['--class' => DatabaseSeeder::class, '--force' => true]);

        DB::table('pt_audit_logs')->insert([
            'actor_user_id' => 0, 'actor_company_id' => 0, 'action' => 'partner.reset_demo', 'target_type' => 'system', 'target_id' => 'partner',
            'reason' => '服务商体系 V2：清空演示数据（product/20 V5）', 'before' => json_encode(['totals' => $totals], JSON_UNESCAPED_UNICODE),
            'after' => json_encode(['backup' => basename($file), 'cleared_tables' => $cleared], JSON_UNESCAPED_UNICODE), 'ip' => null, 'created_at' => now(),
        ]);
        $this->line(json_encode(['done' => true, 'backup' => $file, 'cleared_tables' => $cleared, 'totals' => $totals], JSON_UNESCAPED_UNICODE));

        return self::SUCCESS;
    }

    /** @return array<string, string> 表名 => CLEAR / RESEED / KEEP（按表名排序） */
    private function plan(): array
    {
        $out = [];
        foreach (Schema::getTables() as $t) {
            $name = (string) ($t['name'] ?? '');
            if ($name === '' || ! $this->ours($name)) {
                continue;
            }
            $out[$name] = in_array($name, self::KEEP, true) ? 'KEEP' : (in_array($name, self::RESEED, true) ? 'RESEED' : 'CLEAR');
        }
        ksort($out, SORT_STRING);

        return $out;
    }

    private function ours(string $table): bool
    {
        foreach (self::PREFIXES as $p) {
            if (str_starts_with($table, $p)) {
                return true;
            }
        }

        return false;
    }

    /** 全部前缀表（含 KEEP）导出成 INSERT 语句，gzip；目录 700、文件 600 */
    private function backup(array $tables): string
    {
        $dir = (string) ($this->option('backup-dir') ?: config('partner.reset_demo.backup_dir') ?: storage_path('app/reset-demo'));
        $dir = rtrim($dir, '/');
        if (! is_dir($dir) && ! @mkdir($dir, 0700, true) && ! is_dir($dir)) {
            throw new \RuntimeException('建不了备份目录：'.$dir);
        }
        @chmod($dir, 0700);
        $file = $dir.'/partner-demo-'.now()->format('Ymd-His').'-'.bin2hex(random_bytes(3)).'.sql.gz';
        $old = umask(0077);
        try {
            $gz = gzopen($file, 'wb6');
        } finally {
            umask($old);
        }
        if ($gz === false) {
            throw new \RuntimeException('写不了备份文件：'.$file);
        }
        @chmod($file, 0600);
        $pdo = DB::connection()->getPdo();
        $q = fn ($v) => $v === null ? 'NULL' : (is_int($v) || is_float($v) ? (string) $v : $pdo->quote((string) $v));
        try {
            gzwrite($gz, '-- partner:reset-demo backup '.now()->toIso8601String().' db='.DB::connection()->getDatabaseName()."\n");
            gzwrite($gz, "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\n");
            foreach ($tables as $t) {
                $n = DB::table($t)->count();
                gzwrite($gz, "\n-- table {$t} rows={$n}\n");
                if ($n === 0) {
                    continue;
                }
                $batch = [];
                $cols = null;
                foreach (DB::table($t)->cursor() as $row) {
                    $row = (array) $row;
                    $cols ??= '(`'.implode('`,`', array_keys($row)).'`)';
                    $batch[] = '('.implode(',', array_map($q, array_values($row))).')';
                    if (count($batch) >= 200) {
                        gzwrite($gz, "INSERT INTO `{$t}` {$cols} VALUES\n".implode(",\n", $batch).";\n");
                        $batch = [];
                    }
                }
                if ($batch !== []) {
                    gzwrite($gz, "INSERT INTO `{$t}` {$cols} VALUES\n".implode(",\n", $batch).";\n");
                }
            }
            gzwrite($gz, "\nSET FOREIGN_KEY_CHECKS=1;\n-- end\n");
        } catch (Throwable $e) {
            gzclose($gz);
            throw $e;
        }
        gzclose($gz);
        @chmod($file, 0600);

        return $file;
    }
}
