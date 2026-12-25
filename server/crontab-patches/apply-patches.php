#!/usr/bin/env php
<?php
/**
 * jdy2：给消息中心 crontab（独立上游，不在 overlay 体系里）打审计修复补丁。B 包，2026-12。
 *
 * 用法：php apply-patches.php <crontab 根目录> [--check]
 *   由 server/14-crontab.sh 在它自己的 patch_one 清单之后调用；也可以单独对一份上游副本执行来验收。
 *   --check 只检查锚点、不写任何文件。
 *
 * 为什么不用 14-crontab.sh 里的 patch_one：那个函数是单行 sed 替换，而这批修复要往函数体里插多行代码。
 * 行为保持同一个原则：锚点必须精确出现预期的次数，否则整批都不写、以非 0 退出，让部署脚本停下来由人看；
 * 已经打过（文件里有 marker）就跳过，可以反复执行。
 *
 * 做三件事：
 *   1. 把 files/ 下的新文件复制进去（configs/jdy2_guard.php：全部检查逻辑都在里面，上游文件里只插调用）。
 *   2. 按下面的清单给上游文件打锚点补丁。
 *   3. 删除 static/js/oss.js（Z-003），改 composer.json 的镜像源（Z-135）。
 *
 * 清单（「动了 crontab 上游哪里」以此为准）：
 *   apps/unit/controllers/Api.php   +7 处：引入守卫；构造函数里做登录 / 企业归属 / 定时字段取值检查（Z-007、R2-02）；
 *                                          只有本企业的真实 token 才落盘（Z-058）；上传只收图片（Z-101）；
 *                                          数据工厂任务校验回调地址（Z-057）；站内信只能标自己的已读 / 已确认（R2-08，2 处）
 *   apps/unit/controllers/Api.php   +5 处：谁能管哪些任务（XL，configs/jdy2_scope.php）：构造函数里核对身份、权限和系统范围，三个清单 / 详情按范围给；员工查自己的发送记录只并进任务的显示字段（XL 第 10 节）
 *   apps/unit/controllers/Api.php   +1 处：新增 actDisablecompanyformtasks，表单 / 系统 / 字段删除后停用关联推送任务（XL 第 11 节，configs/jdy2_formtask.php）
 *   sendcompanymessage.php          +1 处：发送前任务挂的系统或表单已删就跳过（XL 第 11 节）
 *   apps/unit/controllers/Protocolapi.php、Protocolstorage.php  各 +1 处：整体关闭（R2-01）
 *   configs/protocol_api.php         2 处：enabled=false、allow_private_range=false（R2-01）
 *   runfactory.php                  +3 处：引入守卫；执行前再查一次回调地址；不跟随重定向（Z-057）
 *   sendmessage.php                 +1 处：普通定时消息同一分钟只跑一次、不重入（Z-124）
 *   sendcompanymessage.php          +1 处：同上
 *   apps/unit/controllers/Api.php   +1 处：表单日期提醒按真实周期排期，每两周 / 每月 / 每年不再当成每天（configs/jdy2_repeat.php）
 *   sendcompanymessage.php          +1 处：表单提醒作业按 fire_at 认年份，明年的作业今年不发
 *   apps/unit/models/Timingtask.php +1 处：建表检查降频（Z-190）
 *   apps/unit/models/Company.php    +1 处：同上
 *   configs/cli_inbox.php           +1 处：同上（收件箱角标轮询每次都走到这里）
 *   web/index.php                   +1 处：健康检查 /up 不进框架，只回 200 / 503（XQ，configs/jdy2_up.php）
 *   composer.json                    2 处：镜像源改 https，去掉 secure-http:false（Z-135）
 *   static/js/oss.js                 删除（Z-003）
 *   vendor/ybluesky/h2o/h2o.php      1 处：时区 'PRC' → 'Asia/Shanghai'（平台后台 W1，去掉无效时区 Notice）
 *
 * 锚点是按上游 d1c0c7d 写的（服务器和本地克隆都是这一版）。14-crontab.sh 里旧的 patch_one 计数是按更新的上游写的，
 * 上游升级后这里的锚点要在新版本上重新核对一遍。
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}
$root = isset($argv[1]) ? rtrim($argv[1], '/') : '';
$checkOnly = in_array('--check', $argv, true);
if ($root === '' || !is_dir($root . '/apps/unit/controllers')) {
    fwrite(STDERR, "用法: php apply-patches.php <crontab 根目录> [--check]\n");
    exit(2);
}

$MARK = 'jdy2-audit:';

/**
 * 每一项：file、marker（插入文本里独有的串）、anchor（上游原文，必须恰好出现 expect 次，默认 1）、
 * mode（after / before / replace）、text。
 */
