#!/usr/bin/env php
<?php
/**
 * jdy2：应用功能拆开卖——没开通的功能，消息任务不能启用、到点不发、手动推不了（契约 product/80）。
 * 用法：php modlock-apply-patches.php <crontab 根目录> [--check]。在 apply-patches.php、billing-apply-patches.php 之后执行。
 * 只往三个已有文件里插几行，加一个新文件 configs/jdy2_modlock.php。可反复跑；锚点数量不符就一个文件都不改、非 0 退出。
 */
if (PHP_SAPI !== 'cli') {
    exit(1);
}
$root = isset($argv[1]) ? rtrim($argv[1], '/') : '';
$check = in_array('--check', $argv, true);
if ($root === '' || !is_file("$root/configs/jdy2_billing.php")) {
    fwrite(STDERR, "用法: php modlock-apply-patches.php <crontab 根目录> [--check]\n");
    exit(2);
}
$hunks = [];
$hunks[] = ['sendmessage.php', <<<'JDY2_A0'
    $found = true;

JDY2_A0, <<<'JDY2_B0'
    require_once __DIR__ . '/configs/jdy2_modlock.php'; // jdy2: module lock (send)
    $jdy2Lock = $targetCid <= 0 ? null : jdy2_modlock_task($pdo, $cid, $arr);
    if ($jdy2Lock !== null) {
        crontab_cli_feedback(true, '', ['cid' => $cid, 'taskid' => $taskmessage_id, 'sent' => 0, 'skipped_module_locked' => true, 'hint' => jdy2_modlock_say($jdy2Lock)]);
        exit(0);
    }

JDY2_B0];
$hunks[] = ['sendcompanymessage.php', <<<'JDY2_A1'
            'hint' => '企业已冻结，本轮不发，也不补发',
        ]);

JDY2_A1, <<<'JDY2_B1'
        exit(0);
    }
    require_once __DIR__ . '/configs/jdy2_modlock.php'; // jdy2: module lock (send)
    $jdy2Lock = jdy2_modlock_task($pdo, $cid, $arr);
    if ($jdy2Lock !== null) {
        if ($jobid > 0 && $jdy2Lock['state'] !== 'UNKNOWN') {
            try {
                $pdo->prepare("UPDATE taskmessagejob SET status = 'skip' WHERE job_id = :jid AND status = 'pending'")->execute([':jid' => $jobid]);
            } catch (PDOException $e) {
            }
        }
        crontab_cli_feedback(true, '', ['cid' => $cid, 'taskid' => $taskmessage_id, 'job_id' => $jobid, 'sent' => 0, 'skipped_module_locked' => true, 'hint' => jdy2_modlock_say($jdy2Lock)]);

JDY2_B1];
$hunks[] = ['apps/unit/controllers/Api.php', <<<'JDY2_A2'
	//即时推送：站内信 MQTT + 微信客服/模板（与到点发送同一套通道）

JDY2_A2, <<<'JDY2_B2'
	/** jdy2: 应用功能拆开卖——任务所属的功能没买就回 403，返回 false（规则见 configs/jdy2_modlock.php） */
	private function jdy2ModuleOpen($cid, $id, $pdo = null, $task = null)
	{
		require_once dirname(__DIR__, 3) . '/configs/jdy2_modlock.php';
		try {
			$pdo = $pdo ?: crontab_pdo($cid);
			if ($task === null) {
				$stmt = $pdo->prepare('SELECT id, projectid FROM taskmessage WHERE id = :id');
				$stmt->execute([':id' => $id]);
				$task = $stmt->fetch() ?: ['id' => $id];
			}
		} catch (\PDOException $e) {
			$this->jsonFail('pdo_exception', [], 500);
			return false;
		}
		$lock = jdy2_modlock_task($pdo, $cid, $task);
		if ($lock === null) {
			return true;
		}
		$this->jsonFail($lock['state'] === 'READONLY' ? 'MODULE_READONLY' : 'MODULE_LOCKED', ['message' => jdy2_modlock_say($lock)], 403);
		return false;
	}


JDY2_B2];
$hunks[] = ['apps/unit/controllers/Api.php', <<<'JDY2_A3'
		$task['id'] = $taskmessage_id;

JDY2_A3, <<<'JDY2_B3'
		if ($cid > 0 && !$this->jdy2ModuleOpen($cid, intval($taskmessage_id), $pdo, $task)) { // jdy2: module lock (push)
			return;
		}

JDY2_B3];
$hunks[] = ['apps/unit/controllers/Api.php', <<<'JDY2_A4'
		if(!$this->requireCompany()) return;
		$res = $this->getdata();
		$id = $this->intParam($res, 'id');
		if ($id <= 0) {
			$this->jsonFail('invalid_id');
			return;
		}
		$status = (!empty($res['status']) && ($res['status'] === '启用' || $res['status'] === '停用')) ? $res['status'] : '停用';

JDY2_A4, <<<'JDY2_B4'
		if ($status === '启用' && !$this->jdy2ModuleOpen($this->company_id, $id)) { // jdy2: module lock (enable)
			return;
		}

JDY2_B4];
$text = [];
$bad = [];
foreach ($hunks as list($f, $anchor, $ins)) {
    if (!isset($text[$f])) {
        $text[$f] = is_file("$root/$f") ? (string)file_get_contents("$root/$f") : '';
    }
    if (strpos($text[$f], $anchor . $ins) !== false) {
        continue;
    }
    if (substr_count($text[$f], $anchor) !== 1) {
        $bad[] = $f . ' 里锚点出现 ' . substr_count($text[$f], $anchor) . ' 次';
        continue;
    }
    $text[$f] = str_replace($anchor, $anchor . $ins, $text[$f]);
}
if ($bad) {
    fwrite(STDERR, "crontab 功能锁补丁：没有安装：\n  ! " . implode("\n  ! ", $bad) . "\n");
    exit(1);
}
if ($check) {
    echo "check 通过\n";
    exit(0);
}
$text = ['configs/jdy2_modlock.php' => (string)file_get_contents(__DIR__ . '/modlock-files/configs/jdy2_modlock.php')] + $text; // 先放新文件，再改用到它的
foreach ($text as $f => $t) {
    if (is_file("$root/$f") && (string)file_get_contents("$root/$f") === $t) {
        echo "  = 未变 $f\n";
        continue;
    }
    $tmp = "$root/$f.modlock.tmp";
    if (file_put_contents($tmp, $t) !== strlen($t)) {
        fwrite(STDERR, "写不进去 $f\n");
        exit(1);
    }
    chmod($tmp, 0644);
    rename($tmp, "$root/$f");
    echo "  + 已改 $f\n";
}
