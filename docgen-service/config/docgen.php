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

    // 按规则表匹配：规则表不超过这么多条，整张读过来比；超过了按条件到库里找，找到的也不能超过这么多条
    'lookup_max_records' => 500,
    // 规则表最多多少条记录（再多不找，这条规则生成不了）；一次最多找几秒
    'lookup_scan_max' => (int) env('DOCGEN_LOOKUP_SCAN_MAX', 50000),
    'lookup_seconds' => (int) env('DOCGEN_LOOKUP_SECONDS', 8),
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

    // ---- 自动化：普通表单首次提交后自动生成单据、发通知 ----
    // 总开关，默认关。表单服务那一侧还有一个（JDY2_AUTOMATION_ENABLED），两边都开才会触发
    'automation_enabled' => filter_var(env('DOCGEN_AUTOMATION_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
    // 暂停：先不取提交记录、不执行，表单服务那边照样记着；去掉以后接着做，不会漏（彻底关掉的话，期间的提交不会补）
    'automation_paused' => filter_var(env('DOCGEN_AUTOMATION_PAUSED', false), FILTER_VALIDATE_BOOLEAN),
    // 只对这几家企业开（企业号，逗号分隔）；留空 = 全部
    'automation_companies' => array_values(array_filter(array_map('intval', explode(',', (string) env('DOCGEN_AUTOMATION_COMPANIES', ''))))),
    // 不能自己新建规则的版本（商店应用自带的规则照常能装、能用、能改），见 App\Docgen\Rules\RuleQuota
    'own_rules_blocked_editions' => ['FREE'],
    // 连续触发最多几层（一张单提交 → 生成下一张 → 再生成下一张……）
    'submit_max_depth' => 5,
    // 同一张最初的单子，连锁自动生成的单据总共最多几张（层数只管深度，按明细行拆分时几层就能滚出上万张）
    'submit_root_max_docs' => 200,
    // 手工批量、审批后生成的一批单子：往上没有「最初那张」，这一批后面连锁自动生成的合计最多几张
    'submit_batch_root_max_docs' => 1000,
    // 一家企业「提交后」的触发最多同时排多少条；再多的先不取，等前面的做完接着取，不会漏
    'submit_queue_max' => max(1, (int) env('DOCGEN_SUBMIT_QUEUE_MAX', 1000)),
    // 公开分享链接提交的：一条规则一小时最多触发几次（链接谁都能填，防刷）
    'share_hourly_max' => max(1, (int) env('DOCGEN_SHARE_HOURLY_MAX', 100)),
    // 一个生成任务（手工批量的也算）一次最多做几张就让一让，别的企业、本企业别的任务先来
    'job_slice' => 10,
    // 自动生成的任务遇到平台暂时不可用：隔多久再试（秒）、最多试几次（手工点的最多 4 次，人在等）
    'job_hold_seconds' => 30,
    'job_hold_max' => 40,
    // XL：改规则、重试、作废关联，除了搭建范围，是不是还要「表单设计维护」权限。会让现在能改的一部分管理员改不了，所以缺省不要（老样子）
    'need_maintain' => filter_var(env('DOCGEN_NEED_MAINTAIN', false), FILTER_VALIDATE_BOOL),
    // 一条触发最多通知多少人
    'notify_max_recipients' => 200,
    // 试运行时逐个查收件人看不看得到单子：最多查几个人、最多查几秒
    'retry_all_max' => (int) env('DOCGEN_RETRY_ALL_MAX', 200),   // 「全部重试」一次最多几条

    'retry_all_seconds' => 15,   // 「全部重试」一次最多处理这么久，没轮到的再点一次接着来

    'dry_run_check_users' => 50,
    'dry_run_check_seconds' => 8,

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
