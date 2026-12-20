<?php

namespace App\Pm\Requirements;

/**
 * 领域检查表（方案 §3.1 / §9.2）：通用版是底，领域版叠上去，研究阶段再动态扩充（origin=research）。
 * 每项：key、label、category、weight（1~5）、ask（给 PM 的提问提示）。
 */
final class ChecklistLibrary
{
    /** @return list<array{key:string,label:string,category:string,weight:int,ask:string}> */
    public static function generic(): array
    {
        return [
            ['key' => 'goal.scope', 'label' => '系统目标与边界（做什么 / 明确不做什么）', 'category' => 'goal', 'weight' => 5, 'ask' => '第一版要覆盖的范围和明确不做的事'],
            ['key' => 'goal.users', 'label' => '使用人群与规模（谁用、多少人、几个部门）', 'category' => 'goal', 'weight' => 4, 'ask' => '主要使用者是谁、大约多少人'],
            ['key' => 'org.structure', 'label' => '组织架构是否沿用平台部门树', 'category' => 'roles', 'weight' => 4, 'ask' => '是否直接用平台现有部门与人员'],
            ['key' => 'org.roles', 'label' => '角色清单与职责（映射到平台角色 / 部门 / 指定人）', 'category' => 'roles', 'weight' => 5, 'ask' => '系统里有哪些角色、各管什么'],
            ['key' => 'org.data_scope', 'label' => '数据范围：各角色看本人 / 本部门 / 全公司', 'category' => 'roles', 'weight' => 5, 'ask' => '每类角色能看到谁的数据'],
            ['key' => 'entity.core', 'label' => '核心业务对象与关键字段', 'category' => 'entities', 'weight' => 5, 'ask' => '主要管哪些对象，各有哪些关键字段'],
            ['key' => 'entity.master_data', 'label' => '主数据来源（自建 / 平台表单 / 平台组织）', 'category' => 'entities', 'weight' => 4, 'ask' => '基础资料从哪来，是否已有平台表单'],
            ['key' => 'flow.main', 'label' => '核心流程与状态机（每步谁操作、流转条件）', 'category' => 'flows', 'weight' => 5, 'ask' => '主流程每一步由谁做、什么条件进入下一步'],
            ['key' => 'flow.approval', 'label' => '是否接平台审批流、哪些节点需要审批', 'category' => 'flows', 'weight' => 3, 'ask' => '哪些环节需要审批，走不走平台审批'],
            ['key' => 'flow.exceptions', 'label' => '异常路径（退回 / 作废 / 超期 / 转办）', 'category' => 'flows', 'weight' => 4, 'ask' => '退回、作废、超期怎么处理'],
            ['key' => 'page.list', 'label' => '页面清单（菜单树、列表 / 表单 / 看板）', 'category' => 'pages', 'weight' => 4, 'ask' => '需要哪些页面'],
            ['key' => 'page.actions', 'label' => '按钮级权限（谁能新建 / 编辑 / 删除 / 导出）', 'category' => 'pages', 'weight' => 3, 'ask' => '哪些操作要按角色限制'],
            ['key' => 'integration.platform', 'label' => '对平台 / 低代码的集成点（读写哪些表、触发什么）', 'category' => 'integrations', 'weight' => 3, 'ask' => '要不要读写平台里已有的表单数据'],
            ['key' => 'integration.notify', 'label' => '消息提醒（站内 / 短信 / 企业微信等）', 'category' => 'integrations', 'weight' => 2, 'ask' => '哪些事件需要提醒谁'],
            ['key' => 'nfr.volume', 'label' => '数据量级与并发目标', 'category' => 'nfr', 'weight' => 3, 'ask' => '每年大约多少条业务数据、同时在线多少人'],
            ['key' => 'nfr.report', 'label' => '统计报表口径、周期、导出 / 打印', 'category' => 'nfr', 'weight' => 3, 'ask' => '要哪些统计、按什么口径、要不要导出打印'],
            ['key' => 'nfr.mobile', 'label' => '移动端（现场拍照 / 离线 / 定位）', 'category' => 'nfr', 'weight' => 3, 'ask' => '是否需要手机端操作'],
            ['key' => 'nfr.audit', 'label' => '审计与数据保留年限', 'category' => 'nfr', 'weight' => 2, 'ask' => '操作记录保留多久'],
            ['key' => 'milestone.first', 'label' => '第一版必须有的功能 vs 后续迭代', 'category' => 'milestones', 'weight' => 3, 'ask' => '哪些必须第一版就有'],
        ];
    }

