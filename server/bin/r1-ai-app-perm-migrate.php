<?php
/**
 * R1（2026-12-17）AI 应用权限迁移：把旧授权搬进「组织权限 → 管理员权限配置 → 基础设置 → AI 应用权限」，不让现有有权限的人失去权限。
 * 交接单：product/studio-handoff/R1-AI应用权限.md
 *
 * 用法（以 root 在数据库所在机器跑；只动 jdy2_company_N 的 admin_perm_group* 四张表和 jdy2_newcube_ai 的两张表）：
 *   php r1-ai-app-perm-migrate.php            只看计划，不写
 *   php r1-ai-app-perm-migrate.php --apply    写入
 * 连接：默认 root 走本机 socket；可用环境变量 R1_DSN / R1_USER / R1_PASS 改。
 *
 * 每家企业做三件事（一家一个事务；做过的记在 jdy2_newcube_ai.ai_app_perm_migrations，重跑跳过）：
 *  1. 旧「AI 系统设置 → 权限设置」名单（jdy2_newcube_ai.ai_acl_grants）里的管理员：按角色建权限组
 *       只读  → AI 生成系统·查看、AI 问数·提问
 *       编辑  → 再加 AI 生成系统·新建/修改/发布、AI 问数·生成报告、AI 小工具、手动+自动
 *       管理员 → 再加 AI 专家库维护、教程问答
 *     搬好后这些行（以及企业超管的行）挪到 ai_acl_grants_r1_bak 再从原表删掉；普通员工的行留着（权限组只能放管理员），
 *     ai-service 照旧认它们，并在报告里列出来。
 *  2. 自定义页面：原来管理员只要能发布这个栏目就能做页面（page-service 问 company-service 的栏目发布接口）→
 *     凡勾了 formDesignerMaintain=edit 的组补 customPage=edit；第 3 步的组也勾 customPage（栏目发布检查照旧，所以范围不变大）。
 *  3. 问卷管理：原来所有管理员都能管全部问卷 → 建一个「问卷管理 + 自定义页面（R1 迁移）」组，放进全部在职管理员，勾 survey、customPage。
 *     普通员工原来能管自己建的问卷，R1 后不能；报告里列出名下有问卷的员工，请企业超管决定要不要升为管理员。
 */

