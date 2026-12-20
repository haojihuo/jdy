<?php

/*
 * 单据生成服务配置，全部来自 .env：
 *   COMPANY_SERVICE_URL        平台 company-service（成员等级、栏目发布和数据权限）
 *   FORMS_SERVICE_URL          平台 forms-service（读表单定义和记录；内部建单入口）
 *   DOCGEN_GATEWAY_TOKEN       入站口令：网关转发过来时带（X-Docgen-Gateway-Token）。只有网关和本服务两处有。
 *   DOCGEN_GATEWAY_TOKEN_STRICT 入站口令强制开关，默认 false：过渡期里网关还带旧口令（DOCGEN_INTERNAL_TOKEN）也放行并记一条告警；
 *                              网关换成新口令以后改成 true，旧口令就不再能冒充网关。
 *   DOCGEN_INTERNAL_TOKEN      出站口令：调 forms-service 内部建单入口、workflow-service 结束流程入口、
 *                              company-service 锁表接口时带（X-Docgen-Internal-Token）。为空时这些出站调用一律不发。
 *                              （审计 Z-164：以前入站和出站是同一把，任何一处泄露都能同时冒充网关和直调内部建单入口，所以拆开。）
 *   INTERNAL_SERVICE_TOKEN     平台服务之间的公共内部口令（X-Internal-Service-Token，和 users / company / forms 等同值）。
 *                              调平台服务的每个请求都带上；为空就不带（对方的强制开关没开之前不影响）。
 *   DOCGEN_TRIGGER_RATE        手工触发（预览 / 生成）每人每分钟次数上限
 */
return [
    'company_url' => rtrim((string) env('COMPANY_SERVICE_URL', 'http://127.0.0.1:9207'), '/'),
    'forms_url' => rtrim((string) env('FORMS_SERVICE_URL', 'http://127.0.0.1:9202'), '/'),
    // 出站口令（X-Docgen-Internal-Token）
    'internal_token' => trim((string) env('DOCGEN_INTERNAL_TOKEN', '')),
    // 入站口令（X-Docgen-Gateway-Token）。没配时回退到上面那把（和拆分以前一样），这样可以先部署本服务、再给网关换口令
    'gateway_token' => trim((string) env('DOCGEN_GATEWAY_TOKEN', '')),
    'gateway_token_strict' => filter_var(env('DOCGEN_GATEWAY_TOKEN_STRICT', false), FILTER_VALIDATE_BOOLEAN),
    // 平台服务之间的公共内部口令（X-Internal-Service-Token）
    'internal_service_token' => trim((string) env('INTERNAL_SERVICE_TOKEN', '')),
    'platform_cache_ttl' => max(1, (int) env('PLATFORM_CACHE_TTL', 60)),
    'trigger_rate_per_minute' => max(1, (int) env('DOCGEN_TRIGGER_RATE', 30)),

    // 一次生成的张数：规则里不写时的缺省值，和规则里最多能写到多少
    'max_items_default' => 50,
    'max_items_limit' => 200,
    // 一次最多勾多少条来源记录
    'max_source_records' => 50,
    // 一家企业最多多少条规则
    'max_rules_per_company' => 200,
    // 预览给的「开始生成」凭证多久有效（秒）
    'run_token_ttl' => 1800,
    // 一家企业同时在跑的生成任务数（worker 认领时用）
    'max_running_jobs_per_company' => 1,
    // 一张单据最多试几次（连不上表单服务、表单服务 5xx、上一个同键请求还在进行）
    'item_max_attempts' => 4,
    // 任务被 worker 认领后多久没有心跳算卡死，可以被别的 worker 接手
    'job_stale_seconds' => 300,
    // 调平台服务的超时（秒）
    'http_timeout' => 20,
    // 上查下查：每一层最多列多少条
    'links_per_level' => 100,
    // 「目标栏目只能由程序生成」：worker 隔多久把所有企业的锁和 company-service 对一遍账（秒）
    'lock_reconcile_seconds' => 600,

    // 按规则表匹配：规则表最多多少条记录（超过了不读，这条规则生成不了，要管理员收拾规则表）
    'lookup_max_records' => 500,
    // 子表整表带过去：一张子表最多带多少行
    'subform_max_rows' => 200,

    // ---- 自动生成（来源单据的审批流程结束后生成下一张）----
    // 平台 workflow-service（只读地问「最近结束的流程」）
    'workflow_url' => rtrim((string) env('WORKFLOW_SERVICE_URL', 'http://127.0.0.1:9203'), '/'),
    // worker 隔几秒问一次
    'auto_poll_seconds' => max(2, (int) env('DOCGEN_AUTO_POLL_SECONDS', 5)),
    // 每次往回看多久（秒）。比间隔长得多：worker 重启、一两次没问到都不会漏
    'auto_lookback_seconds' => 300,
    // 隔多久做一次大对账（秒），以及大对账往回看多久（秒）：worker 停了一阵以后靠它补回来
    'auto_deep_every_seconds' => 600,
    'auto_deep_lookback_seconds' => 86400,
    // 一轮里每个系统最多翻几页（一页 200 条）
    'auto_max_pages' => 50,
    // 暂时问不到平台（表单服务 5xx 等）时，一条触发隔多久再试、最多试几次
    'auto_retry_seconds' => 30,
    'auto_max_tries' => 10,
    // 连续自动生成最多多少层（防止几条规则来回生成）
    'auto_max_depth' => 20,

    // ---- 回写（目标单据生成出来 / 流程结束时，把结果写到上游单据的只读字段上）----
    // 暂时问不到平台时，一条回写隔多久再试、最多试几次
    'writeback_retry_seconds' => 30,
    'writeback_max_tries' => 10,
    // 顺着关系往上找上游单据：最多走多少层、最多看多少张单据
    'writeback_max_depth' => 20,
    'writeback_max_nodes' => 200,
    // 回写以后把审批实例里存的那份单据内容也同步一下：没同步成隔多久再试、最多试几次
    'snapshot_retry_seconds' => 60,
    'snapshot_max_tries' => 30,

    // ---- 并单（几条来源单据合成一张）和跟随来源 ----
    // 跟随来源：暂时问不到平台时，一次更新隔多久再试、最多试几次
    'follow_retry_seconds' => 30,
    'follow_max_tries' => 10,
];
