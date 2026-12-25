<?php

namespace App\Market\Tests\Support;

use App\Tenant\WriterFactory;
use Jdy2\TenantKit\Merge\ProductionWriter;
use Jdy2\TenantKit\Tests\Support\CompanyDashboardRule;
use Jdy2\TenantKit\Tests\Support\EmulatedWriter;
use Tests\Support\FakeTenants;

/**
 * 生产写口替身，但看板保存走企业服务真正的统计范围规则（第一次保存补缺省、以后沿用上一版）。$realRule=false = 规则上线前的老样子。
 * EmulatedWriter 不能继承，所以挂在企业库（SQLite）上：看板每存一版，就用真规则算一遍再落下。
 */
final class RealRuleWriters extends WriterFactory
{
    public bool $realRule = true;

    /** 注入故障：下一批写口调这个方法就报错 */
    public ?string $failOn = null;

    public function __construct(private readonly FakeTenants $fake)
    {
        parent::__construct($fake);
    }

    public function make(int $companyId, int $operatorUserId): ProductionWriter
    {
        $db = $this->fake->db($companyId);
        $this->off($companyId);
        if ($this->realRule) {
            $db->pdo->sqliteCreateFunction('jdy2_on_save', static fn (string $now, ?string $prev): string => json_encode(
                CompanyDashboardRule::onSave((array) json_decode($now, true), $prev === null ? null : (array) json_decode($prev, true)), JSON_UNESCAPED_UNICODE), 2);
            $db->exec('CREATE TRIGGER jdy2_on_save AFTER INSERT ON dashboard_definitions BEGIN UPDATE dashboard_definitions SET schema_json = jdy2_on_save(NEW.schema_json,
                (SELECT p.schema_json FROM dashboard_definitions p WHERE p.system_app_id = NEW.system_app_id AND p.column_id = NEW.column_id AND p.id <> NEW.id ORDER BY p.version DESC, p.id DESC LIMIT 1)) WHERE id = NEW.id; END');
        }

        $w = new EmulatedWriter($db, $this->fake->docs($companyId), $companyId);
        $w->failOn = $this->failOn;

        return $w;
    }

    public function off(int $companyId): void
    {
        $this->fake->db($companyId)->exec('DROP TRIGGER IF EXISTS jdy2_on_save');
    }
}