    /** @return array<string, list<array{key:string,label:string,category:string,weight:int,ask:string}>> */
    public static function domains(): array
    {
        return [
            // 方案 §9.2 安全管理版
            'safety' => [
                ['key' => 'safety.org.safety_officer', 'label' => '安全员是岗位还是角色；领导看全公司还是分管范围', 'category' => 'roles', 'weight' => 4, 'ask' => '安全员按岗位还是按角色设置，领导的查看范围'],
                ['key' => 'safety.hazard.classify', 'label' => '隐患分类（人 / 机 / 环 / 管）与等级（一般 / 重大）', 'category' => 'entities', 'weight' => 5, 'ask' => '隐患按什么分类、分几级'],
                ['key' => 'safety.hazard.source', 'label' => '隐患来源（巡检 / 随手拍 / 检查 / 上级督查）', 'category' => 'entities', 'weight' => 3, 'ask' => '隐患从哪些渠道产生'],
                ['key' => 'safety.hazard.deadline', 'label' => '整改时限规则（按等级 / 按类别自动算）', 'category' => 'flows', 'weight' => 4, 'ask' => '整改期限怎么定'],
                ['key' => 'safety.hazard.assignee', 'label' => '整改责任人怎么定（上报人指派 / 按区域自动 / 部门负责人）', 'category' => 'flows', 'weight' => 5, 'ask' => '整改责任人由谁指定、按什么规则'],
                ['key' => 'safety.hazard.review', 'label' => '复查人与复查标准；复查不通过回到哪一步', 'category' => 'flows', 'weight' => 4, 'ask' => '谁复查、不通过怎么办'],
                ['key' => 'safety.hazard.escalate', 'label' => '逾期升级到谁、升级几级', 'category' => 'flows', 'weight' => 4, 'ask' => '逾期未整改升级给谁'],
                ['key' => 'safety.risk.method', 'label' => '风险评价方法（LEC / LS / 不做）与四色图', 'category' => 'entities', 'weight' => 3, 'ask' => '要不要风险分级管控、用什么评价法'],
                ['key' => 'safety.inspection.plan', 'label' => '巡检计划（周期、点位、扫码打卡、漏检提醒）', 'category' => 'flows', 'weight' => 3, 'ask' => '要不要巡检计划与打卡'],
                ['key' => 'safety.training', 'label' => '培训与证书（三级教育、特种作业证到期提醒、与人员档案的关系）', 'category' => 'entities', 'weight' => 3, 'ask' => '培训、考试、证书到期提醒做不做'],
                ['key' => 'safety.emergency', 'label' => '应急（预案 / 演练记录 / 物资台账）', 'category' => 'entities', 'weight' => 2, 'ask' => '应急预案和演练记录做不做'],
                ['key' => 'safety.accident', 'label' => '事故上报与调查（敏感，默认不做）', 'category' => 'entities', 'weight' => 2, 'ask' => '是否管理事故（默认不做）'],
                ['key' => 'safety.stats', 'label' => '统计口径（隐患数 / 整改率 / 按部门 / 按类别 / 按月）', 'category' => 'nfr', 'weight' => 4, 'ask' => '统计按什么维度'],
                ['key' => 'safety.mobile.photo', 'label' => '现场拍照、水印、定位', 'category' => 'nfr', 'weight' => 3, 'ask' => '现场拍照上传要不要水印、定位'],
            ],
            'erp' => [
                ['key' => 'erp.type', 'label' => 'ERP 类型（离散 / 流程 / 装配；按单 / 备货；含不含财务）', 'category' => 'goal', 'weight' => 5, 'ask' => '生产类型与是否含财务'],
                ['key' => 'erp.bom', 'label' => 'BOM 层级与版本、替代料、损耗率', 'category' => 'entities', 'weight' => 5, 'ask' => 'BOM 几级、要不要版本和替代料'],
                ['key' => 'erp.report_work', 'label' => '报工口径（按工序 / 按工单）', 'category' => 'flows', 'weight' => 4, 'ask' => '报工按工序还是按工单'],
                ['key' => 'erp.split_merge', 'label' => '拆单 / 并单规则与边界', 'category' => 'flows', 'weight' => 4, 'ask' => '拆单按数量 / 交期 / 产线，并单的条件'],
                ['key' => 'erp.inventory', 'label' => '库存扣减时点、单位换算、批次 / 序列号', 'category' => 'entities', 'weight' => 5, 'ask' => '库存什么时候扣、要不要批次序列号'],
            ],
        ];
    }

    /** 从一句话里猜领域（研究阶段还会由模型再判一次）。 */
    public static function detectDomain(string $brief): string
    {
        $b = mb_strtolower($brief);
        if (preg_match('/安全|隐患|EHS|HSE|风险|巡检|应急|GB\/?T\s*33000|AQ\/?T/u', $b)) {
            return 'safety';
        }
        if (preg_match('/ERP|BOM|工单|MRP|生产计划|物料|库存|进销存/u', $b)) {
            return 'erp';
        }

        return 'generic';
    }

    /**
     * 初始检查表：通用 + 领域；confidence 0、source null。
     *
     * @return list<array<string, mixed>>
     */
    public static function initial(string $domain): array
    {
        $items = self::generic();
        foreach (self::domains()[$domain] ?? [] as $it) {
            $items[] = $it;
        }

        return array_map(fn (array $it): array => $it + ['confidence' => 0.0, 'source' => null, 'answer' => null, 'origin' => str_starts_with($it['key'], $domain.'.') ? 'domain' : 'generic'], $items);
    }
}