$patches = [
    // ---------- 健康检查 /up（XQ）：在进框架之前处理，逻辑在 configs/jdy2_up.php ----------
    [
        'file' => 'web/index.php',
        'marker' => "$MARK XQ up",
        'anchor' => "<?php",
        'mode' => 'after',
        'text' => " if (strtok((string) (\$_SERVER['REQUEST_URI'] ?? ''), '?') === '/up') { require dirname(__DIR__) . '/configs/jdy2_up.php'; exit; } // $MARK XQ up\n",
    ],
    // ---------- Api.php ----------
    [
        'file' => 'apps/unit/controllers/Api.php',
        'marker' => "$MARK Z-007 load guard",
        'anchor' => "require_once dirname(__DIR__, 3) . '/configs/cli_delivery.php';\n",
        'mode' => 'after',
        'text' => "require_once dirname(__DIR__, 3) . '/configs/jdy2_guard.php'; // $MARK Z-007 load guard\n",
    ],
    [
        // 上游：/auth/me 失败只把 admin_id 置 0，请求照常继续；cid 不和 token 所属企业比对。
        // 在拿到 /auth/me 结果之后、切企业库和落盘 token 之前拦住。规则见 jdy2_guard_check()。
        'file' => 'apps/unit/controllers/Api.php',
        'marker' => "$MARK Z-007 request guard",
        'anchor' => "\t\t\$user = \$this->getlocaluser(\$auth);\n",
        'mode' => 'after',
        'text' => "\t\t\$jdy2Denied = jdy2_guard_check(\$res, \$user); // $MARK Z-007 request guard\n"
            . "\t\tif (\$jdy2Denied !== null) {\n"
            . "\t\t\t\$this->jsonFail(\$jdy2Denied['error'], \$jdy2Denied['extra'], \$jdy2Denied['status']);\n"
            . "\t\t\texit;\n"
            . "\t\t}\n",
    ],
    [
        // 上游：任何带 cid 的请求都会把本次 Bearer 存成该企业的调云凭证，伪造的 token 也会覆盖真的。
        'file' => 'apps/unit/controllers/Api.php',
        'marker' => "$MARK Z-058 persist own token only",
        'anchor' => "\t\t\t\$this->persistCompanyCloudAuth(\$this->company_id, \$this->authorization);\n",
        'mode' => 'replace',
        'text' => "\t\t\tif (jdy2_guard_may_persist_token(\$user, \$this->company_id)) { // $MARK Z-058 persist own token only\n"
            . "\t\t\t\t\$this->persistCompanyCloudAuth(\$this->company_id, \$this->authorization);\n"
            . "\t\t\t}\n",
    ],
    [
        // 上游：不限类型、上限约 100MB。前端只用它传消息配图。
        'file' => 'apps/unit/controllers/Api.php',
        'marker' => "$MARK Z-101 upload whitelist",
        'anchor' => "\t\tif(isset(\$_FILES['file']['size']) && \$_FILES['file']['size'] > 0){\n"
            . "\t\t\tif(\$_FILES['file']['size'] < 100000000){\n",
        'mode' => 'before',
        'text' => "\t\t\$jdy2UploadError = jdy2_upload_reject(isset(\$_FILES['file']) && is_array(\$_FILES['file']) ? \$_FILES['file'] : []); // $MARK Z-101 upload whitelist\n"
            . "\t\tif (\$jdy2UploadError !== null) {\n"
            . "\t\t\t\$this->jsonFail(\$jdy2UploadError, ['detail' => '只能上传图片（jpg / png / gif / bmp / webp），且不能超过大小上限'], 400);\n"
            . "\t\t\treturn;\n"
            . "\t\t}\n",
    ],
    [
        // 上游：文件名 = 时分秒 + 原文件名，地址不登录就能打开，按时间和常见名字能一个个试出来。加 16 位随机串（S06 附件权限，XD）。
        // 这些图要给微信和站外收件人看，不能要求登录，所以靠猜不到。
        'file' => 'apps/unit/controllers/Api.php',
        'marker' => "$MARK XD random upload name",
        'anchor' => "\t\t\t\t\$file = \$path . '/' . date('His') . \$name;\n",
        'mode' => 'replace',
        'text' => "\t\t\t\t\$file = \$path . '/' . date('His') . bin2hex(random_bytes(8)) . \$name; // $MARK XD random upload name\n",
    ],
    [
        // 上游：回调地址只要求 http(s) 开头，时间字段原样入库再原样拼进 cron 行。
        'file' => 'apps/unit/controllers/Api.php',
        'marker' => "$MARK Z-057 factory task input",
        'anchor' => "\t\tif (\$title === '' || \$taskid <= 0 || !preg_match('#^https?://#i', \$task)) {\n"
            . "\t\t\t\$this->jsonFail('invalid_params');\n"
            . "\t\t\treturn;\n"
            . "\t\t}\n",
        'mode' => 'after',
        'text' => "\t\tif (!jdy2_factory_url_ok(\$task)) { // $MARK Z-057 factory task input\n"
            . "\t\t\t\$this->jsonFail('task_url_not_allowed', ['detail' => '定时任务只能回调平台数据工厂的接口地址'], 400);\n"
            . "\t\t\treturn;\n"
            . "\t\t}\n",
    ],
    [
        // R2-08：上游按自增 recordid 直接改，任何登录用户都能把别人的站内信标成已读 / 已确认。只许改发给自己的。
        'file' => 'apps/unit/controllers/Api.php',
        'marker' => "$MARK R2-08 own platform record only",
        'anchor' => "\t\t\$ok = \$this->timingtaskinfo->edittable('taskmessagesendrecord', \$arr, [\"recordid = '\" . \$recordid . \"'\"]);\n",
        'mode' => 'replace',
        'text' => "\t\t\$ok = \$this->timingtaskinfo->edittable('taskmessagesendrecord', \$arr, [\"recordid = '\" . \$recordid . \"'\", \"adminid = '\" . intval(\$this->admin_id) . \"'\"]); // $MARK R2-08 own platform record only\n",
    ],
    [
        'file' => 'apps/unit/controllers/Api.php',
        'marker' => "$MARK R2-08 own company record only",
        'anchor' => "\t\t\$ok = \$this->companyinfo->edittable('taskmessagesendrecord', \$arr, [\"recordid = '\" . \$recordid . \"'\"]);\n",
        'mode' => 'replace',
        'text' => "\t\t\$ok = \$this->companyinfo->edittable('taskmessagesendrecord', \$arr, [\"recordid = '\" . \$recordid . \"'\", \"adminid = '\" . intval(\$this->admin_id) . \"'\"]); // $MARK R2-08 own company record only\n",
    ],

    // ---------- 谁能管哪些任务（XL，RG-3）----------
    [
        // 上游的企业动作只核对企业，平台动作只核对「是不是平台企业的人」：普通员工就能建、停、删提醒任务，直接给全员发消息。
        // 放在切企业库之前。规则见 configs/jdy2_scope.php。
        'file' => 'apps/unit/controllers/Api.php',
        'marker' => "$MARK XL manage scope",
        'anchor' => "\t\t\$this->company_id = 0;\n",
        'mode' => 'before',
        'text' => "\t\trequire_once dirname(__DIR__, 3) . '/configs/jdy2_scope.php'; // $MARK XL manage scope\n"
            . "\t\t\$jdy2Denied = jdy2_scope_guard(\$res, \$user, \$this->authorization);\n"
            . "\t\tif (\$jdy2Denied !== null) {\n"
            . "\t\t\t\$this->jsonFail(\$jdy2Denied['error'], \$jdy2Denied['extra'], \$jdy2Denied['status']);\n"
            . "\t\t\texit;\n"
            . "\t\t}\n",
    ],
    [
        'file' => 'apps/unit/controllers/Api.php',
        'marker' => "$MARK XL company list scope",
        'anchor' => "\t\t\$messagelist = \$this->companyinfo->gettablelist('taskmessage', \$where);\n",
        'mode' => 'after',
        'text' => "\t\t\$messagelist = jdy2_scope_filter_company(\$messagelist); // $MARK XL company list scope\n",
    ],
    [
        'file' => 'apps/unit/controllers/Api.php',
        'marker' => "$MARK XL platform list scope",
        'anchor' => "\t\t\$messagelist = \$this->timingtaskinfo->gettablelist('taskmessage', \$where);\n",
        'mode' => 'after',
        'text' => "\t\t\$messagelist = jdy2_scope_filter_platform(\$messagelist); // $MARK XL platform list scope\n",
    ],
    [
        'file' => 'apps/unit/controllers/Api.php',
        'marker' => "$MARK XL platform detail scope",
        'anchor' => "\t\t\t\$message = \$this->timingtaskinfo->gettablebywhere('taskmessage', \$where);\n",
        'mode' => 'after',
        'text' => "\t\t\t\$message = jdy2_scope_filter_platform_one(\$message); // $MARK XL platform detail scope\n",
    ],
    [
        // XL 第 10 节：查自己的发送记录（不带 adminid）时，上游把任务整行并进每条记录，员工能看到全部收件人、openid、筛选规则、系统号
        'file' => 'apps/unit/controllers/Api.php',
        'marker' => "$MARK XL send record task fields",
        'anchor' => "\t\t\$this->companyinfo->createtaskmessagesendrecord();\n\t\t\$messagesendrecordlist = \$this->companyinfo->gettablelist('taskmessagesendrecord', \$where);\n\t\t\$list = [];\n\t\tforeach(\$messagesendrecordlist as \$v){\n\t\t\t\$taskmessage = \$this->companyinfo->gettablebywhere('taskmessage', [\"id = '\" . \$v['taskmessage_id'] . \"'\"]);\n",
        'mode' => 'after',
        'text' => "\t\t\t\$taskmessage = jdy2_scope_filter_sendrecord_task(\$taskmessage); // $MARK XL send record task fields\n",
    ],

    // ---------- 表单 / 系统删除后停用关联推送任务（XL 第 11 节，configs/jdy2_formtask.php）----------
    [
        // 网关删表单 / 删系统、forms-service 删字段都在调 Api.disablecompanyformtasks，上游 d1c0c7d 没有这个方法，每次 500。
        // 只给带服务间口令的调用：jdy2_scope.php 把它登记成平台服务动作，这里再核一次。
        'file' => 'apps/unit/controllers/Api.php',
        'marker' => "$MARK XL disable form tasks",
        'anchor' => "\tpublic function updatecrontab()\n",
        'mode' => 'before',
        'text' => "\t/** 表单、系统或字段删除后停用关联的推送任务（$MARK XL disable form tasks；规则见 configs/jdy2_formtask.php） */\n"
            . "\tpublic function actDisablecompanyformtasks()\n"
            . "\t{\n"
            . "\t\trequire_once dirname(__DIR__, 3) . '/configs/jdy2_formtask.php';\n"
            . "\t\tif (!jdy2_scope_is_service()) {\n"
            . "\t\t\t\$this->jsonFail('permission_denied', ['detail' => '该操作只给平台服务调用'], 403);\n"
            . "\t\t\treturn;\n"
            . "\t\t}\n"
            . "\t\tif (!\$this->requireCompany()) return;\n"
            . "\t\t\$res = \$this->getdata();\n"
            . "\t\ttry {\n"
            . "\t\t\t\$out = jdy2_formtask_disable(crontab_pdo(\$this->company_id), crontab_pdo(0), \$this->company_id, is_array(\$res) ? \$res : []);\n"
            . "\t\t} catch (\\Exception \$e) {\n"
            . "\t\t\tjdy2_guard_log('formtask_disable_failed', ['cid' => \$this->company_id, 'error' => get_class(\$e)]);\n"
            . "\t\t\t\$this->jsonFail('disable_failed', [], 500);\n"
            . "\t\t\treturn;\n"
            . "\t\t}\n"
            . "\t\tif (empty(\$out['ok'])) {\n"
            . "\t\t\t\$this->jsonFail(\$out['error'], ['detail' => '要带 systemId，并且带 columnId 加 formDeleted 或 deletedFieldKeys，或者带 systemDeleted']);\n"
            . "\t\t\treturn;\n"
            . "\t\t}\n"
            . "\t\tif (\$out['matched'] > 0) {\n"
            . "\t\t\t\$this->companyinfo->addoperaterecord('disableformtasks', null, \$res, json_encode(\$out['task_ids']), \$this->admin_id, \$this->admin_account);\n"
            . "\t\t\t\$cron = \$this->updatecrontab();\n"
            . "\t\t\tif (\$cron !== '1') {\n"
            . "\t\t\t\t// 任务已停用、跑批行已删；cron 文件没刷新时下一轮执行也会因为任务停用而不发\n"
            . "\t\t\t\tjdy2_guard_log('formtask_cron_refresh_failed', ['cid' => \$this->company_id, 'result' => \$cron]);\n"
            . "\t\t\t}\n"
            . "\t\t}\n"
            . "\t\t\$this->jsonOk(['disabled' => \$out['disabled'], 'matched' => \$out['matched']]);\n"
            . "\t}\n\n",
    ],
    [
        // 企业到期停用：本轮不发（契约 product/67 §8，configs/jdy2_hold.php）
        'file' => 'sendcompanymessage.php',
        'marker' => "$MARK company frozen skip",
        'anchor' => "    \$found = true;\n    \$job = null;\n",
        'mode' => 'after',
        'text' => <<<'PHP'
    require_once __DIR__ . '/configs/jdy2_hold.php'; // jdy2-audit: company frozen skip
    if (jdy2_company_hold($cid)) {
        if ($jobid > 0) {
            try {
                $pdo->prepare("UPDATE taskmessagejob SET status = 'skip' WHERE job_id = :jid AND status = 'pending'")->execute([':jid' => $jobid]);
            } catch (PDOException $e) {
            }
        }
        crontab_cli_feedback(true, '', [
            'cid' => $cid,
            'taskid' => $taskmessage_id,
            'job_id' => $jobid,
            'sent' => 0,
            'skipped_company_frozen' => true,
            'hint' => '企业已冻结，本轮不发，也不补发',
        ]);
        exit(0);
    }

PHP,
    ],
    [
        // 跑批发送前：任务挂的系统或表单已经删了就不发（兜住漏停的任务）
        'file' => 'sendcompanymessage.php',
        'marker' => "$MARK XL deleted form skip",
        'anchor' => "    \$found = true;\n    \$job = null;\n",
        'mode' => 'after',
        'text' => "    require_once __DIR__ . '/configs/jdy2_formtask.php'; // $MARK XL deleted form skip\n"
            . "    if (jdy2_formtask_source_gone(\$pdo, \$arr)) {\n"
            . "        if (\$jobid > 0) {\n"
            . "            try {\n"
            . "                \$pdo->prepare(\"UPDATE taskmessagejob SET status = 'skip' WHERE job_id = :jid AND status = 'pending'\")->execute([':jid' => \$jobid]);\n"
            . "            } catch (PDOException \$e) {\n"
            . "            }\n"
            . "        }\n"
            . "        crontab_cli_feedback(true, '', [\n"
            . "            'cid' => \$cid,\n"
            . "            'taskid' => \$taskmessage_id,\n"
            . "            'job_id' => \$jobid,\n"
            . "            'sent' => 0,\n"
            . "            'skipped_source_deleted' => true,\n"
            . "            'hint' => '任务关联的系统或表单已删除，本轮不发',\n"
            . "        ]);\n"
            . "        exit(0);\n"
            . "    }\n",
    ],

    // ---------- 协议网关：两个控制器整体关闭（R2-01）----------
    [
        // 原因见 jdy2_protocol_gate()。插在构造函数最前面：不管框架用哪种路由写法进到这个控制器，都先过这道闸。
        'file' => 'apps/unit/controllers/Protocolapi.php',
        'marker' => "$MARK R2-01 protocol api closed",
        'anchor' => "class Protocolapi extends Controller\n{\n    public function __construct()\n    {\n",
        'mode' => 'after',
        'text' => "        require_once dirname(__DIR__, 3) . '/configs/jdy2_guard.php'; // $MARK R2-01 protocol api closed\n"
            . "        jdy2_protocol_gate();\n",
    ],
    [
        'file' => 'apps/unit/controllers/Protocolstorage.php',
        'marker' => "$MARK R2-01 protocol storage closed",
        'anchor' => "class Protocolstorage extends Controller\n{\n    public function __construct()\n    {\n",
        'mode' => 'after',
        'text' => "        require_once dirname(__DIR__, 3) . '/configs/jdy2_guard.php'; // $MARK R2-01 protocol storage closed\n"
            . "        jdy2_protocol_gate();\n",
    ],
    [
        // 第二道：就算有人把上面的闸打开，上游配置也不再是「启用 + 允许内网」。口令行不在这里改（不往仓库里写任何口令值）。
        'file' => 'configs/protocol_api.php',
        'marker' => "$MARK R2-01 disabled",
        'anchor' => "    'enabled'        => true,\n",
        'mode' => 'replace',
        'text' => "    'enabled'        => false, // $MARK R2-01 disabled\n",
    ],
    [
        'file' => 'configs/protocol_api.php',
        'marker' => "$MARK R2-01 no private range",
        'anchor' => "    'allow_private_range' => true,\n",
        'mode' => 'replace',
        'text' => "    'allow_private_range' => false, // $MARK R2-01 no private range\n",
    ],

    // ---------- runfactory.php ----------
    [
        'file' => 'runfactory.php',
        'marker' => "$MARK Z-057 load guard",
        'anchor' => "require __DIR__ . '/configs/cli_pdo.php';\n",
        'mode' => 'after',
        'text' => "require_once __DIR__ . '/configs/jdy2_guard.php'; // $MARK Z-057 load guard\n",
    ],
    [
        // 库里可能已经有指向别处的旧任务：执行前再按同一份白名单查一次，不合规的按「地址无效」处理并留记录。
        'file' => 'runfactory.php',
        'marker' => "$MARK Z-057 url allowlist at run",
        'anchor' => "if (\$url === '' || !preg_match('#^https?://#i', \$url)) {\n",
        'mode' => 'replace',
        'text' => "if (\$url === '' || !preg_match('#^https?://#i', \$url) || !jdy2_factory_url_ok(\$url)) { // $MARK Z-057 url allowlist at run\n",
    ],
    [
        // 白名单内的地址如果回 3xx，上游会跟着跳到任意地址，白名单就白做了；同时只允许 http / https 协议。
        'file' => 'runfactory.php',
        'marker' => "$MARK Z-057 no redirect",
        'anchor' => "    CURLOPT_FOLLOWLOCATION => true,\n",
        'mode' => 'replace',
        'text' => "    CURLOPT_FOLLOWLOCATION => false, // $MARK Z-057 no redirect\n"
            . "    CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,\n",
    ],

    // ---------- 定时发送入口：同一分钟只跑一次、不重入 ----------
    [
        'file' => 'sendmessage.php',
        'marker' => "$MARK Z-124 send once",
        'anchor' => "\$stmt = \$pdo->prepare(\"SELECT * FROM taskmessage WHERE id = :id AND status = '启用' AND isdel = '0'\");\n",
        'mode' => 'before',
        'text' => "require_once __DIR__ . '/configs/jdy2_guard.php'; // $MARK Z-124 send once\n"
            . "if (!jdy2_send_once('sendmessage', \$cid, \$taskmessage_id, 0)) {\n"
            . "    crontab_cli_feedback(true, '', [\n"
            . "        'cid' => \$cid,\n"
            . "        'taskid' => \$taskmessage_id,\n"
            . "        'sent' => 0,\n"
            . "        'skipped_duplicate' => true,\n"
            . "        'hint' => '同一任务这一分钟已经执行过，或上一轮还没执行完，本次跳过',\n"
            . "    ]);\n"
            . "    exit(0);\n"
            . "}\n",
    ],
    [
        'file' => 'sendcompanymessage.php',
        'marker' => "$MARK Z-124 send once",
        'anchor' => "\$stmt = \$pdo->prepare(\"SELECT * FROM taskmessage WHERE id = :id AND status = '启用' AND isdel = '0'\");\n",
        'mode' => 'before',
        'text' => "require_once __DIR__ . '/configs/jdy2_guard.php'; // $MARK Z-124 send once\n"
            . "if (!jdy2_send_once('sendcompanymessage', \$cid, \$taskmessage_id, \$jobid)) {\n"
            . "    crontab_cli_feedback(true, '', [\n"
            . "        'cid' => \$cid,\n"
            . "        'taskid' => \$taskmessage_id,\n"
            . "        'sent' => 0,\n"
            . "        'skipped_duplicate' => true,\n"
            . "        'hint' => '同一任务这一分钟已经执行过，或上一轮还没执行完，本次跳过',\n"
            . "    ]);\n"
            . "    exit(0);\n"
            . "}\n",
    ],

    // ---------- 表单日期提醒的重复周期 ----------
    [
        'file' => 'apps/unit/controllers/Api.php',
        'marker' => "$MARK form repeat cycle",
        'anchor' => "\t\t\$end = \$now + 90 * 86400;\n",
        'mode' => 'before',
        'text' => "\t\trequire_once dirname(__DIR__, 3) . '/configs/jdy2_repeat.php'; // $MARK form repeat cycle\n"
            . "\t\treturn jdy2_form_fire_times(\$base, \$repeat, isset(\$taskmessage['repeatend']) ? \$taskmessage['repeatend'] : '', \$now);\n",
    ],
    [
        'file' => 'sendcompanymessage.php',
        'marker' => "$MARK form job year",
        'anchor' => "                \$job = \$jobRow;\n",
        'mode' => 'after',
        'text' => "                require_once __DIR__ . '/configs/jdy2_repeat.php'; // $MARK form job year\n"
            . "                if (!jdy2_form_job_due(isset(\$job['fire_at']) ? \$job['fire_at'] : '', time())) {\n"
            . "                    crontab_cli_feedback(true, '', [\n"
            . "                        'cid' => \$cid,\n"
            . "                        'taskid' => \$taskmessage_id,\n"
            . "                        'job_id' => \$jobid,\n"
            . "                        'sent' => 0,\n"
            . "                        'fire_at' => \$job['fire_at'],\n"
            . "                        'hint' => '还没到这条作业的日期（cron 不带年份），本次跳过',\n"
            . "                    ]);\n"
            . "                    exit(0);\n"
            . "                }\n",
    ],

    // ---------- 建表检查降频 ----------
    [
        'file' => 'apps/unit/models/Timingtask.php',
        'marker' => "$MARK Z-190 schema check throttle",
        'anchor' => "    public function createtaskmessagesendrecord() {\n",
        'mode' => 'after',
        'text' => "\t\trequire_once dirname(__DIR__, 3) . '/configs/jdy2_guard.php'; // $MARK Z-190 schema check throttle\n"
            . "\t\tif (jdy2_schema_fresh_pdo(\$this->pdo, 'model_taskmessagesendrecord')) {\n"
            . "\t\t\treturn;\n"
            . "\t\t}\n",
    ],
    [
        'file' => 'apps/unit/models/Company.php',
        'marker' => "$MARK Z-190 schema check throttle",
        'anchor' => "    public function createtaskmessagesendrecord() {\n",
        'mode' => 'after',
        'text' => "\t\trequire_once dirname(__DIR__, 3) . '/configs/jdy2_guard.php'; // $MARK Z-190 schema check throttle\n"
            . "\t\tif (jdy2_schema_fresh_pdo(\$this->pdo, 'model_taskmessagesendrecord')) {\n"
            . "\t\t\treturn;\n"
            . "\t\t}\n",
    ],
    [
        'file' => 'configs/cli_inbox.php',
        'marker' => "$MARK Z-190 schema check throttle",
        'anchor' => "    \$key = spl_object_hash(\$pdo);\n"
            . "    if (isset(\$done[\$key])) {\n"
            . "        return;\n"
            . "    }\n",
        'mode' => 'after',
        'text' => "    require_once __DIR__ . '/jdy2_guard.php'; // $MARK Z-190 schema check throttle\n"
            . "    if (jdy2_schema_fresh_pdo(\$pdo, 'inbox_columns')) {\n"
            . "        \$done[\$key] = true;\n"
            . "        return;\n"
            . "    }\n",
    ],

    // ---------- vendor/ybluesky/h2o/h2o.php（平台后台 W1，A3 LG0）----------
    [
        // 'PRC' 在服务器的 PHP 时区库里已经不认：每个经过 H2O 的请求都报一条 Notice「Timezone ID 'PRC' is invalid」，
        // 时区还留在 php.ini 默认值。换成同一时区的规范名。
        'file' => 'vendor/ybluesky/h2o/h2o.php',
        'marker' => "date_default_timezone_set('Asia/Shanghai'); // $MARK W1 h2o timezone",
        'anchor' => "date_default_timezone_set('PRC');",
        'mode' => 'replace',
        'text' => "date_default_timezone_set('Asia/Shanghai'); // $MARK W1 h2o timezone",
    ],
    // ---------- composer.json（JSON 里不能写注释，marker 就是替换后的文本本身）----------
    [
        // 明文 http 镜像（而且已经 404）：以后有人重新 composer install 时，依赖包可以被中间人替换。
        'file' => 'composer.json',
        'marker' => '"url": "https://mirrors.aliyun.com/composer/"',
        'anchor' => '"url": "http://packagist.phpcomposer.com"',
        'mode' => 'replace',
        'text' => '"url": "https://mirrors.aliyun.com/composer/"',
    ],
    [
        'file' => 'composer.json',
        'marker' => '"secure-http": true',
        'anchor' => '"secure-http": false',
        'mode' => 'replace',
        'text' => '"secure-http": true',
    ],
];