$apply = in_array('--apply', $argv, true);
$dsn = getenv('R1_DSN') ?: 'mysql:unix_socket=/var/run/mysqld/mysqld.sock;charset=utf8mb4';
$pdo = new PDO($dsn, getenv('R1_USER') ?: 'root', getenv('R1_PASS') ?: '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);

const AI_DB = 'jdy2_newcube_ai';
const ROLE_KEYS = [
    'viewer' => ['aiStudio', 'aiInsight'],
    'editor' => ['aiStudio', 'aiStudioEdit', 'aiInsight', 'aiInsightReport', 'aiTools', 'aiCubeBuild'],
    'admin' => ['aiStudio', 'aiStudioEdit', 'aiInsight', 'aiInsightReport', 'aiTools', 'aiCubeBuild', 'aiExperts', 'aiGuide'],
];
const ROLE_NAMES = ['viewer' => '只读', 'editor' => '编辑', 'admin' => '管理员'];

$pdo->exec('CREATE TABLE IF NOT EXISTS '.AI_DB.'.ai_app_perm_migrations (company_id BIGINT UNSIGNED NOT NULL PRIMARY KEY, done_at DATETIME NOT NULL, report JSON NULL)');
$pdo->exec('CREATE TABLE IF NOT EXISTS '.AI_DB.'.ai_acl_grants_r1_bak LIKE '.AI_DB.'.ai_acl_grants');

$hasSurvey = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA='jdy2_survey' AND TABLE_NAME='surveys'")->fetchColumn() > 0;
$dbs = $pdo->query("SELECT TABLE_SCHEMA FROM information_schema.TABLES WHERE TABLE_NAME='admin_perm_group' AND TABLE_SCHEMA REGEXP '^jdy2_company_[0-9]+$'")->fetchAll(PDO::FETCH_COLUMN);
usort($dbs, static fn ($a, $b) => (int) substr($a, 13) <=> (int) substr($b, 13));

$summary = [];
foreach ($dbs as $db) {
    $cid = (int) substr($db, strlen('jdy2_company_'));
    $done = $pdo->prepare('SELECT done_at FROM '.AI_DB.'.ai_app_perm_migrations WHERE company_id=?');
    $done->execute([$cid]);
    if ($done->fetchColumn()) {
        $summary[] = "企业 {$cid}：已迁移过，跳过";
        continue;
    }
    $q = static function (string $sql, array $args = []) use ($pdo) {
        $st = $pdo->prepare($sql);
        $st->execute($args);

        return $st;
    };

    $users = [];
    // 软删除的账号（deleted_at 有值）company-service 当作不存在，不放进权限组
    $softDel = (int) $q("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=? AND TABLE_NAME='iam_user' AND COLUMN_NAME='deleted_at'", [$db])->fetchColumn() > 0 ? ' AND deleted_at IS NULL' : '';
    foreach ($q("SELECT id, user_id, permission_level FROM `{$db}`.iam_user WHERE company_id=? AND employment_status=1{$softDel}", [$cid])->fetchAll() as $u) {
        $users[(int) $u['user_id']] = ['iam' => (int) $u['id'], 'level' => (string) $u['permission_level']];
    }
    $grants = $q('SELECT id, user_id, role FROM '.AI_DB.'.ai_acl_grants WHERE company_id=?', [$cid])->fetchAll();

    $plan = ['groups' => [], 'move_grant_ids' => [], 'employees_kept' => [], 'custom_page_groups' => [], 'survey_admins' => [], 'survey_employee_owners' => []];
    $byRole = [];
    foreach ($grants as $g) {
        $u = $users[(int) $g['user_id']] ?? null;
        if ($u === null) {
            continue; // 已离职 / 不在本企业：留着不动（ai-service 也按查不到等级处理）
        }
        if ($u['level'] === 'super_admin') {
            $plan['move_grant_ids'][] = (int) $g['id'];
        } elseif ($u['level'] === 'admin' && isset(ROLE_KEYS[$g['role']])) {
            $byRole[$g['role']][] = $u['iam'];
            $plan['move_grant_ids'][] = (int) $g['id'];
        } else {
            $plan['employees_kept'][] = ['user_id' => (int) $g['user_id'], 'role' => $g['role']];
        }
    }
    foreach ($byRole as $role => $iamIds) {
        $plan['groups'][] = ['name' => 'AI 应用权限（原 AI 系统设置·'.ROLE_NAMES[$role].'）', 'keys' => ROLE_KEYS[$role], 'members' => array_values(array_unique($iamIds))];
    }
    $plan['custom_page_groups'] = array_map('intval', $q(
        "SELECT g.id FROM `{$db}`.admin_perm_group g JOIN `{$db}`.admin_perm_group_item i ON i.group_id=g.id AND i.perm_key='formDesignerMaintain' AND i.access_level='edit'
         WHERE g.company_id=? AND g.domain='basic' AND NOT EXISTS (SELECT 1 FROM `{$db}`.admin_perm_group_item c WHERE c.group_id=g.id AND c.perm_key='customPage')",
        [$cid]
    )->fetchAll(PDO::FETCH_COLUMN));
    foreach ($users as $platformUserId => $u) {
        if ($u['level'] === 'admin') {
            $plan['survey_admins'][] = $u['iam'];
        }
    }
    if ($hasSurvey) {
        foreach ($q('SELECT owner_id, COUNT(*) c FROM jdy2_survey.surveys WHERE company_id=? GROUP BY owner_id', [$cid])->fetchAll() as $row) {
            $u = $users[(int) $row['owner_id']] ?? null;
            if ($u !== null && $u['level'] === 'employee') {
                $plan['survey_employee_owners'][] = ['user_id' => (int) $row['owner_id'], 'surveys' => (int) $row['c']];
            }
        }
    }
    if ($plan['survey_admins'] !== []) {
        $plan['groups'][] = ['name' => '问卷管理 + 自定义页面（R1 迁移）', 'keys' => ['survey', 'customPage'], 'members' => $plan['survey_admins']];
    }

    $line = sprintf(
        '企业 %d：新建权限组 %d 个（%s）；旧名单搬走 %d 行，员工旧授权保留 %d 行；补自定义页面的组 %s；名下有问卷的员工 %d 人',
        $cid,
        count($plan['groups']),
        implode('、', array_map(static fn ($g) => $g['name'].' '.count($g['members']).' 人', $plan['groups'])) ?: '无',
        count($plan['move_grant_ids']),
        count($plan['employees_kept']),
        $plan['custom_page_groups'] === [] ? '无' : implode(',', $plan['custom_page_groups']),
        count($plan['survey_employee_owners'])
    );
    $summary[] = $line;
    if (! $apply) {
        continue;
    }

    $pdo->beginTransaction();
    try {
        $now = date('Y-m-d H:i:s');
        $maxSort = (int) $q("SELECT COALESCE(MAX(sort_order),0) FROM `{$db}`.admin_perm_group WHERE company_id=? AND domain='basic'", [$cid])->fetchColumn();
        foreach ($plan['groups'] as $g) {
            $maxSort += 10;
            $q("INSERT INTO `{$db}`.admin_perm_group (company_id, domain, name, sort_order, status, created_by, created_at, updated_at) VALUES (?, 'basic', ?, ?, 1, NULL, ?, ?)", [$cid, $g['name'], $maxSort, $now, $now]);
            $gid = (int) $pdo->lastInsertId();
            foreach ($g['keys'] as $key) {
                $q("INSERT INTO `{$db}`.admin_perm_group_item (company_id, group_id, perm_key, access_level, created_at, updated_at) VALUES (?, ?, ?, 'edit', ?, ?)", [$cid, $gid, $key, $now, $now]);
            }
            foreach ($g['members'] as $iam) {
                $q("INSERT INTO `{$db}`.admin_perm_group_member (company_id, group_id, iam_user_id, created_at, updated_at) VALUES (?, ?, ?, ?, ?)", [$cid, $gid, $iam, $now, $now]);
            }
        }
        foreach ($plan['custom_page_groups'] as $gid) {
            $q("INSERT INTO `{$db}`.admin_perm_group_item (company_id, group_id, perm_key, access_level, created_at, updated_at) VALUES (?, ?, 'customPage', 'edit', ?, ?)", [$cid, $gid, $now, $now]);
        }
        if ($plan['move_grant_ids'] !== []) {
            $in = implode(',', array_map('intval', $plan['move_grant_ids']));
            $pdo->exec('INSERT IGNORE INTO '.AI_DB.'.ai_acl_grants_r1_bak SELECT * FROM '.AI_DB.".ai_acl_grants WHERE id IN ({$in})");
            $pdo->exec('DELETE FROM '.AI_DB.".ai_acl_grants WHERE id IN ({$in})");
        }
        $q('INSERT INTO '.AI_DB.'.ai_app_perm_migrations (company_id, done_at, report) VALUES (?, ?, ?)', [$cid, $now, json_encode($plan, JSON_UNESCAPED_UNICODE)]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        fwrite(STDERR, "企业 {$cid} 失败，已回滚：".$e->getMessage()."\n");
        exit(1);
    }
}

echo ($apply ? "已写入\n" : "只看计划（加 --apply 才写）\n").implode("\n", $summary)."\n";