$failures = [];
$writes = [];     // file => 新内容（全部锚点都对上之后才一次写盘）
$applied = 0;
$skipped = 0;

foreach ($patches as $p) {
    $path = $root . '/' . $p['file'];
    if (!is_file($path)) {
        $failures[] = "{$p['file']}: 文件不存在";
        continue;
    }
    $text = isset($writes[$p['file']]) ? $writes[$p['file']] : file_get_contents($path);
    // 上游文件有 CRLF 的话，锚点和插入文本跟着换
    $anchor = $p['anchor'];
    $insert = $p['text'];
    if (strpos($text, "\r\n") !== false) {
        $anchor = str_replace("\n", "\r\n", $anchor);
        $insert = str_replace("\n", "\r\n", $insert);
    }
    if (strpos($text, $p['marker']) !== false) {
        $skipped++;
        echo "  = 已打过  {$p['file']}  ({$p['marker']})\n";
        continue;
    }
    $expect = isset($p['expect']) ? (int)$p['expect'] : 1;
    $count = substr_count($text, $anchor);
    if ($count !== $expect) {
        $failures[] = "{$p['file']}: 锚点出现 {$count} 次，预期 {$expect} 次（{$p['marker']}）：" . json_encode(substr($p['anchor'], 0, 80), JSON_UNESCAPED_UNICODE);
        continue;
    }
    if ($p['mode'] === 'after') {
        $text = str_replace($anchor, $anchor . $insert, $text);
    } elseif ($p['mode'] === 'before') {
        $text = str_replace($anchor, $insert . $anchor, $text);
    } else {
        $text = str_replace($anchor, $insert, $text);
    }
    $writes[$p['file']] = $text;
    $applied++;
    echo "  + " . ($checkOnly ? '可以打' : '已打上') . "  {$p['file']}  ({$p['marker']})\n";
}

if (!empty($failures)) {
    fwrite(STDERR, "crontab 审计补丁有 " . count($failures) . " 处对不上，一个文件都没有改：\n");
    foreach ($failures as $f) {
        fwrite(STDERR, "  ! $f\n");
    }
    exit(1);
}

if ($checkOnly) {
    echo "check 通过：可打 {$applied} 处，已打过 {$skipped} 处\n";
    exit(0);
}

foreach ($writes as $file => $text) {
    if (file_put_contents($root . '/' . $file, $text) === false) {
        fwrite(STDERR, "写入失败：$file\n");
        exit(1);
    }
}

// 新文件：files/ 下的目录结构原样复制
$src = __DIR__ . '/files';
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
    $rel = substr($f->getPathname(), strlen($src) + 1);
    $dst = $root . '/' . $rel;
    if (!is_dir(dirname($dst))) {
        mkdir(dirname($dst), 0755, true);
    }
    if (!copy($f->getPathname(), $dst)) {
        fwrite(STDERR, "复制失败：$rel\n");
        exit(1);
    }
    echo "  + 新文件  $rel\n";
}

// Z-003：上游仓库里的遗留文件，里面硬编码了一对阿里云 AccessKey，而 static/ 是公网可下载的。
// 线上没有任何页面引用它。删掉文件只是不再继续对外分发，那对 key 本身必须由它的主人去禁用和轮换。
$oss = $root . '/static/js/oss.js';
if (is_file($oss)) {
    if (!unlink($oss)) {
        fwrite(STDERR, "删除失败：static/js/oss.js\n");
        exit(1);
    }
    echo "  - 已删除  static/js/oss.js\n";
}

echo "crontab 审计补丁：新打 {$applied} 处，已打过 {$skipped} 处\n";
exit(0);
