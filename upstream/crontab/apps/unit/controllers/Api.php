<?php
namespace app\unit\controllers;
use H2O\web\Controller;

require_once dirname(__DIR__, 3) . '/configs/cli_cloud.php';
require_once dirname(__DIR__, 3) . '/configs/cli_pdo.php';
require_once dirname(__DIR__, 3) . '/configs/cli_filter.php';
require_once dirname(__DIR__, 3) . '/configs/cli_inbox.php';
require_once dirname(__DIR__, 3) . '/configs/cli_weixin.php';
require_once dirname(__DIR__, 3) . '/configs/cli_send.php';
require_once dirname(__DIR__, 3) . '/configs/cli_delivery.php';
require_once dirname(__DIR__, 3) . '/configs/jdy2_billing.php'; // jdy2-billing: load
require_once dirname(__DIR__, 3) . '/configs/jdy2_guard.php'; // jdy2-audit: Z-007 load guard

class Api extends Controller
{
	private $admin_id;			//当前登录用户ID
	private $admin_account;		//当前登录用户
	private $company_id;		//所属企业
	private $companyinfo;		//所属企业类
	private $timingtaskinfo;
	private $requestdata = null;		//缓存 php://input
	private $company_db_error = null;
	/** @var string 本次请求 Authorization（Bearer token），与调云接口共用 */
	private $authorization = '';
	public function __construct()
    {
		header("Access-Control-Allow-Origin:*");
        header("Access-Control-Allow-Methods:GET, POST, OPTIONS, DELETE");
        // 不与 * 同时使用 Credentials，避免浏览器 CORS 异常
        header("Access-Control-Allow-Headers:DNT, X-Mx-ReqToken, Keep-Alive, User-Agent, X-Requested-With, If-Modified-Since, Cache-Control, Content-Type, Accept-Language, Origin, Accept-Encoding, ATJ-Device-Type, ATJ-Token, Authorization");
		if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
			http_response_code(204);
			exit;
		}
		$res = $this->getdata();
		$auth = '';
		// 定时任务公开清单按产品要求免鉴权；其余 Api 仍统一校验 Bearer Token。
		if (!$this->isPublicCrontabListRequest()) {
			$auth = $this->requireAuthorization($res);
			if ($auth === false) {
				exit;
			}
		}
		$this->authorization = $auth;
		$this->timingtaskinfo = new \app\unit\models\Timingtask();
		$this->admin_id = 0;
		$this->admin_account = '';
		$user = $this->getlocaluser($auth);
		$jdy2Denied = jdy2_guard_check($res, $user); // jdy2-audit: Z-007 request guard
		if ($jdy2Denied !== null) {
			$this->jsonFail($jdy2Denied['error'], $jdy2Denied['extra'], $jdy2Denied['status']);
			exit;
		}
		if(!empty($user)){
			$this->admin_id = isset($user['admin_id']) && $user['admin_id'] !== '' ? $user['admin_id'] : 0;
			$this->admin_account = isset($user['admin_account']) ? $user['admin_account'] : '';
		}
		require_once dirname(__DIR__, 3) . '/configs/jdy2_scope.php'; // jdy2-audit: XL manage scope
		$jdy2Denied = jdy2_scope_guard($res, $user, $this->authorization);
		if ($jdy2Denied !== null) {
			$this->jsonFail($jdy2Denied['error'], $jdy2Denied['extra'], $jdy2Denied['status']);
			exit;
		}
		$this->company_id = 0;
		if(isset($res['cid']) && is_numeric($res['cid']) && intval($res['cid']) > 0){
			$this->company_id = intval($res['cid']);
			try {
				$this->companyinfo = new \app\unit\models\Company($this->company_id);
			} catch (\Exception $e) {
				$this->companyinfo = null;
				$this->company_db_error = $e->getMessage();
			}
			if (jdy2_guard_may_persist_token($user, $this->company_id)) { // jdy2-audit: Z-058 persist own token only
				$this->persistCompanyCloudAuth($this->company_id, $this->authorization);
			}
		} elseif (!empty($user['company_id']) && intval($user['company_id']) > 0) {
			$this->company_id = intval($user['company_id']);
		}
    }

	private function isPublicCrontabListRequest()
	{
		$uri = isset($_SERVER['REQUEST_URI']) ? (string)$_SERVER['REQUEST_URI'] : '';
		$path = parse_url($uri, PHP_URL_PATH);
		$path = strtolower(trim(is_string($path) ? $path : '', '/'));
		return $path === 'api.getcrontablist' || $path === 'web/api.getcrontablist';
	}
	
	//获取接口数据
	public function getdata()
    {
		if($this->requestdata !== null){
			return $this->requestdata;
		}
		$res = [];
		$query = $this->request()->get();
		if(is_array($query)){
			$res = $query;
		}
		$raw = file_get_contents('php://input');
		$json = json_decode($raw, true);
		if(is_array($json)){
			$res = array_merge($res, $json);
		}
		$this->requestdata = $res;
		return $this->requestdata;
		
	}

	private function requireCompany()
	{
		if ($this->company_db_error) {
			if (strpos($this->company_db_error, 'company_db_not_found:') === 0) {
				$dbname = substr($this->company_db_error, strlen('company_db_not_found:'));
				$this->jsonFail('company_db_not_found', [
					'detail' => '企业库 ' . $dbname . ' 不存在，不会自动创建',
				], 404);
				return false;
			}
			$this->jsonFail('company_db_error', ['detail' => $this->company_db_error], 500);
			return false;
		}
		if(empty($this->companyinfo) || intval($this->company_id) <= 0){
			$this->jsonFail('cid_required', [], 400);
			return false;
		}
		return true;
	}

	private function jsonOut(array $data, $status = 200)
	{
		if (!headers_sent()) {
			header('Content-Type: application/json; charset=utf-8');
			http_response_code((int)$status);
		}
		echo json_encode($data);
	}

	/**
	 * 列表分页。未传 page 且未传 page_size 时返回原数组，兼容旧客户端。
	 * 传入任一参数时返回 {list,total,page,page_size}。page 从 1 开始，page_size 默认 10，最大 100。
	 * @param array $rows
	 * @param array $res
	 */
	private function emitPagedList($rows, array $res)
	{
		$rows = array_values(is_array($rows) ? $rows : []);
		$asked = (isset($res['page']) && $res['page'] !== '' && $res['page'] !== null)
			|| (isset($res['page_size']) && $res['page_size'] !== '' && $res['page_size'] !== null);
		if (!$asked) {
			echo json_encode($rows);
			return;
		}
		$page = (isset($res['page']) && is_numeric($res['page'])) ? max(1, intval($res['page'])) : 1;
		$pageSize = (isset($res['page_size']) && is_numeric($res['page_size'])) ? intval($res['page_size']) : 10;
		if ($pageSize <= 0) {
			$pageSize = 10;
		}
		if ($pageSize > 100) {
			$pageSize = 100;
		}
		$total = count($rows);
		$this->jsonOut([
			'list' => array_slice($rows, ($page - 1) * $pageSize, $pageSize),
			'total' => $total,
			'page' => $page,
			'page_size' => $pageSize,
		]);
	}

	private function jsonOk(array $extra = [])
	{
		$this->jsonOut(array_merge(['ok' => true], $extra));
	}

	/** @return false */
	private function jsonFail($error, array $extra = [], $status = 400)
	{
		$this->jsonOut(array_merge(['ok' => false, 'error' => $error], $extra), $status);
		return false;
	}

	/**
	 * 所有对外接口及调云前必须带 Authorization；失败已输出 JSON
	 * @return string|false 形如 "Bearer xxx"
	 */
	private function requireAuthorization($res = null)
	{
		$auth = $this->requestAuthorization($res);
		if ($auth === '') {
			return $this->jsonFail('authorization_required', [], 401);
		}
		return $auth;
	}

	/** 安全取整数参数（防 SQL 拼接注入） */
	private function intParam($res, $key, $default = 0)
	{
		if (!isset($res[$key]) || !is_numeric($res[$key])) {
			return (int)$default;
		}
		return (int)$res[$key];
	}

	/**
	 * 读取本次请求 Authorization（与调云 curl 头结构一致：Authorization: Bearer <token>）
	 * 优先 HTTP Authorization 头；其次 JSON/query 的 authorization（兼容）
	 * @param array|null $res
	 * @return string 形如 "Bearer xxx"；无效则为空串
	 */
	private function requestAuthorization($res = null)
	{
		if ($res === null) {
			$res = $this->getdata();
		}
		$auth = '';
		if (function_exists('getallheaders')) {
			$headers = getallheaders();
			if (is_array($headers)) {
				foreach ($headers as $k => $v) {
					if (strcasecmp((string)$k, 'Authorization') === 0) {
						$auth = trim((string)$v);
						break;
					}
				}
			}
		}
		if ($auth === '' && !empty($_SERVER['HTTP_AUTHORIZATION'])) {
			$auth = trim((string)$_SERVER['HTTP_AUTHORIZATION']);
		}
		// Apache/CGI 常见重写
		if ($auth === '' && !empty($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
			$auth = trim((string)$_SERVER['REDIRECT_HTTP_AUTHORIZATION']);
		}
		if ($auth === '' && !empty($res['authorization']) && is_string($res['authorization'])) {
			$auth = trim($res['authorization']);
		} elseif ($auth === '' && !empty($res['Authorization']) && is_string($res['Authorization'])) {
			$auth = trim($res['Authorization']);
		}
		if ($auth === '') {
			return '';
		}
		if (stripos($auth, 'Bearer ') === 0) {
			$token = trim(substr($auth, 7));
			return $token !== '' ? ('Bearer ' . $token) : '';
		}
		// 纯 token 时补齐 Bearer，与外部接口头格式一致
		return 'Bearer ' . ltrim($auth);
	}

	/**
	 * 软删消息后停用关联 timingtask 并重写 crontab
	 * @param string|int $taskId
	 * @param int|null $cid 企业端传 cid；平台端 null 表示按 t_taskid 全部停用
	 */
	private function disableTimingTasksAndRefreshCron($taskId, $cid = null)
	{
		$taskId = intval($taskId);
		if ($taskId <= 0) {
			return '0';
		}
		$where = [
			"t_taskid = '" . $taskId . "'",
			"t_platform = 'crontab'",
		];
		if ($cid !== null && intval($cid) > 0) {
			$where[] = "t_cid = '" . intval($cid) . "'";
		}
		$this->timingtaskinfo->edittable('timingtask', ['t_status' => '停用'], $where);
		return $this->updatecrontab();
	}

	private function typesFilter($res)
	{
		if(!empty($res['types']) && ($res['types'] === 'push' || $res['types'] === 'auto')){
			return "types = '" . $res['types'] . "'";
		}
		return '';
	}

	private function joinIds($ids)
	{
		$list = [];
		foreach((array)$ids as $id){
			$id = trim((string)$id);
			if($id !== '') $list[] = $id;
		}
		return implode(',', $list);
	}

	/** 成员列表 → sendmanids / sendmanopenids */
	private function usersToRecipientIds(array $userlist)
	{
		$ids = [];
		$openids = [];
		foreach ($userlist as $vv) {
			if (!is_array($vv)) {
				continue;
			}
			$uid = '';
			if (isset($vv['user_id']) && $vv['user_id'] !== '' && $vv['user_id'] !== null) {
				$uid = (string)$vv['user_id'];
			} elseif (isset($vv['id']) && $vv['id'] !== '' && $vv['id'] !== null) {
				$uid = (string)$vv['id'];
			}
			if ($uid === '') {
				continue;
			}
			$ids[] = $uid;
			if (isset($vv['weixin_oa_openid']) && $vv['weixin_oa_openid'] !== '') {
				$openids[] = (string)$vv['weixin_oa_openid'];
			} elseif (isset($vv['openid']) && $vv['openid'] !== '') {
				$openids[] = (string)$vv['openid'];
			}
		}
		return [$this->joinIds($ids), $this->joinIds($openids)];
	}

	/** 企业端调云 Token 写入 runtime，供 CLI 执行时刷新成员（不落业务库） */
	private function persistCompanyCloudAuth($cid, $auth)
	{
		$cid = intval($cid);
		if ($cid <= 0 || $auth === '') {
			return;
		}
		$dir = $this->crontabRoot() . DIRECTORY_SEPARATOR . 'runtime' . DIRECTORY_SEPARATOR . 'cloudauth';
		if (!is_dir($dir) && !@mkdir($dir, 0750, true)) {
			return;
		}
		@file_put_contents($dir . DIRECTORY_SEPARATOR . $cid . '.token', $auth, LOCK_EX);
	}

	private function requestId($res)
	{
		return (isset($res['id']) && is_numeric($res['id'])) ? $res['id'] : '';
	}

	/**
	 * 确认机制只接受「不要求确认」「要求确认已读」（click_confirm 为文档里的旧写法，按要求确认已读）。
	 * 未传、null 或空串按「不要求确认」；其它值返回 null，由调用方拒绝。
	 */
	private function confirmMechanismValue($res)
	{
		$raw = isset($res['confirmMechanism']) ? $res['confirmMechanism'] : null;
		if ($raw === null || (is_string($raw) && trim($raw) === '')) {
			return '不要求确认';
		}
		if (!is_string($raw)) {
			return null;
		}
		$value = trim($raw);
		if ($value === 'click_confirm') {
			return '要求确认已读';
		}
		return in_array($value, ['不要求确认', '要求确认已读'], true) ? $value : null;
	}

	private function pushMethodsValue($res)
	{
		if(!isset($res['pushMethods'])) return '';
		return is_array($res['pushMethods']) ? implode(',', $res['pushMethods']) : $res['pushMethods'];
	}

	/** 请求体星期：sendweek 或 week，空则 *（crontab 第 5 段，0 和 7 为周日） */
	private function requestWeek($res)
	{
		$week = isset($res['sendweek']) ? $res['sendweek'] : (isset($res['week']) ? $res['week'] : '*');
		return ($week !== '' && $week !== null) ? (string)$week : '*';
	}

	/** 消息任务时间字段 → timingtask 五段 cron（分 时 日 月 星期） */
	private function timingScheduleFromMessage(array $taskmessage)
	{
		$week = isset($taskmessage['sendweek']) ? $taskmessage['sendweek'] : '';
		if ($week === '') {
			$week = '*';
		}
		return [
			// 消息任务按日历时刻执行。周期会在生成 cron 时把 09 变成 */09。
			't_type' => '定时',
			't_month' => (isset($taskmessage['sendmonth']) && $taskmessage['sendmonth'] !== '') ? $taskmessage['sendmonth'] : '*',
			't_day' => (isset($taskmessage['sendday']) && $taskmessage['sendday'] !== '') ? $taskmessage['sendday'] : '*',
			't_hour' => (isset($taskmessage['sendhour']) && $taskmessage['sendhour'] !== '') ? $taskmessage['sendhour'] : '*',
			't_minute' => (isset($taskmessage['sendminute']) && $taskmessage['sendminute'] !== '') ? $taskmessage['sendminute'] : '0',
			't_week' => $week,
		];
	}
	
	//即时推送：站内信 MQTT + 微信客服/模板（与到点发送同一套通道）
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

	public function actPushmessage()
	{
		$res = $this->getdata();
		$taskmessage_id = isset($res['tid']) ? (string)$res['tid'] : (isset($res['id']) ? (string)$res['id'] : '');
		$cid = 0;
		if (isset($res['cid']) && is_numeric($res['cid'])) {
			$cid = intval($res['cid']);
		}
		$adminRaw = isset($res['adminid']) ? $res['adminid'] : (isset($res['adminids']) ? $res['adminids'] : '');
		$adminids = [];
		foreach (is_array($adminRaw) ? $adminRaw : explode(',', (string)$adminRaw) as $uid) {
			$uid = trim((string)$uid);
			if ($uid !== '' && preg_match('/^[a-zA-Z0-9_-]+$/', $uid)) {
				$adminids[] = $uid;
			}
		}
		$adminids = array_values(array_unique($adminids));
		if ($taskmessage_id === '' || (empty($adminids) && $cid > 0)) {
			$this->jsonFail('invalid_params');
			return;
		}

		$pdo = null;
		$task = [];
		try {
			$pdo = crontab_pdo($cid);
		} catch (\PDOException $e) {
			$this->jsonFail('pdo_exception', [
				'phase' => 'connect_db',
				'detail' => $e->getMessage(),
			], 500);
			return;
		}

		try {
			if ($cid > 0) {
				if (empty($this->companyinfo)) {
					throw new \RuntimeException(
						$this->company_db_error !== null && $this->company_db_error !== ''
							? $this->company_db_error
							: '企业数据库模型初始化失败'
					);
				}
				$this->companyinfo->createtaskmessage();
			} else {
				$this->timingtaskinfo->createtaskmessage();
			}
		} catch (\Exception $e) {
			$this->jsonFail('pdo_exception', [
				'phase' => 'ensure_taskmessage',
				'detail' => $e->getMessage(),
			], 500);
			return;
		}

		try {
			$stmt = $pdo->prepare("SELECT * FROM taskmessage WHERE id = :id AND (isdel = '0' OR isdel IS NULL OR isdel = 0)");
			$stmt->execute([':id' => $taskmessage_id]);
			$row = $stmt->fetch();
			if (is_array($row)) {
				$task = $row;
			}
		} catch (\PDOException $e) {
			$this->jsonFail('pdo_exception', [
				'phase' => 'load_task',
				'detail' => $e->getMessage(),
			], 500);
			return;
		}

		$task['id'] = $taskmessage_id;
		if ($cid > 0 && !$this->jdy2ModuleOpen($cid, intval($taskmessage_id), $pdo, $task)) { // jdy2: module lock (push)
			return;
		}
		$message = isset($res['message']) ? (string)$res['message'] : '';
		if ($message === '' && !empty($task['content'])) {
			$message = (string)$task['content'];
		}
		if ($message === '') {
			$message = 'test';
		}
		foreach (['title', 'sendurl', 'image'] as $k) {
			if (isset($res[$k]) && $res[$k] !== '') {
				$task[$k] = $res[$k];
			}
		}
		if (isset($res['sendcompanyids']) && $res['sendcompanyids'] !== '') {
			$task['sendcompanyids'] = is_array($res['sendcompanyids'])
				? implode(',', $res['sendcompanyids'])
				: (string)$res['sendcompanyids'];
			$task['sendcompany'] = 'specified';
		} elseif (isset($res['enterpriseIds']) && $res['enterpriseIds'] !== '') {
			$task['sendcompanyids'] = is_array($res['enterpriseIds'])
				? implode(',', $res['enterpriseIds'])
				: (string)$res['enterpriseIds'];
			$task['sendcompany'] = 'specified';
		}

		$styleRaw = '';
		if (isset($res['pushMethods'])) {
			$styleRaw = is_array($res['pushMethods']) ? implode(',', $res['pushMethods']) : (string)$res['pushMethods'];
		} elseif (isset($res['sendstyle'])) {
			$styleRaw = is_array($res['sendstyle']) ? implode(',', $res['sendstyle']) : (string)$res['sendstyle'];
		} elseif (!empty($task['sendstyle'])) {
			$styleRaw = (string)$task['sendstyle'];
		}
		$sendstyle = crontab_sendstyle_list($styleRaw);
		if (empty($sendstyle)) {
			$sendstyle = ['站内信'];
		}
		$wantInbox = in_array('站内信', $sendstyle, true);
		$wantWx = in_array('微信', $sendstyle, true);

		$openidRaw = '';
		foreach (['openid', 'openids', 'sendmanopenids'] as $ok) {
			if (isset($res[$ok]) && $res[$ok] !== '' && $res[$ok] !== null) {
				$openidRaw = $res[$ok];
				break;
			}
		}
		if ($openidRaw !== '') {
			$oids = is_array($openidRaw) ? $openidRaw : explode(',', (string)$openidRaw);
			$task['sendmanopenids'] = implode(',', array_values(array_filter(array_map('trim', $oids))));
		}

		$auth = $this->authorization;
		if ($cid > 0 && $auth !== '') {
			$this->persistCompanyCloudAuth($cid, $auth);
		}

		$out = [
			'ok' => true,
			'cid' => $cid,
			'tid' => $taskmessage_id,
			'channels' => $sendstyle,
			'inbox' => null,
			'weixin' => null,
			'exit' => 0,
		];

		if ($cid === 0) {
			$ruleTask = crontab_platform_task_has_rule($task);
			$resolveErrors = [];
			if ($ruleTask) {
				$resolved = crontab_resolve_platform_targets($task, $auth);
				$targets = $resolved['targets'];
				$resolveErrors = $resolved['errors'];
			} else {
				$targets = crontab_delivery_targets_from_ids($adminids, 0);
			}
			$failedResolve = crontab_resolve_failed_errors($resolveErrors);
			if (empty($targets) && empty($failedResolve)) {
				$this->jsonFail($ruleTask ? 'recipients_empty' : 'invalid_params', [
					'hint' => $ruleTask ? '按企业范围和角色没有找到接收人' : '任务没有选人规则时须传 adminid',
					'resolve_errors' => $resolveErrors,
				]);
				return;
			}
			$delivery = crontab_platform_deliver($pdo, $task, $targets, $message, 'push', $auth, $resolveErrors, $sendstyle);
			$out['recipient_source'] = $ruleTask ? 'rule' : 'request';
			$out['batch_id'] = $delivery['batch_id'];
			$out['delivery'] = [
				'targets' => $delivery['targets'],
				'target_companies' => $delivery['target_companies'],
				'sent' => $delivery['sent'],
				'failed' => $delivery['failed'],
				'skipped' => $delivery['skipped'],
				'success_users' => $delivery['success_users'],
				'failed_companies' => $delivery['failed_companies'],
				'resolve_errors' => $delivery['resolve_errors'],
			];
			$out['inbox'] = $delivery['inbox'];
			$out['weixin'] = $delivery['weixin'];
			if ($delivery['failed'] > 0) {
				$out['ok'] = false;
				$out['exit'] = 1;
				$out['error'] = !empty($failedResolve) ? 'resolve_failed' : 'publish_failed';
			}
			$this->jsonOut($out);
			return;
		}

		$jdy2Billing = jdy2_billing_consume($cid, 'messages', count($adminids), jdy2_billing_push_key($cid, $taskmessage_id, $adminids, is_array($res) ? $res : [], $message), intval($this->admin_id), ['ref_type' => 'taskmessage', 'ref_id' => (string)$taskmessage_id]); // jdy2-billing: messages (push)
		if ($jdy2Billing !== null) {
			$this->jsonOut($jdy2Billing['body'], $jdy2Billing['status']);
			return;
		}
		if ($wantInbox) {
			$ids = [];
			$fails = [];
			foreach ($adminids as $adminid) {
				$one = crontab_send_inbox_one($pdo, $task, $cid, $adminid, $message);
				if (!empty($one['ok'])) {
					$ids[] = isset($one['id']) ? $one['id'] : '';
				} else {
					$fails[] = [
						'adminid' => $adminid,
						'phase' => isset($one['phase']) ? $one['phase'] : 'insert_inbox',
						'error' => isset($one['error']) ? $one['error'] : 'publish_failed',
					];
				}
			}
			$inboxOk = empty($fails);
			$out['inbox'] = ['ok' => $inboxOk, 'ids' => $ids];
			if (!$inboxOk) {
				$out['ok'] = false;
				$out['inbox']['errors'] = $fails;
				$out['error'] = 'publish_failed';
				$out['phase'] = isset($fails[0]['phase']) ? $fails[0]['phase'] : 'insert_inbox';
				$out['exit'] = 1;
			}
		}

		if ($wantWx) {
			$wx = crontab_send_weixin_enterprise($cid, $task, $adminids, $message, $auth);
			$out['weixin'] = $wx;
			if (empty($wx['ok'])) {
				$out['ok'] = false;
				$out['exit'] = 1;
				if (empty($out['error'])) {
					$out['error'] = isset($wx['error']) ? $wx['error'] : 'weixin_failed';
				}
			}
		}

		$this->jsonOut($out);
	}
	
	//上传文件
	public function actUploadfile()
	{
		$jdy2UploadError = jdy2_upload_reject(isset($_FILES['file']) && is_array($_FILES['file']) ? $_FILES['file'] : []); // jdy2-audit: Z-101 upload whitelist
		if ($jdy2UploadError !== null) {
			$this->jsonFail($jdy2UploadError, ['detail' => '只能上传图片（jpg / png / gif / bmp / webp），且不能超过大小上限'], 400);
			return;
		}
		if(isset($_FILES['file']['size']) && $_FILES['file']['size'] > 0){
			if($_FILES['file']['size'] < 100000000){
				$path = '../upload/' . date('Ymd');
				if(!is_dir($path)) mkdir($path, 0755);
				$name = isset($_FILES['file']['name']) ? $_FILES['file']['name'] : 'file';
				$file = $path . '/' . date('His') . bin2hex(random_bytes(8)) . $name; // jdy2-audit: XD random upload name
				$file = str_replace(' ', '', $file);
				move_uploaded_file($_FILES['file']['tmp_name'], $file);
				echo $file;
			}
			else echo '2';
		}
		else echo '1';
	}
	
	/** 内部辅助：拉当前用户信息（非 HTTP 路由）。 */
	private function getlocaluser($authorization = '')
    {
		$return = [];
		$auth = $authorization !== '' ? $authorization : $this->authorization;
		if ($auth === '' || empty($this->timingtaskinfo)) {
			return $return;
		}
		$baseUrl = 'http://127.0.0.1:8081/api/v1/auth/me';
		$info = $this->timingtaskinfo->curlget($baseUrl, $auth);
		if($info['code'] != 1){
			return $return;
		}
		$user = (isset($info['data']) && is_array($info['data'])) ? $info['data'] : [];
		if(isset($user['data']) && is_array($user['data'])){
			$user = $user['data'];
		}
		$adminId = '';
		if (isset($user['user_id']) && $user['user_id'] !== '') {
			$adminId = $user['user_id'];
		} elseif (isset($user['id']) && $user['id'] !== '') {
			$adminId = $user['id'];
		}
		$account = '';
		if (isset($user['username'])) {
			$account = $user['username'];
		} elseif (isset($user['account'])) {
			$account = $user['account'];
		} elseif (isset($user['name'])) {
			$account = $user['name'];
		}
		if ($adminId !== '') {
			$companyId = 0;
			foreach (['company_id', 'companyId', 'cid'] as $k) {
				if (isset($user[$k]) && is_numeric($user[$k]) && intval($user[$k]) > 0) {
					$companyId = intval($user[$k]);
					break;
				}
			}
			$return = ['admin_id' => $adminId, 'admin_account' => $account, 'company_id' => $companyId];
		}
		return $return;
	}
		
	/** 内部辅助：拉平台客户列表（非 HTTP 路由）。按响应 total 翻页取全。 */
	private function getcompany($authorization = '')
    {
		$auth = $authorization !== '' ? $authorization : $this->authorization;
		$res = crontab_cloud_list_all('http://127.0.0.1:8081/api/v1/platform/customers', $auth);
		return $res['items'];
	}
	
	/** 内部辅助：拉企业成员（非 HTTP 路由）。接口为 GET + Authorization + X-Company-Id。 */
	private function getmembers($company_id, $authorization = '')
    {
		$return = [];
		$auth = $authorization !== '' ? $authorization : $this->authorization;
		$baseUrl = 'http://127.0.0.1:8081/api/v1/platform/customers/' . $company_id . '/accounts';
		$info = $this->timingtaskinfo->curlget($baseUrl, $auth);		
		if($info['code'] == 1){
			$data = (isset($info['data']) && is_array($info['data'])) ? $info['data'] : [];
			if(isset($data['items']) && is_array($data['items'])){
				$return = $data['items'];
			}	
		}
		return $return;
	}

	/** 内部辅助：按部门拉组织成员（非 HTTP 路由）。GET /api/v1/org/members + X-Company-Id + dept_id。 */
	private function getorganizationmembers($dept_id, $authorization = '', $company_id = '')
	{
		$auth = $authorization !== '' ? $authorization : $this->authorization;
		$cid = $company_id !== '' ? $company_id : $this->company_id;
		$dept_id = trim((string)$dept_id);
		if ($dept_id === '') {
			return [];
		}
		$baseUrl = 'http://127.0.0.1:8081/api/v1/org/members';
		$list = $this->timingtaskinfo->getpageall($baseUrl, 'get', $auth, $cid, ['dept_id' => $dept_id]);
		return is_array($list) ? $list : [];
	}
	
	/********** 操作记录 **********/
	/** 当前登录用户操作记录：表 crontaboperaterecord_{admin_id}，按 timer 倒序 */
	public function actCrontaboperaterecordlist()
	{
		$adminId = $this->admin_id;
		if ($adminId === null || $adminId === '' || !is_numeric($adminId)) {
			$adminId = '0';
		}
		$adminId = (string)intval($adminId);
		$table = 'crontaboperaterecord_' . $adminId;
		if (intval($this->company_id) > 0) {
			if (!$this->requireCompany()) {
				return;
			}
			$this->companyinfo->createoperaterecord($adminId);
			$list = $this->companyinfo->gettablelist($table, null, 'timer desc, o_id desc');
		} else {
			$this->timingtaskinfo->createoperaterecord($adminId);
			$list = $this->timingtaskinfo->gettablelist($table, null, 'timer desc, o_id desc');
		}
		$res = $this->getdata();
		$this->emitPagedList(is_array($list) ? $list : [], is_array($res) ? $res : []);
	}

	/**
	 * 读取当前项目生成的 cron 文件，并为每项补充时间与功能说明。
	 */
	public function actGetcrontablist()
	{
		if (!headers_sent()) {
			header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
			header('Pragma: no-cache');
		}
		$file = '/opt/jdy2/crontab/crontab/1146645215.cron';
		try {
			$cfg = \H2O::getAppConfigs();
			if (!empty($cfg['CRONTAB_LIST_FILE']) && is_string($cfg['CRONTAB_LIST_FILE'])) {
				$file = trim($cfg['CRONTAB_LIST_FILE']);
			}
		} catch (\Exception $e) {
		}
		if ($file === '') {
			$this->renderCrontabErrorHtml(500, '配置错误', 'CRONTAB_LIST_FILE 未配置。');
			return;
		}
		if (!is_file($file)) {
			$this->renderCrontabErrorHtml(
				404,
				'定时任务文件尚未生成',
				'请先启用或更新任务，由 Timingtask::updateCrontabFiles() 生成 cron 文件。',
				$file
			);
			return;
		}
		if (!is_readable($file)) {
			$this->renderCrontabErrorHtml(
				500,
				'定时任务文件不可读',
				'请为 PHP-FPM 运行用户添加该 cron 文件的只读权限。',
				$file
			);
			return;
		}
		$raw = @file_get_contents($file);
		if ($raw === false) {
			$this->renderCrontabErrorHtml(500, '读取失败', '无法读取当前项目生成的 cron 文件。', $file);
			return;
		}
		$lines = preg_split('/\r\n|\r|\n/', $raw);
		$parsed = $this->parseCrontabList(is_array($lines) ? $lines : []);
		$this->renderCrontabListHtml($file, $raw, $parsed);
	}

	private function escapeCrontabHtml($value)
	{
		return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
	}

	private function renderCrontabErrorHtml($status, $title, $message, $file = '')
	{
		if (!headers_sent()) {
			http_response_code((int)$status);
			header('Content-Type: text/html; charset=utf-8');
			header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; base-uri 'none'; frame-ancestors 'none'");
		}
		$titleHtml = $this->escapeCrontabHtml($title);
		$messageHtml = $this->escapeCrontabHtml($message);
		$fileHtml = $file !== '' ? '<code>' . $this->escapeCrontabHtml($file) . '</code>' : '';
		echo '<!doctype html><html lang="zh-CN"><head><meta charset="utf-8">'
			. '<meta name="viewport" content="width=device-width,initial-scale=1">'
			. '<title>' . $titleHtml . ' - Crontab</title>'
			. '<style>*{box-sizing:border-box}body{margin:0;min-height:100vh;display:grid;place-items:center;padding:24px;'
			. 'font-family:-apple-system,BlinkMacSystemFont,"Segoe UI","Microsoft YaHei",sans-serif;color:#172033;'
			. 'background:linear-gradient(145deg,#eef4ff,#f8fbff 52%,#eefaf7)}'
			. '.box{width:min(620px,100%);background:#fff;border:1px solid #e4eaf3;border-radius:20px;padding:34px;'
			. 'box-shadow:0 20px 55px rgba(31,52,86,.12)}'
			. '.status{display:inline-flex;padding:6px 11px;border-radius:999px;background:#fff0f0;color:#c23b3b;font-size:13px;font-weight:700}'
			. 'h1{font-size:25px;margin:18px 0 10px}p{margin:0;color:#61708a;line-height:1.75}'
			. 'code{display:block;margin-top:18px;padding:13px 15px;border-radius:10px;background:#f5f7fb;color:#394862;overflow-wrap:anywhere}'
			. 'a{display:inline-block;margin-top:24px;color:#316bd6;text-decoration:none;font-weight:700}</style></head><body>'
			. '<main class="box"><span class="status">HTTP ' . intval($status) . '</span><h1>' . $titleHtml . '</h1>'
			. '<p>' . $messageHtml . '</p>' . $fileHtml
			. '<a href="/api.getcrontablist">重新加载定时任务清单 →</a></main></body></html>';
	}

	private function renderCrontabListHtml($file, $raw, array $parsed)
	{
		if (!headers_sent()) {
			header('Content-Type: text/html; charset=utf-8');
			header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; base-uri 'none'; frame-ancestors 'none'");
		}
		$items = isset($parsed['items']) && is_array($parsed['items']) ? $parsed['items'] : [];
		$environment = isset($parsed['environment']) && is_array($parsed['environment']) ? $parsed['environment'] : [];
		$annotated = isset($parsed['annotated_crontab']) ? $parsed['annotated_crontab'] : '';
		$fetchedAt = date('Y-m-d H:i:s');
		$modifiedAt = @filemtime($file);
		$modifiedAt = $modifiedAt !== false ? date('Y-m-d H:i:s', $modifiedAt) : '未知';
		$itemsHtml = '';
		foreach ($items as $item) {
			$function = isset($item['function_description']) ? $item['function_description'] : '';
			$typeClass = 'type-default';
			$typeLabel = '定时命令';
			if (strpos($function, '企业消息推送') === 0) {
				$typeClass = 'type-company';
				$typeLabel = '企业消息';
			} elseif (strpos($function, '套餐到期提醒') === 0) {
				$typeClass = 'type-expiry';
				$typeLabel = '套餐到期提醒';
			} elseif (strpos($function, '套餐宽限提醒') === 0) {
				$typeClass = 'type-grace';
				$typeLabel = '套餐宽限提醒';
			} elseif (strpos($function, '平台消息推送') === 0) {
				$typeClass = 'type-platform';
				$typeLabel = '平台消息';
			} elseif (strpos($function, '数据工厂任务') === 0) {
				$typeClass = 'type-factory';
				$typeLabel = '数据工厂';
			} elseif (strpos($function, 'MQTT 消息发布') === 0) {
				$typeClass = 'type-mqtt';
				$typeLabel = 'MQTT';
			} elseif (strpos($function, '同步 Crontab') === 0) {
				$typeClass = 'type-sync';
				$typeLabel = '系统同步';
			}
			$comment = !empty($item['comment']) ? $item['comment'] : '无额外注释';
			$itemsHtml .= '<article class="task-card">'
				. '<div class="task-index">' . intval($item['index']) . '</div>'
				. '<div class="task-main"><div class="task-title-row">'
				. '<span class="type-badge ' . $typeClass . '">' . $typeLabel . '</span>'
				. '<h2>' . $this->escapeCrontabHtml($function) . '</h2></div>'
				. '<div class="task-meta"><div><span>执行时间</span><strong>'
				. $this->escapeCrontabHtml($item['schedule_description']) . '</strong></div>'
				. '<div><span>Cron 表达式</span><code class="schedule">'
				. $this->escapeCrontabHtml($item['schedule']) . '</code></div>'
				. '<div><span>任务注释</span><strong>' . $this->escapeCrontabHtml($comment) . '</strong></div></div>'
				. '<div class="command-wrap"><span>执行命令</span><code>'
				. $this->escapeCrontabHtml($item['command']) . '</code></div></div></article>';
		}
		if ($itemsHtml === '') {
			$itemsHtml = '<div class="empty"><div class="empty-icon">0</div><h2>当前没有启用的定时任务</h2>'
				. '<p>cron 文件存在，但其中没有可执行的任务配置。</p></div>';
		}
		$environmentHtml = '';
		foreach ($environment as $line) {
			$environmentHtml .= '<code class="env-chip">' . $this->escapeCrontabHtml($line) . '</code>';
		}
		if ($environmentHtml === '') {
			$environmentHtml = '<span class="muted">未配置额外环境变量</span>';
		}
		$fileHtml = $this->escapeCrontabHtml($file);
		$rawHtml = $this->escapeCrontabHtml($raw);
		$annotatedHtml = $this->escapeCrontabHtml($annotated);
		echo '<!doctype html><html lang="zh-CN"><head><meta charset="utf-8">'
			. '<meta name="viewport" content="width=device-width,initial-scale=1">'
			. '<meta name="color-scheme" content="light"><title>定时任务管理器 - Crontab</title>'
			. '<style>'
			. ':root{--ink:#182237;--muted:#6a7890;--line:#e3e9f2;--panel:#fff;--blue:#316bd6;--blue-soft:#edf4ff}'
			. '*{box-sizing:border-box}body{margin:0;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI","Microsoft YaHei",sans-serif;'
			. 'color:var(--ink);background:#f3f6fb;line-height:1.55}.hero{position:relative;overflow:hidden;color:#fff;'
			. 'background:linear-gradient(125deg,#142b55 0%,#2458ad 56%,#1f8a86 115%);padding:44px 24px 92px}'
			. '.hero:before,.hero:after{content:"";position:absolute;border-radius:50%;background:rgba(255,255,255,.07)}'
			. '.hero:before{width:330px;height:330px;right:-90px;top:-190px}.hero:after{width:190px;height:190px;left:9%;bottom:-135px}'
			. '.hero-inner,.container{width:min(1180px,100%);margin:auto;position:relative}.eyebrow{font-size:13px;font-weight:750;'
			. 'letter-spacing:.13em;text-transform:uppercase;color:#bcd2ff}.hero h1{font-size:clamp(30px,5vw,46px);margin:9px 0 8px;'
			. 'letter-spacing:-.03em}.hero p{margin:0;color:#dce8ff;font-size:15px}.live{display:inline-flex;align-items:center;gap:8px;'
			. 'margin-top:20px;padding:7px 12px;border:1px solid rgba(255,255,255,.22);border-radius:999px;background:rgba(255,255,255,.1);font-size:13px}'
			. '.live:before{content:"";width:8px;height:8px;border-radius:50%;background:#61e6ae;box-shadow:0 0 0 5px rgba(97,230,174,.14)}'
			. '.container{margin-top:-58px;padding:0 22px 54px}.summary{display:grid;grid-template-columns:1.15fr 1fr 1fr;gap:15px;margin-bottom:28px}'
			. '.summary-card{background:rgba(255,255,255,.98);border:1px solid rgba(220,228,240,.95);border-radius:17px;padding:20px 22px;'
			. 'box-shadow:0 13px 35px rgba(24,43,75,.09)}.summary-card span{display:block;color:var(--muted);font-size:12px;font-weight:700;'
			. 'letter-spacing:.06em;margin-bottom:7px}.summary-card strong{font-size:20px}.summary-card.primary strong{font-size:34px;color:var(--blue)}'
			. '.summary-card code{display:block;font-size:12px;color:#40506b;overflow-wrap:anywhere;background:#f5f7fa;padding:8px 10px;border-radius:8px}'
			. '.section-heading{display:flex;align-items:end;justify-content:space-between;gap:16px;margin:28px 2px 14px}'
			. '.section-heading h2{font-size:21px;margin:0}.section-heading p{margin:3px 0 0;color:var(--muted);font-size:13px}'
			. '.task-list{display:grid;gap:13px}.task-card{position:relative;display:grid;grid-template-columns:48px 1fr;gap:8px;background:var(--panel);'
			. 'border:1px solid var(--line);border-radius:16px;padding:20px 22px 20px 15px;box-shadow:0 5px 18px rgba(30,48,78,.045);transition:.18s ease}'
			. '.task-card:hover{transform:translateY(-2px);box-shadow:0 12px 28px rgba(30,48,78,.09);border-color:#ccd9ec}'
			. '.task-index{width:32px;height:32px;display:grid;place-items:center;border-radius:10px;background:#f0f4fa;color:#60718e;font-weight:800;font-size:13px}'
			. '.task-title-row{display:flex;align-items:center;gap:10px;flex-wrap:wrap}.task-title-row h2{font-size:16px;margin:0;letter-spacing:-.01em}'
			. '.type-badge{padding:4px 9px;border-radius:999px;font-size:11px;font-weight:800;white-space:nowrap}.type-company{background:#eaf2ff;color:#2563c4}'
			. '.type-platform{background:#f1ebff;color:#7048bd}.type-expiry{background:#fff1e8;color:#c25112}.type-grace{background:#fde8ef;color:#b4234d}.type-factory{background:#fff2df;color:#a96105}.type-mqtt{background:#e5f8f7;color:#137c77}'
			. '.type-sync{background:#eaf8ee;color:#2b8050}.type-default{background:#edf0f5;color:#58667c}.task-meta{display:grid;grid-template-columns:1.2fr .9fr 1fr;'
			. 'gap:10px;margin-top:16px}.task-meta>div{min-width:0;padding:11px 12px;border-radius:10px;background:#f8fafc}.task-meta span,.command-wrap>span{'
			. 'display:block;color:#7a879b;font-size:11px;font-weight:700;margin-bottom:5px}.task-meta strong{display:block;font-size:13px;overflow-wrap:anywhere}'
			. 'code{font-family:"SFMono-Regular",Consolas,"Liberation Mono",monospace}.schedule{font-weight:800;color:#295cac;font-size:13px}'
			. '.command-wrap{margin-top:10px;padding:11px 12px;border-radius:10px;background:#172238}.command-wrap>span{color:#94a7c7}'
			. '.command-wrap code{display:block;color:#d8e5f7;font-size:12px;white-space:pre-wrap;overflow-wrap:anywhere}.extras{display:grid;gap:12px;margin-top:30px}'
			. 'details{background:#fff;border:1px solid var(--line);border-radius:14px;overflow:hidden}summary{cursor:pointer;padding:16px 18px;font-weight:750;'
			. 'list-style:none}summary::-webkit-details-marker{display:none}summary:after{content:"＋";float:right;color:#71809a}details[open] summary:after{content:"−"}'
			. 'details>div{border-top:1px solid var(--line);padding:16px 18px}.env-chip{display:inline-block;margin:4px 7px 4px 0;padding:7px 9px;'
			. 'border-radius:8px;background:#eef3f9;color:#455570;font-size:12px}pre{margin:0;max-height:420px;overflow:auto;padding:16px;border-radius:10px;'
			. 'background:#121c2f;color:#d5e2f5;font:12px/1.65 "SFMono-Regular",Consolas,monospace;white-space:pre}.muted{color:var(--muted);font-size:13px}'
			. '.empty{text-align:center;background:#fff;border:1px dashed #cad5e5;border-radius:16px;padding:48px 20px}.empty-icon{width:54px;height:54px;'
			. 'display:grid;place-items:center;margin:0 auto 14px;border-radius:50%;background:#edf4ff;color:#316bd6;font-size:20px;font-weight:800}.empty h2{margin:0 0 5px;font-size:18px}'
			. '.empty p{margin:0;color:var(--muted)}footer{text-align:center;color:#8290a5;font-size:12px;margin-top:30px}'
			. '@media(max-width:760px){.hero{padding:34px 20px 82px}.container{padding:0 14px 36px}.summary{grid-template-columns:1fr}.task-card{grid-template-columns:1fr;padding:17px}'
			. '.task-index{display:none}.task-meta{grid-template-columns:1fr}.section-heading{align-items:start;flex-direction:column}.summary-card.primary strong{font-size:29px}}'
			. '</style></head><body><header class="hero"><div class="hero-inner"><div class="eyebrow">Jindian Cloud · Scheduler</div>'
			. '<h1>定时任务管理器</h1><p>当前项目生成的 Cron 任务清单与执行配置</p><div class="live">只读实时视图</div></div></header>'
			. '<main class="container"><section class="summary">'
			. '<div class="summary-card primary"><span>启用任务</span><strong>' . count($items) . '</strong></div>'
			. '<div class="summary-card"><span>文件更新时间</span><strong>' . $this->escapeCrontabHtml($modifiedAt) . '</strong></div>'
			. '<div class="summary-card"><span>配置来源</span><code>' . $fileHtml . '</code></div></section>'
			. '<div class="section-heading"><div><h2>任务清单</h2><p>按 cron 文件中的实际顺序展示</p></div><span class="muted">页面刷新：'
			. $this->escapeCrontabHtml($fetchedAt) . '</span></div><section class="task-list">' . $itemsHtml . '</section>'
			. '<section class="extras"><details><summary>环境变量</summary><div>' . $environmentHtml . '</div></details>'
			. '<details><summary>带功能注释的 Cron 内容</summary><div><pre>' . $annotatedHtml . '</pre></div></details>'
			. '<details><summary>原始 Cron 文件</summary><div><pre>' . $rawHtml . '</pre></div></details></section>'
			. '<footer>Crontab API · OpenAPI 2.13.0 · 公开只读页面</footer></main></body></html>';
	}

	private function parseCrontabList(array $lines)
	{
		$items = [];
		$environment = [];
		$comments = [];
		$annotated = [];
		foreach ($lines as $line) {
			$line = rtrim((string)$line, "\r\n");
			$trimmed = trim($line);
			if ($trimmed === '') {
				continue;
			}
			if (strpos($trimmed, '#') === 0) {
				$comment = trim(substr($trimmed, 1));
				if ($comment !== ''
					&& strpos($comment, 'CRONTAB定时任务') === false
					&& strpos($comment, '不再每 2 分钟') === false
					&& strpos($comment, '使用CRONTAB配置更新') === false) {
					$comments[] = $comment;
				}
				continue;
			}
			if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*\s*=/', $trimmed)) {
				$environment[] = $trimmed;
				$annotated[] = $trimmed;
				continue;
			}
			$schedule = '';
			$command = '';
			$fields = [
				'minute' => '',
				'hour' => '',
				'day' => '',
				'month' => '',
				'week' => '',
			];
			if (preg_match('/^(@(?:reboot|yearly|annually|monthly|weekly|daily|midnight|hourly))\s+(.+)$/i', $trimmed, $m)) {
				$schedule = strtolower($m[1]);
				$command = trim($m[2]);
			} elseif (preg_match('/^(\S+)\s+(\S+)\s+(\S+)\s+(\S+)\s+(\S+)\s+(.+)$/', $trimmed, $m)) {
				$fields = [
					'minute' => $m[1],
					'hour' => $m[2],
					'day' => $m[3],
					'month' => $m[4],
					'week' => $m[5],
				];
				$schedule = implode(' ', array_values($fields));
				$command = trim($m[6]);
			} else {
				$comments = [];
				continue;
			}
			if (stripos($command, '/var/spool/cron/root') !== false && stripos($command, 'cp ') !== false) {
				$comments = [];
				continue;
			}
			$scheduleDescription = $this->describeCrontabSchedule($schedule, $fields);
			$functionDescription = $this->describeCrontabCommand($command);
			if ((strpos($functionDescription, '套餐到期提醒') === 0 || strpos($functionDescription, '套餐宽限提醒') === 0)
				&& preg_match('/(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})/', implode(' ', $comments), $fireAt)) {
				$scheduleDescription = $fireAt[1] . ' 执行一次';
			}
			$item = [
				'index' => count($items) + 1,
				'enabled' => true,
				'comment' => implode('；', $comments),
				'schedule' => $schedule,
				'schedule_description' => $scheduleDescription,
				'function_description' => $functionDescription,
				'minute' => $fields['minute'],
				'hour' => $fields['hour'],
				'day' => $fields['day'],
				'month' => $fields['month'],
				'week' => $fields['week'],
				'command' => $command,
				'raw' => $trimmed,
			];
			$items[] = $item;
			foreach ($comments as $comment) {
				$annotated[] = '# ' . $comment;
			}
			$annotated[] = '# 配置时间：' . $scheduleDescription . '（' . $schedule . '）';
			$annotated[] = '# 功能说明：' . $functionDescription;
			$annotated[] = $trimmed;
			$annotated[] = '';
			$comments = [];
		}
		return [
			'items' => $items,
			'environment' => $environment,
			'annotated_crontab' => rtrim(implode(PHP_EOL, $annotated)),
		];
	}

	private function describeCrontabSchedule($schedule, array $fields)
	{
		$macros = [
			'@reboot' => '服务器启动后执行',
			'@yearly' => '每年 1 月 1 日 00:00 执行',
			'@annually' => '每年 1 月 1 日 00:00 执行',
			'@monthly' => '每月 1 日 00:00 执行',
			'@weekly' => '每周日 00:00 执行',
			'@daily' => '每天 00:00 执行',
			'@midnight' => '每天 00:00 执行',
			'@hourly' => '每小时第 0 分执行',
		];
		if (isset($macros[$schedule])) {
			return $macros[$schedule];
		}
		$minute = $fields['minute'];
		$hour = $fields['hour'];
		$day = $fields['day'];
		$month = $fields['month'];
		$week = $fields['week'];
		if ($minute === '*' && $hour === '*' && $day === '*' && $month === '*' && $week === '*') {
			return '每分钟执行';
		}
		if (preg_match('/^\*\/(\d+)$/', $minute, $m)
			&& $hour === '*' && $day === '*' && $month === '*' && $week === '*') {
			return '每 ' . intval($m[1]) . ' 分钟执行';
		}
		if (is_numeric($minute) && $hour === '*' && $day === '*' && $month === '*' && $week === '*') {
			return '每小时第 ' . intval($minute) . ' 分执行';
		}
		if (preg_match('/^\*\/(\d+)$/', $hour, $m)
			&& is_numeric($minute) && $day === '*' && $month === '*' && $week === '*') {
			return '每 ' . intval($m[1]) . ' 小时的第 ' . intval($minute) . ' 分执行';
		}
		if (is_numeric($minute) && is_numeric($hour)) {
			$time = sprintf('%02d:%02d', intval($hour), intval($minute));
			if ($day === '*' && $month === '*' && $week === '*') {
				return '每天 ' . $time . ' 执行';
			}
			if ($day === '*' && $month === '*' && $week !== '*') {
				return '每周' . $this->describeCrontabWeek($week) . ' ' . $time . ' 执行';
			}
			if (is_numeric($day) && $month === '*' && $week === '*') {
				return '每月 ' . intval($day) . ' 日 ' . $time . ' 执行';
			}
			if (is_numeric($day) && is_numeric($month) && $week === '*') {
				return '每年 ' . intval($month) . ' 月 ' . intval($day) . ' 日 ' . $time . ' 执行';
			}
		}
		return '按 Cron 表达式 ' . $schedule . ' 执行';
	}

	private function describeCrontabWeek($week)
	{
		$names = [
			'0' => '日',
			'1' => '一',
			'2' => '二',
			'3' => '三',
			'4' => '四',
			'5' => '五',
			'6' => '六',
			'7' => '日',
		];
		$result = [];
		foreach (explode(',', (string)$week) as $one) {
			$one = trim($one);
			$result[] = isset($names[$one]) ? $names[$one] : $one;
		}
		return implode('、', $result);
	}

	private function describeCrontabCommand($command)
	{
		if (preg_match('/sendcompanymessage\.php\s+(\d+)\s+(\d+)(?:\s+(\d+))?/', $command, $m)) {
			$description = '企业消息推送：企业ID=' . $m[1] . '，任务ID=' . $m[2];
			if (!empty($m[3])) {
				$description .= '，表单作业ID=' . $m[3];
			}
			return $description;
		}
		if (preg_match('/sendmessage\.php\s+(\d+)\s+(\d+)(?:\s+(\S+))?/', $command, $m)) {
			if (isset($m[3]) && $m[3] === 'package_expiry') {
				return '套餐到期提醒：目标企业ID=' . $m[1] . '，任务ID=' . $m[2];
			}
			if (isset($m[3]) && $m[3] === 'package_grace') {
				return '套餐宽限提醒：目标企业ID=' . $m[1] . '，任务ID=' . $m[2];
			}
			if ($m[1] === '0') {
				return '平台消息推送：任务ID=' . $m[2];
			}
			return '平台消息推送：目标企业ID=' . $m[1] . '，任务ID=' . $m[2];
		}
		if (preg_match('/runfactory\.php\s+(\d+)\s+(\d+)\s+(\d+)/', $command, $m)) {
			return '数据工厂任务：企业ID=' . $m[1] . '，管理员ID=' . $m[2] . '，任务ID=' . $m[3];
		}
		if (preg_match('/mqtt[\/\\\\]publish\.php\s+(\S+)\s+(\S+)\s+(\S+)/', $command, $m)) {
			return 'MQTT 消息发布：任务ID=' . $m[1] . '，企业ID=' . $m[2] . '，接收人ID=' . $m[3];
		}
		if (stripos($command, '/var/spool/cron/root') !== false && stripos($command, 'cp ') !== false) {
			return '同步 Crontab 系统生成的任务清单到 root 定时任务';
		}
		return '执行定时命令：' . $command;
	}

	/********** 平台端所有接口 **********/
	//定时任务消息列表
	public function actMessagelist()
    {
		$res = $this->getdata();
		$this->timingtaskinfo->createtaskmessage();
		$where = [];
		$where[] = "isdel = '0'";
		$typesWhere = $this->typesFilter($res);
		if($typesWhere !== ''){
			$where[] = $typesWhere;
		}
		$messagelist = $this->timingtaskinfo->gettablelist('taskmessage', $where);
		$messagelist = jdy2_scope_filter_platform($messagelist); // jdy2-audit: XL platform list scope
		$this->emitPagedList($messagelist, is_array($res) ? $res : []);
	}
	
	//定时任务消息单条记录详情
	public function actMessagedetail()
    {
		$message = [];
		$res = $this->getdata();
		$where = [];
		$where[] = "isdel = '0'";
		$id = $this->intParam($res, 'id');
		if($id > 0){
			$where[] = "id = '" . $id . "'";
			$message = $this->timingtaskinfo->gettablebywhere('taskmessage', $where);
			$message = jdy2_scope_filter_platform_one($message); // jdy2-audit: XL platform detail scope
		}
		if (is_array($message) && !empty($message)) {
			$companyIds = array_values(array_filter(array_map('trim', explode(',', isset($message['sendcompanyids']) ? (string)$message['sendcompanyids'] : ''))));
			$message['selection_rule'] = [
				'scope' => isset($message['sendcompany']) ? (string)$message['sendcompany'] : '',
				'company_ids' => $companyIds,
				'role' => isset($message['sendman']) ? (string)$message['sendman'] : '',
			];
			$message['last_delivery'] = null;
			try {
				$message['last_delivery'] = crontab_delivery_last_batch(crontab_pdo(0), $this->ruleVersionIds($id));
			} catch (\Exception $e) {
			}
		}
		echo json_encode($message);
	}
	
	//添加定时任务消息
	public function actAddmessage()
    {
		$res = $this->getdata();
		$confirm = $this->confirmMechanismValue($res);
		if ($confirm === null) {
			$this->jsonFail('invalid_confirm_mechanism', ['allowed' => ['不要求确认', '要求确认已读']]);
			return;
		}
		$this->timingtaskinfo->createtaskmessage();
		$arr = [];
		$arr['title'] = isset($res['title']) ? $res['title'] : '';
		$arr['types'] = (!empty($res['types']) && ($res['types'] === 'push' || $res['types'] === 'auto')) ? $res['types'] : 'push';
		$arr['sendgrade'] = isset($res['level']) ? $res['level'] : '';
		$arr['autotypes'] = isset($res['autotypes']) ? $res['autotypes'] : '';
		$arr['triggercondition'] = isset($res['triggercondition'])
			? $res['triggercondition']
			: (isset($res['triggerCondition']) ? $res['triggerCondition'] : '');
		//发送企业
		$enterpriseScope = isset($res['enterpriseScope']) ? $res['enterpriseScope'] : '';
		$arr['sendcompany'] = $enterpriseScope;
		$sendcompanyids = [];
		$needCloud = ($enterpriseScope === 'all')
			|| ($enterpriseScope === 'specified' && !empty($res['enterpriseIds']));
		$auth = $this->authorization;
		if($enterpriseScope == 'all'){			//所有企业：与客户管理同一接口取全目录，取不全就不保存
			$customers = crontab_cloud_all_customer_ids($auth);
			if (!$customers['ok']) {
				$this->jsonFail('customer_list_incomplete', [
					'detail' => $customers['error'],
					'total' => $customers['total'],
					'fetched' => count($customers['ids']),
				], 502);
				return;
			}
			$sendcompanyids = $customers['ids'];
			$arr['sendcompanyids'] = implode(',', $sendcompanyids);
		}
		if($enterpriseScope == 'specified'){	//指定企业
			$sendcompanyids = explode(',', isset($res['enterpriseIds']) ? $res['enterpriseIds'] : '');
			$arr['sendcompanyids'] = isset($res['enterpriseIds']) ? $res['enterpriseIds'] : '';	
		}
		//发送人员：只保存选择规则（sendcompany / sendcompanyids / sendman）。
		//sendmanids 为最近一次实际成功投递的平台 user_id，由发送时按客户账号解析后回写。
		$arr['sendman'] = isset($res['receiveTargets']) ? $res['receiveTargets'] : '';
		foreach($sendcompanyids as $v){
			$v = trim((string)$v);
			if ($v !== '') {
				$this->persistCompanyCloudAuth($v, $auth);
			}
		}
		$arr['sendmanids'] = '';
		$arr['sendmanopenids'] = '';
		$arr['contenttype'] = isset($res['contentType']) ? $res['contentType'] : '';
		$arr['content'] = isset($res['content']) ? $res['content'] : '';
		$arr['image'] = isset($res['imageUr1']) ? $res['imageUr1'] : '';
		$arr['imageposition'] = isset($res['imagePosition']) ? $res['imagePosition'] : '';
		$arr['`repeat`'] = isset($res['repeatCycle']) ? $res['repeatCycle'] : '';
		$arr['repeatend'] = isset($res['repeatend']) ? $res['repeatend'] : '';
		$arr['`confirm`'] = $confirm;
		$arr['status'] = '停用';
		$arr['sendstyle'] = $this->pushMethodsValue($res);
		$arr['sendurl'] = isset($res['clickAetionWrl']) ? $res['clickAetionWrl'] : '';
		$arr['sendtime'] = date('Y-m-d H:i:s');
		$arr['sendmonth'] = isset($res['sendmonth']) ? $res['sendmonth'] : '';
		$arr['sendday'] = isset($res['sendday']) ? $res['sendday'] : '';
		$arr['sendhour'] = isset($res['sendhour']) ? $res['sendhour'] : '';
		$arr['sendminute'] = isset($res['sendminute']) ? $res['sendminute'] : '';
		$arr['sendweek'] = $this->requestWeek($res);
		$ok = $this->timingtaskinfo->addtable('taskmessage', $arr);
		$this->timingtaskinfo->addoperaterecord('addtaskmessage', null, $res, $ok, $this->admin_id, $this->admin_account);
		if ($this->isOk($ok)) {
			$this->jsonOk();
		} else {
			$this->jsonFail('add_failed');
		}
	}
	
	//删除定时任务消息
	public function actDelmessage()
    {
		$res = $this->getdata();
		$id = $this->intParam($res, 'id');
		if ($id <= 0) {
			$this->jsonFail('invalid_id');
			return;
		}
		$ok = $this->timingtaskinfo->deltable('taskmessage', ["id = '" . $id . "'"]);
		$this->timingtaskinfo->addoperaterecord('deltaskmessage', null, $res, $ok, $this->admin_id, $this->admin_account);		
		if ($this->isOk($ok)) {
			$this->disableTimingTasksAndRefreshCron($id, null);
			$this->jsonOk();
		} else {
			$this->jsonFail('delete_failed');
		}
	}
	
	
	//定时任务发送消息记录列表（此表数据由定时任务管理器触发生成新数据）
	public function actMessagesendrecordlist()
    {
		$res = $this->getdata();
		$where = [];
		$where[] = "isdel = '0'";
		if(isset($res['adminid']) && is_numeric($res['adminid'])) $where[] = "adminid = '" . $res['adminid'] . "'";	//指定admin_id
		else $where[] = "adminid = '" . $this->admin_id . "'";														//没指定admin_id时用登录用户admin_id
		if(isset($res['used']) && is_numeric($res['used'])) $where[] = "used = '" . $res['used'] . "'";
		if(isset($res['confirmend']) && is_numeric($res['confirmend'])) $where[] = "confirmend = '" . $res['confirmend'] . "'";
		$this->timingtaskinfo->createtaskmessagesendrecord();
		$messagesendrecordlist = $this->timingtaskinfo->gettablelist('taskmessagesendrecord', $where);
		$list = [];
		foreach($messagesendrecordlist as $v){
			$taskmessage = $this->timingtaskinfo->gettablebywhere('taskmessage', ["id = '" . $v['taskmessage_id'] . "'"]);
			foreach($taskmessage as $kk => $vv){
				$v[$kk] = $vv;
			}
			$list[] = $v;
		}
		$this->emitPagedList($list, is_array($res) ? $res : []);
	}
	
	//按定时任务ID查看投递明细：逐人快照（企业、姓名、角色、渠道、结果）+ 站内信已读状态 + 统计
	public function actMessagesendrecorddetail()
    {
		$res = $this->getdata();
		$id = $this->intParam($res, 'id');
		if ($id <= 0) {
			$this->jsonFail('invalid_id');
			return;
		}
		try {
			$detail = crontab_delivery_detail(crontab_pdo(0), $this->ruleVersionIds($id));
		} catch (\Exception $e) {
			$this->jsonFail('pdo_exception', ['detail' => $e->getMessage()], 500);
			return;
		}
		$task = $this->timingtaskinfo->gettablebywhere('taskmessage', ["id = '" . $id . "'"]);
		$batchId = isset($res['batch_id']) ? trim((string)$res['batch_id']) : '';
		if ($batchId !== '') {
			$filtered = crontab_delivery_filter_batch($detail['items'], $batchId);
			$detail = ['items' => $filtered, 'summary' => crontab_delivery_summary($filtered)];
		}
		$groupByUser = isset($res['group']) && $res['group'] === 'user';
		$items = $groupByUser ? crontab_delivery_group_by_user($detail['items']) : $detail['items'];
		$total = count($items);
		$page = (isset($res['page']) && is_numeric($res['page'])) ? max(1, intval($res['page'])) : 1;
		$pageSize = (isset($res['page_size']) && is_numeric($res['page_size'])) ? intval($res['page_size']) : 0;
		if ($pageSize <= 0) {
			$pageSize = max($total, 1);
			$page = 1;
		} elseif ($pageSize > 100) {
			$pageSize = 100;
		}
		$this->jsonOut([
			'list' => array_slice($items, ($page - 1) * $pageSize, $pageSize),
			'total' => $total,
			'page' => $page,
			'page_size' => $pageSize,
			'group' => $groupByUser ? 'user' : 'row',
			'batch_id' => $batchId !== '' ? $batchId : null,
			'summary' => $detail['summary'],
			'task' => (is_array($task) && !empty($task)) ? $task : null,
		]);
	}

	//按任务（含自动消息规则）ID 查看发送批次：可读发送时间、触发方式、目标企业、成功失败与已读统计
	public function actMessagedeliverybatches()
	{
		$res = $this->getdata();
		$id = $this->intParam($res, 'id');
		if ($id <= 0) {
			$this->jsonFail('invalid_id');
			return;
		}
		try {
			$batches = crontab_delivery_batches(crontab_pdo(0), $this->ruleVersionIds($id));
		} catch (\Exception $e) {
			$this->jsonFail('pdo_exception', ['detail' => $e->getMessage()], 500);
			return;
		}
		$page = (isset($res['page']) && is_numeric($res['page'])) ? max(1, intval($res['page'])) : 1;
		$pageSize = (isset($res['page_size']) && is_numeric($res['page_size'])) ? intval($res['page_size']) : 10;
		if ($pageSize <= 0) {
			$pageSize = 10;
		} elseif ($pageSize > 100) {
			$pageSize = 100;
		}
		$task = $this->timingtaskinfo->gettablebywhere('taskmessage', ["id = '" . $id . "'"]);
		$taskBrief = null;
		if (is_array($task) && !empty($task)) {
			$taskBrief = [];
			foreach (['id', 'title', 'types', 'autotypes', 'status'] as $k) {
				$taskBrief[$k] = isset($task[$k]) ? $task[$k] : null;
			}
		}
		$this->jsonOut([
			'list' => array_slice($batches, ($page - 1) * $pageSize, $pageSize),
			'total' => count($batches),
			'page' => $page,
			'page_size' => $pageSize,
			'task' => $taskBrief,
		]);
	}
		
	
	//按定时任务ID查看变更记录列表
	public function actMessagechangerecordlist()
    {
		$res = $this->getdata();
		$this->timingtaskinfo->createtaskmessagechangerecord();
		$where = [];
		$where[] = "isdel = '0'";
		$orderby = '';
		$id = $this->intParam($res, 'id');
		if($id > 0){
			$ids = $this->ruleVersionIds($id);
			$where[] = "taskmessage_id IN ('" . implode("','", $ids) . "')";
			if (count($ids) > 1) {
				$orderby = 'timer DESC, recordid DESC';
			}
		}
		$messagelist = $this->timingtaskinfo->gettablelist('taskmessagechangerecord', $where, $orderby);
		$this->emitPagedList($messagelist, is_array($res) ? $res : []);
	}

	/**
	 * 自动消息规则每次保存都会新建任务、删除旧任务，ID 会变。
	 * 套餐到期 / 宽限等自动规则按 autotypes 归为同一条规则，返回它历次保存的全部任务 ID（含已删除），
	 * 用于配置记录、发送记录跨版本查询；其它任务只返回自身。
	 * @return int[]
	 */
	private function ruleVersionIds($id)
	{
		$id = intval($id);
		$task = $this->timingtaskinfo->gettablebywhere('taskmessage', ["id = '" . $id . "'"]);
		$autotypes = (is_array($task) && isset($task['autotypes'])) ? (string)$task['autotypes'] : '';
		$known = ['package_expiry', 'package_grace', 'enterprise_auth_result', 'package_activated'];
		if (!is_array($task) || !isset($task['types']) || $task['types'] !== 'auto' || !in_array($autotypes, $known, true)) {
			return [$id];
		}
		$ids = [$id];
		$rows = $this->timingtaskinfo->gettablelist('taskmessage', ["types = 'auto'", "autotypes = '" . $autotypes . "'"]);
		foreach ((array)$rows as $row) {
			$rid = (is_array($row) && isset($row['id'])) ? intval($row['id']) : 0;
			if ($rid > 0 && !in_array($rid, $ids, true)) {
				$ids[] = $rid;
			}
		}
		return $ids;
	}
	
	
	//添加定时任务变更记录
	public function actAddmessagechangerecord()
    {
		$res = $this->getdata();
		$id = $this->intParam($res, 'id');
		if ($id <= 0) {
			$this->jsonFail('invalid_id');
			return;
		}
		$arr = [];
		$arr['taskmessage_id'] = $id;
		$arr['admins'] = isset($res['admins']) ? $res['admins'] : '';
		$arr['adminid'] = isset($res['adminid']) ? $res['adminid'] : '';
		$arr['content'] = isset($res['content']) ? $res['content'] : '';
		$arr['status'] = isset($res['status']) ? $res['status'] : '';
		$arr['timer'] = date('Y-m-d H:i:s');
		$ok = $this->timingtaskinfo->addtable('taskmessagechangerecord', $arr);
		$this->timingtaskinfo->addoperaterecord('addtaskmessagechangerecord', null, $res, $ok, $this->admin_id, $this->admin_account);		
		$this->isOk($ok) ? $this->jsonOk() : $this->jsonFail('add_failed');
	}
	
	
	//更新用户查看/确认状态
	public function actUpdatemessagesendstatus()
    {
		$res = $this->getdata();
		$arr = [];
		if(isset($res['used']) && is_numeric($res['used']) && $res['used'] == '1'){
			$arr['used'] = '1';
			$arr['usedtime'] = date('Y-m-d H:i:s');
		}
		if(isset($res['confirmend']) && is_numeric($res['confirmend']) && $res['confirmend'] == '1'){
			$arr['confirmend'] = '1';
			$arr['confirmendtime'] = date('Y-m-d H:i:s');
		}
		$recordid = $this->intParam($res, 'recordid');
		if (empty($arr) || $recordid <= 0) {
			$this->jsonFail('invalid_params');
			return;
		}
		$ok = $this->timingtaskinfo->edittable('taskmessagesendrecord', $arr, ["recordid = '" . $recordid . "'", "adminid = '" . intval($this->admin_id) . "'"]); // jdy2-audit: R2-08 own platform record only
		$this->isOk($ok) ? $this->jsonOk() : $this->jsonFail('update_failed');
	}
	
	
	/**
	 * 当前到期日减去触发节点中的每个天数，各生成一条定时提醒。
	 * @return int|false 新建条数；任务 ID 无效时为 false
	 */
	private function rebuildPackageExpiryTasks(array $taskmessage, $status)
	{
		$taskId = isset($taskmessage['id']) ? intval($taskmessage['id']) : 0;
		if ($taskId <= 0) {
			return false;
		}
		if ($status !== '启用') {
			$this->timingtaskinfo->hardDeleteTable('timingtask', [
				"t_tasktype = 'package_expiry'",
				"t_taskid = '" . $taskId . "'",
			]);
			return 0;
		}
		$offsets = crontab_package_expiry_offsets(isset($taskmessage['triggercondition']) ? $taskmessage['triggercondition'] : '');
		if (empty($offsets)) {
			$this->timingtaskinfo->hardDeleteTable('timingtask', [
				"t_tasktype = 'package_expiry'",
				"t_taskid = '" . $taskId . "'",
			]);
			return 0;
		}
		$scope = isset($taskmessage['sendcompany']) ? (string)$taskmessage['sendcompany'] : '';
		$limitIds = array_values(array_filter(array_map('trim', explode(',', isset($taskmessage['sendcompanyids']) ? (string)$taskmessage['sendcompanyids'] : ''))));
		$useAll = ($scope === 'all' || $scope === '' || empty($limitIds));
		$customers = $this->getcompany($this->authorization);
		if (!is_array($customers) || count($customers) === 0) {
			return false;
		}
		$rebuildPdo = null;
		$rebuildLock = 'rebuild_pkg_expiry_' . $taskId;
		$rebuildLocked = false;
		try {
			$rebuildPdo = crontab_pdo(0);
			$rebuildLocked = crontab_named_lock($rebuildPdo, $rebuildLock, 30);
		} catch (\Exception $e) {
			$rebuildPdo = null;
		}
		try {
		$this->timingtaskinfo->hardDeleteTable('timingtask', [
			"t_tasktype = 'package_expiry'",
			"t_taskid = '" . $taskId . "'",
		]);
		$created = 0;
		$seen = [];
		$root = $this->crontabRoot();
		$serverIp = $this->timingtaskinfo->getDefaultServerIp();
		$title = isset($taskmessage['title']) && $taskmessage['title'] !== '' ? $taskmessage['title'] : '套餐到期提醒';
		foreach ((array)$customers as $customer) {
			if (!is_array($customer)) {
				continue;
			}
			$companyId = isset($customer['company_id']) ? trim((string)$customer['company_id']) : '';
			if ($companyId === '' || intval($companyId) <= 0) {
				continue;
			}
			if (!$useAll && !in_array($companyId, $limitIds, true)) {
				continue;
			}
			$expires = crontab_customer_expires_at($customer);
			if ($expires === '') {
				$detail = crontab_cloud_get_customer($companyId, $this->authorization);
				$expires = crontab_customer_expires_at($detail);
			}
			$base = $expires !== '' ? strtotime($expires) : false;
			if ($base === false) {
				continue;
			}
			$expiresDate = date('Y-m-d', $base);
			$this->persistCompanyCloudAuth($companyId, $this->authorization);
			foreach ($offsets as $days) {
				$stamp = strtotime($expiresDate . ' -' . $days . ' days 00:00:00');
				if ($stamp === false || $stamp < time() - 60) {
					continue;
				}
				$key = $companyId . '|' . date('Y-m-d H:i', $stamp);
				if (isset($seen[$key])) {
					continue;
				}
				$seen[$key] = true;
				$label = $title . ' ' . date('Y-m-d H:i:s', $stamp);
				$this->timingtaskinfo->addtable('timingtask', [
					't_adminid' => $this->admin_id,
					't_tasktype' => 'package_expiry',
					't_cid' => $companyId,
					't_title' => $label,
					't_serverip' => $serverIp,
					't_platformid' => '10',
					't_platform' => 'crontab',
					't_task' => $root . '/sendmessage.php',
					't_taskid' => $taskId,
					't_jobid' => 'package_expiry',
					't_tasktitle' => $label,
					't_type' => '定时',
					't_month' => date('m', $stamp),
					't_day' => date('d', $stamp),
					't_hour' => date('H', $stamp),
					't_minute' => date('i', $stamp),
					't_week' => '*',
					't_status' => '启用',
				]);
				$created++;
			}
		}
		return $created;
		} finally {
			if ($rebuildLocked && $rebuildPdo instanceof PDO) {
				crontab_named_unlock($rebuildPdo, $rebuildLock);
			}
		}
	}

	/**
	 * 到期日次日起，按套餐配置的宽限天数，以及宽限频率、固定提醒时间，各生成一条定时提醒。
	 * @return int|false
	 */
	private function rebuildPackageGraceTasks(array $taskmessage, $status)
	{
		$taskId = isset($taskmessage['id']) ? intval($taskmessage['id']) : 0;
		if ($taskId <= 0) {
			return false;
		}
		if ($status !== '启用') {
			$this->timingtaskinfo->hardDeleteTable('timingtask', [
				"t_tasktype = 'package_grace'",
				"t_taskid = '" . $taskId . "'",
			]);
			return 0;
		}
		$scope = isset($taskmessage['sendcompany']) ? (string)$taskmessage['sendcompany'] : '';
		$limitIds = array_values(array_filter(array_map('trim', explode(',', isset($taskmessage['sendcompanyids']) ? (string)$taskmessage['sendcompanyids'] : ''))));
		$useAll = ($scope === 'all' || $scope === '' || empty($limitIds));
		$hour = isset($taskmessage['sendhour']) ? trim((string)$taskmessage['sendhour']) : '9';
		$minute = isset($taskmessage['sendminute']) ? trim((string)$taskmessage['sendminute']) : '0';
		if ($hour === '' || $hour === '*' || !is_numeric($hour)) {
			$hour = '9';
		}
		if ($minute === '' || $minute === '*' || !is_numeric($minute)) {
			$minute = '0';
		}
		$hourN = max(0, min(23, intval($hour)));
		$minuteN = max(0, min(59, intval($minute)));
		$step = crontab_package_grace_step($taskmessage);
		$customers = $this->getcompany($this->authorization);
		if (!is_array($customers) || count($customers) === 0) {
			return false;
		}
		$planDays = [];
		$unknownPlan = false;
		foreach ((array)$customers as $customer) {
			if (!is_array($customer)) {
				continue;
			}
			$planId = crontab_customer_plan_id($customer);
			if ($planId <= 0 || isset($planDays[$planId])) {
				continue;
			}
			$days = crontab_cloud_plan_grace_days($planId, $this->authorization);
			if ($days < 0) {
				$unknownPlan = true;
				continue;
			}
			$planDays[$planId] = $days;
		}
		if ($unknownPlan && count($planDays) === 0) {
			return false;
		}
		$rebuildPdo = null;
		$rebuildLock = 'rebuild_pkg_grace_' . $taskId;
		$rebuildLocked = false;
		try {
			$rebuildPdo = crontab_pdo(0);
			$rebuildLocked = crontab_named_lock($rebuildPdo, $rebuildLock, 30);
		} catch (\Exception $e) {
			$rebuildPdo = null;
		}
		try {
		$this->timingtaskinfo->hardDeleteTable('timingtask', [
			"t_tasktype = 'package_grace'",
			"t_taskid = '" . $taskId . "'",
		]);
		$created = 0;
		$seen = [];
		$root = $this->crontabRoot();
		$serverIp = $this->timingtaskinfo->getDefaultServerIp();
		$title = isset($taskmessage['title']) && $taskmessage['title'] !== '' ? $taskmessage['title'] : '套餐宽限提醒';
		foreach ((array)$customers as $customer) {
			if (!is_array($customer)) {
				continue;
			}
			$companyId = isset($customer['company_id']) ? trim((string)$customer['company_id']) : '';
			if ($companyId === '' || intval($companyId) <= 0) {
				continue;
			}
			if (!$useAll && !in_array($companyId, $limitIds, true)) {
				continue;
			}
			$planId = crontab_customer_plan_id($customer);
			if ($planId <= 0 || crontab_customer_expires_at($customer) === '') {
				$detail = crontab_cloud_get_customer($companyId, $this->authorization);
				if (is_array($detail) && !empty($detail)) {
					if ($planId <= 0) {
						$planId = crontab_customer_plan_id($detail);
					}
					if (crontab_customer_expires_at($customer) === '') {
						$customer = array_merge($customer, $detail);
					}
				}
			}
			if ($planId <= 0 || !isset($planDays[$planId])) {
				if ($planId > 0 && !isset($planDays[$planId])) {
					$days = crontab_cloud_plan_grace_days($planId, $this->authorization);
					$planDays[$planId] = $days < 0 ? 0 : $days;
				}
			}
			$graceDays = isset($planDays[$planId]) ? intval($planDays[$planId]) : 0;
			if ($graceDays <= 0) {
				continue;
			}
			$expires = crontab_customer_expires_at($customer);
			$base = $expires !== '' ? strtotime($expires) : false;
			if ($base === false) {
				continue;
			}
			$expiresDate = date('Y-m-d', $base);
			$this->persistCompanyCloudAuth($companyId, $this->authorization);
			$indexes = ($step === 'last') ? [$graceDays - 1] : range(0, $graceDays - 1, intval($step) > 0 ? intval($step) : 1);
			$clock = sprintf('%02d:%02d:00', $hourN, $minuteN);
			foreach ($indexes as $offset) {
				$stamp = strtotime($expiresDate . ' +' . (intval($offset) + 1) . ' days ' . $clock);
				if ($stamp === false || $stamp < time() - 60) {
					continue;
				}
				$key = $companyId . '|' . date('Y-m-d H:i', $stamp);
				if (isset($seen[$key])) {
					continue;
				}
				$seen[$key] = true;
				$label = $title . ' ' . date('Y-m-d H:i:s', $stamp);
				$this->timingtaskinfo->addtable('timingtask', [
					't_adminid' => $this->admin_id,
					't_tasktype' => 'package_grace',
					't_cid' => $companyId,
					't_title' => $label,
					't_serverip' => $serverIp,
					't_platformid' => '10',
					't_platform' => 'crontab',
					't_task' => $root . '/sendmessage.php',
					't_taskid' => $taskId,
					't_jobid' => 'package_grace',
					't_tasktitle' => $label,
					't_type' => '定时',
					't_month' => date('m', $stamp),
					't_day' => date('d', $stamp),
					't_hour' => date('H', $stamp),
					't_minute' => date('i', $stamp),
					't_week' => '*',
					't_status' => '启用',
				]);
				$created++;
			}
		}
		return $created;
		} finally {
			if ($rebuildLocked && $rebuildPdo instanceof PDO) {
				crontab_named_unlock($rebuildPdo, $rebuildLock);
			}
		}
	}

	/** 按当前客户到期时间和套餐宽限天数，重建已启用的套餐到期、套餐宽限提醒。修改使用时间后调用。 */
	public function actRebuildpackageexpiry()
	{
		$this->timingtaskinfo->createtaskmessage();
		$list = $this->timingtaskinfo->gettablelist('taskmessage', [
			"isdel = '0'",
			"types = 'auto'",
			"(autotypes = 'package_expiry' OR autotypes = 'package_grace')",
			"status = '启用'",
		]);
		$jobs = 0;
		$tasks = 0;
		foreach ((array)$list as $task) {
			if (!is_array($task)) {
				continue;
			}
			$kind = isset($task['autotypes']) ? $task['autotypes'] : '';
			$created = ($kind === 'package_grace')
				? $this->rebuildPackageGraceTasks($task, '启用')
				: $this->rebuildPackageExpiryTasks($task, '启用');
			if ($created === false) {
				continue;
			}
			$jobs += $created;
			$tasks++;
		}
		$updatecrontabs = $this->updatecrontab();
		if ($updatecrontabs !== '1') {
			$this->jsonFail($updatecrontabs === 'serverip_empty' ? 'serverip_empty'
				: ($updatecrontabs === 'crontab_dir_error' ? 'crontab_dir_error' : 'crontab_update_failed'));
			return;
		}
		$this->jsonOk(['tasks' => $tasks, 'jobs' => $jobs]);
	}

	//更新定时任务启用/停用状态
	public function actUpdatestatus()
    {
		$res = $this->getdata();
		$id = $this->intParam($res, 'id');
		if ($id <= 0) {
			$this->jsonFail('invalid_id');
			return;
		}
		$status = (!empty($res['status']) && ($res['status'] === '启用' || $res['status'] === '停用')) ? $res['status'] : '停用';
		$arr = [];
		$arr['status'] = $status;
		$result = $this->timingtaskinfo->edittable('taskmessage', $arr, ["id = '" . $id . "'"]);
		$results = false;
		$updatecrontabs = '0';
		$needCron = true;
		$packageJobs = null;
		$disabledRules = [];
		$taskmessage = $this->timingtaskinfo->gettablebywhere('taskmessage', ["id = '" . $id . "'"]);
		if (empty($taskmessage) || !is_array($taskmessage)) {
			$this->jsonFail('not_found');
			return;
		}
		$types = isset($taskmessage['types']) ? $taskmessage['types'] : 'push';
		if($types == 'push'){	//推送消息
			$timingWhere = ["t_taskid = '" . $id . "'", "t_cid = '0'", "t_platform = 'crontab'"];
			$timingtask = $this->timingtaskinfo->gettablebywhere('timingtask', $timingWhere);
			$schedule = $this->timingScheduleFromMessage($taskmessage);
			if(!empty($timingtask)){			
				$arrs = $schedule;
				$arrs['t_status'] = $status;
				$results = $this->timingtaskinfo->edittable('timingtask', $arrs, $timingWhere);
			}else{
				$arrs = $schedule;
				$arrs['t_adminid'] = $this->admin_id;
				$arrs['t_tasktype'] = 'push';
				$arrs['t_cid'] = 0;
				$arrs['t_title'] = isset($taskmessage['title']) ? $taskmessage['title'] : '';
				$arrs['t_serverip'] = $this->timingtaskinfo->getDefaultServerIp();
				$arrs['t_platformid'] = '10';
				$arrs['t_platform'] = 'crontab';
				$root = $this->crontabRoot();
				$arrs['t_task'] = $root . '/sendmessage.php';
				$arrs['t_taskid'] = $id;
				$arrs['t_tasktitle'] = isset($taskmessage['title']) ? $taskmessage['title'] : '';
				$arrs['t_status'] = $status;
				$results = $this->timingtaskinfo->addtable('timingtask', $arrs);	
			}
		}
		if($types == 'auto'){	//自动消息（仅平台端）
			$autotypes = isset($taskmessage['autotypes']) ? $taskmessage['autotypes'] : '';
			if($autotypes == 'package_expiry'){	//套餐到期提醒：每个触发天数各生成一条
				$created = $this->rebuildPackageExpiryTasks($taskmessage, $status);
				$results = ($created !== false);
				$packageJobs = $created;
				if ($results && $status === '启用') {
					$disabledRules = $this->disableOtherPackageRules('package_expiry', $id);
				}
			} elseif($autotypes == 'package_grace'){	//套餐宽限提醒：按套餐宽限天数和频率生成
				$created = $this->rebuildPackageGraceTasks($taskmessage, $status);
				$results = ($created !== false);
				$packageJobs = $created;
				if ($results && $status === '启用') {
					$disabledRules = $this->disableOtherPackageRules('package_grace', $id);
				}
			} elseif (in_array($autotypes, ['enterprise_auth_result', 'package_activated'], true)) {
				$results = true;
				$needCron = false;
				$updatecrontabs = '1';
			} else {
				$results = false;
			}
		}
		$this->timingtaskinfo->addoperaterecord('updatestatus', null, $res, $results, $this->admin_id, $this->admin_account);
		if (!$this->isOk($result) || !$this->isOk($results)) {
			$this->jsonFail('update_failed');
			return;
		}
		if ($needCron) {
			$updatecrontabs = $this->updatecrontab();
			if ($updatecrontabs !== '1') {
				$this->jsonFail($updatecrontabs === 'serverip_empty' ? 'serverip_empty'
					: ($updatecrontabs === 'crontab_dir_error' ? 'crontab_dir_error' : 'crontab_update_failed'));
				return;
			}
		}
		$extra = ['status' => $status];
		if ($packageJobs !== null) {
			$extra['jobs'] = $packageJobs;
		}
		if (!empty($disabledRules)) {
			$extra['disabled_rules'] = $disabledRules;
		}
		$this->jsonOk($extra);
	}

	/**
	 * 套餐到期 / 宽限提醒同类只允许一条启用：启用当前规则后，停用同类其它已启用规则并删除它们的排期，避免同一企业每天收到两条。
	 * 调用方随后会重写 cron。
	 * @return int[] 被停用的规则 ID
	 */
	private function disableOtherPackageRules($autotypes, $keepId)
	{
		$others = $this->timingtaskinfo->gettablelist('taskmessage', [
			"isdel = '0'",
			"types = 'auto'",
			"autotypes = '" . $autotypes . "'",
			"status = '启用'",
			"id <> '" . intval($keepId) . "'",
		]);
		$disabled = [];
		foreach ((array)$others as $row) {
			$otherId = (is_array($row) && isset($row['id'])) ? intval($row['id']) : 0;
			if ($otherId <= 0) {
				continue;
			}
			$this->timingtaskinfo->edittable('taskmessage', ['status' => '停用'], ["id = '" . $otherId . "'"]);
			$this->timingtaskinfo->hardDeleteTable('timingtask', [
				"t_tasktype = '" . $autotypes . "'",
				"t_taskid = '" . $otherId . "'",
			]);
			$this->timingtaskinfo->addoperaterecord('updatestatus', null, [
				'id' => $otherId,
				'status' => '停用',
				'reason' => 'superseded_by_' . intval($keepId),
			], true, $this->admin_id, $this->admin_account);
			$disabled[] = $otherId;
		}
		return $disabled;
	}
	/********** 平台端所有接口 **********/
	
	
	/********** 企业端所有接口 **********/
	//定时任务消息列表
	public function actCompanymessagelist()
    {
		if(!$this->requireCompany()) return;
		$res = $this->getdata();
		$this->companyinfo->createtaskmessage();
		$where = [];
		$where[] = "isdel = '0'";
		$messagelist = $this->companyinfo->gettablelist('taskmessage', $where);
		$messagelist = jdy2_scope_filter_company($messagelist); // jdy2-audit: XL company list scope
		$this->emitPagedList($messagelist, is_array($res) ? $res : []);
	}
	
	//定时任务消息单条记录详情
	public function actCompanymessagedetail()
    {
		$message = [];
		if(!$this->requireCompany()) return;
		$res = $this->getdata();
		$where = [];
		$where[] = "isdel = '0'";
		$id = $this->intParam($res, 'id');
		if($id > 0){
			$where[] = "id = '" . $id . "'";
			$message = $this->companyinfo->gettablebywhere('taskmessage', $where);
			if (is_array($message) && !empty($message)) {
				$rules = crontab_filter_from_task($message);
				$message['filterRules'] = !empty($rules) ? $rules : ['conditions' => []];
			}
		}		
		echo json_encode($message);
	}
	
	//添加定时任务消息
	public function actAddcompanymessage()
    {
		if(!$this->requireCompany()) return;
		$res = $this->getdata();
		$confirm = $this->confirmMechanismValue($res);
		if ($confirm === null) {
			$this->jsonFail('invalid_confirm_mechanism', ['allowed' => ['不要求确认', '要求确认已读']]);
			return;
		}
		$this->companyinfo->createtaskmessage();
		$arr = [];
		$arr['title'] = isset($res['title']) ? $res['title'] : '';							//任务名称
		$arr['sendgrade'] = isset($res['level']) ? $res['level'] : '';						//级别
		$types = isset($res['types']) ? trim((string)$res['types']) : '';
		// 兼容中文类型名；未传时默认 auto（自定义时间，对齐平台端 push 定时配置）
		if ($types === '自定义时间提醒' || $types === '自定义时间') {
			$types = 'auto';
		} elseif ($types === '表单日期提醒') {
			$types = 'form';
		} elseif ($types === '新数据提交时提醒' || $types === '新数据提交') {
			$types = 'data';
		}
		if (!in_array($types, ['auto', 'form', 'data'], true)) {
			$types = 'auto';
		}
		$arr['types'] = $types;																//提醒类型(自定义时间提醒auto/表单日期提醒form/新数据提交时提醒data)
		$sendmantype = isset($res['sendmantype']) ? trim((string)$res['sendmantype']) : '';	//推送对象类型(企业全员all/组织organization/指定人员specifial/表单控件form)
		if (!in_array($sendmantype, ['all', 'organization', 'specifial', 'form'], true)) {
			$sendmantype = '';
		}
		// types=auto 允许 receiveTargets 含 form_designer（到点按筛选抽动态人）；仅当单独 sendmantype=form 且无筛选/动态字段时才拒绝
		if ($types === 'auto' && $sendmantype === 'form') {
			$rt = isset($res['receiveTargets']) ? (is_array($res['receiveTargets']) ? implode(',', $res['receiveTargets']) : (string)$res['receiveTargets']) : '';
			$hasDesigner = (strpos($rt, 'form_designer') !== false);
			$hasFilter = !empty($res['filterRules']) || !empty($res['filter_rules']);
			$hasKeys = !empty($res['formMemberFieldKeys']) || !empty($res['form_member_field_keys']);
			if (!$hasDesigner && !$hasFilter && !$hasKeys) {
				$this->jsonFail('invalid_params', [
					'hint' => 'types=auto（自定义时间提醒）单独 sendmantype=form 须同时配置 form_designer 或 filterRules',
				]);
				return;
			}
		}
		$arr['sendmantype'] = $sendmantype;
		$arr['sendman'] = isset($res['receiveTargets']) ? $res['receiveTargets'] : '';		//推送对象
		$deptid = isset($res['sendmandeptid']) ? $res['sendmandeptid'] : '';				//推送对象部门ID
		if (is_array($deptid)) {
			$deptid = $this->joinIds($deptid);
		} else {
			$deptid = $this->joinIds(explode(',', (string)$deptid));
		}
		$arr['sendmandeptid'] = $deptid;
		$sendmanids = '';																	//推送对象ID集合
		$sendmanopenids = '';																//推送对象OPENID集合
		if ($sendmantype === 'specifial') {
			$ids = isset($res['sendmanids']) ? $res['sendmanids'] : (isset($res['receiveIds']) ? $res['receiveIds'] : '');
			$sendmanids = $this->joinIds(crontab_parse_member_ids($ids));
			$oids = isset($res['sendmanopenids']) ? $res['sendmanopenids'] : '';
			$sendmanopenids = is_array($oids) ? $this->joinIds($oids) : $this->joinIds(explode(',', (string)$oids));
			if ($sendmanids === '') {
				$this->jsonFail('invalid_params');
				return;
			}
		} elseif ($sendmantype === 'organization') {
			if ($deptid === '') {
				$this->jsonFail('invalid_params');
				return;
			}
			$userlist = [];
			foreach (explode(',', $deptid) as $dept) {
				$dept = trim((string)$dept);
				if ($dept === '') {
					continue;
				}
				$part = $this->getorganizationmembers($dept, $this->authorization, $this->company_id);
				if (is_array($part)) {
					$userlist = array_merge($userlist, $part);
				}
			}
			list($sendmanids, $sendmanopenids) = $this->usersToRecipientIds($userlist);
		} elseif ($sendmantype === 'all') {
			if ($arr['sendman'] === '') {
				$arr['sendman'] = 'all_staff';
			}
			$userlist = $this->getmembers($this->company_id, $this->authorization);
			list($sendmanids, $sendmanopenids) = $this->usersToRecipientIds($userlist);
		} elseif ($sendmantype === 'form') {
			$fieldKeys = isset($res['formMemberFieldKeys']) ? $res['formMemberFieldKeys'] : (isset($res['form_member_field_keys']) ? $res['form_member_field_keys'] : '');
			if (is_array($fieldKeys)) {
				$fieldKeys = $this->joinIds($fieldKeys);
			} else {
				$fieldKeys = $this->joinIds(explode(',', (string)$fieldKeys));
			}
			if ($fieldKeys !== '') {
				$arr['sendman'] = $fieldKeys;
			}
			$ids = isset($res['sendmanids']) ? $res['sendmanids'] : (isset($res['receiveIds']) ? $res['receiveIds'] : '');
			$sendmanids = is_array($ids) ? $this->joinIds($ids) : $this->joinIds(explode(',', (string)$ids));
			$oids = isset($res['sendmanopenids']) ? $res['sendmanopenids'] : '';
			$sendmanopenids = is_array($oids) ? $this->joinIds($oids) : $this->joinIds(explode(',', (string)$oids));
		} else {
			$ids = [];
			$openids = [];
			$userlist = $this->getmembers($this->company_id, $this->authorization);
			foreach($userlist as $vv){
				if($arr['sendman'] == 'super_admin_and_admin'){
					if(isset($vv['permission_level']) && ($vv['permission_level'] == 'super_admin' || $vv['permission_level'] == 'admin')){
						$ids[] = $vv['user_id'];
						$openids[] = isset($vv['weixin_oa_openid']) ? $vv['weixin_oa_openid'] : '';
					}
				}
				if($arr['sendman'] == 'super_admin_only'){
					if(isset($vv['permission_level']) && $vv['permission_level'] == 'super_admin'){
						$ids[] = $vv['user_id'];
						$openids[] = isset($vv['weixin_oa_openid']) ? $vv['weixin_oa_openid'] : '';
					}
				}
				if($arr['sendman'] == 'all_staff'){
					$ids[] = isset($vv['user_id']) ? $vv['user_id'] : '';
					$openids[] = isset($vv['weixin_oa_openid']) ? $vv['weixin_oa_openid'] : '';
				}
			}
			$sendmanids = $this->joinIds($ids);
			$sendmanopenids = $this->joinIds($openids);
		}
		$arr['sendmanids'] = $sendmanids;
		$arr['sendmanopenids'] = $sendmanopenids;
		$arr['systemid'] = isset($res['systemid']) ? $res['systemid'] : (isset($res['systemId']) ? $res['systemId'] : (isset($res['system_id']) ? $res['system_id'] : ''));	//系统ID
		$arr['projectid'] = isset($res['projectid']) ? $res['projectid'] : (isset($res['projectId']) ? $res['projectId'] : (isset($res['project_id']) ? $res['project_id'] : ''));	//栏目ID
		$arr['contenttype'] = isset($res['contentType']) ? $res['contentType'] : '';			//消息内容类型
		$arr['content'] = isset($res['content']) ? $res['content'] : '';						//消息正文
		$arr['image'] = isset($res['imageUr1']) ? $res['imageUr1'] : '';						//图片
		$arr['imageposition'] = isset($res['imagePosition']) ? $res['imagePosition'] : '';		//图片位置
		$arr['`repeat`'] = isset($res['repeatCycle']) ? $res['repeatCycle'] : '';				//重复周期
		$arr['repeatend'] = isset($res['repeatend']) ? $res['repeatend'] : '';					//结束时间
		// 表单日期字段仅 types=form 使用；auto（自定义时间）对齐平台 push，按 send* 五段 cron
		if ($types === 'form') {
			$arr['datefield'] = isset($res['datefield']) ? $res['datefield'] : '';
			$arr['compare'] = isset($res['compare']) ? $res['compare'] : '';
			$arr['comparenum'] = isset($res['comparenum']) ? $res['comparenum'] : '';
			$arr['comparerate'] = isset($res['comparerate']) ? $res['comparerate'] : '';
			$conditiontype = isset($res['conditiontype']) ? trim((string)$res['conditiontype']) : '';
			if ($conditiontype === '满足条件的数据') {
				$conditiontype = 'condition';
			} elseif ($conditiontype === '任意数据') {
				$conditiontype = 'anyone';
			}
			$arr['conditiontype'] = $conditiontype;
			$condition = isset($res['condition']) ? $res['condition'] : (isset($res['filterRules']) ? $res['filterRules'] : '');
			if (is_array($condition)) {
				$encoded = json_encode($condition, JSON_UNESCAPED_UNICODE);
				$condition = ($encoded !== false) ? $encoded : '';
			}
			$arr['`condition`'] = $condition;
		} else {
			$arr['datefield'] = '';
			$arr['compare'] = '';
			$arr['comparenum'] = '';
			$arr['comparerate'] = '';
			$arr['conditiontype'] = '';
			$arr['`condition`'] = '';
		}
		$arr['`confirm`'] = $confirm;	//确认机制
		$arr['status'] = '停用';																//状态
		$arr['sendstyle'] = $this->pushMethodsValue($res);										//推送方式(站内信/微信)
		$arr['sendurl'] = isset($res['clickAetionWrl']) ? $res['clickAetionWrl'] : '';			//跳转链接
		$arr['sendtime'] = date('Y-m-d H:i:s');													//发送时间
		// types=auto：与平台端 push 相同，缺省补齐 cron 五段（分默认 0，其余 *）
		if ($types === 'auto') {
			$arr['sendmonth'] = (isset($res['sendmonth']) && $res['sendmonth'] !== '') ? $res['sendmonth'] : '*';
			$arr['sendday'] = (isset($res['sendday']) && $res['sendday'] !== '') ? $res['sendday'] : '*';
			$arr['sendhour'] = (isset($res['sendhour']) && $res['sendhour'] !== '') ? $res['sendhour'] : '*';
			$arr['sendminute'] = (isset($res['sendminute']) && $res['sendminute'] !== '') ? $res['sendminute'] : '0';
		} else {
			$arr['sendmonth'] = isset($res['sendmonth']) ? $res['sendmonth'] : '';
			$arr['sendday'] = isset($res['sendday']) ? $res['sendday'] : '';
			$arr['sendhour'] = isset($res['sendhour']) ? $res['sendhour'] : '';
			$arr['sendminute'] = isset($res['sendminute']) ? $res['sendminute'] : '';
		}
		$arr['sendweek'] = $this->requestWeek($res);
		$filterRules = isset($res['filterRules']) ? $res['filterRules'] : (isset($res['filter_rules']) ? $res['filter_rules'] : null);
		if ($filterRules !== null && $filterRules !== '') {
			if (is_array($filterRules)) {
				$decodedRules = $filterRules;
			} else {
				$decodedRules = crontab_filter_decode($filterRules);
			}
		} else {
			$decodedRules = [];
		}
		$fieldKeys = isset($res['formMemberFieldKeys']) ? $res['formMemberFieldKeys'] : (isset($res['form_member_field_keys']) ? $res['form_member_field_keys'] : null);
		if ($fieldKeys !== null && $fieldKeys !== '') {
			if (!isset($decodedRules['formMemberFieldKeys'])) {
				$decodedRules['formMemberFieldKeys'] = is_array($fieldKeys) ? $fieldKeys : array_values(array_filter(array_map('trim', explode(',', (string)$fieldKeys))));
			}
		}
		if (!empty($decodedRules)) {
			$encoded = json_encode($decodedRules, JSON_UNESCAPED_UNICODE);
			$arr['filter_rules'] = ($encoded !== false) ? $encoded : '';
			if (!empty($decodedRules['systemId']) && $arr['systemid'] === '') {
				$arr['systemid'] = $decodedRules['systemId'];
			}
			if (!empty($decodedRules['columnId']) && $arr['projectid'] === '') {
				$arr['projectid'] = $decodedRules['columnId'];
			}
		}
		$jdy2Billing = jdy2_billing_guard_new_task($this->company_id, $this->companyinfo, intval($this->admin_id)); // jdy2-billing: crontab_tasks
		if ($jdy2Billing !== null) {
			$this->jsonOut($jdy2Billing['body'], $jdy2Billing['status']);
			return;
		}
		$newId = $this->companyinfo->addtables('taskmessage', $arr);
		$this->companyinfo->addoperaterecord('addtaskmessage', null, $res, $newId, $this->admin_id, $this->admin_account);
		if (is_numeric($newId) && intval($newId) > 0) {
			$this->jsonOk(['id' => (string)intval($newId)]);
		} else {
			$this->jsonFail('add_failed');
		}
	}
	
	
	//添加数据工厂定时任务（写入平台库 timingtask，t_platform=cube）
	public function actAddfactorymessage()
    {
		if(!$this->requireCompany()) return;
		$res = $this->getdata();
		$title = isset($res['title']) ? trim((string)$res['title']) : '';
		$task = isset($res['task']) ? trim((string)$res['task']) : '';
		if ($task === '' && isset($res['api'])) {
			$task = trim((string)$res['api']);
		}
		$taskid = $this->intParam($res, 'taskid');
		if ($title === '' || $taskid <= 0 || !preg_match('#^https?://#i', $task)) {
			$this->jsonFail('invalid_params');
			return;
		}
		if (!jdy2_factory_url_ok($task)) { // jdy2-audit: Z-057 factory task input
			$this->jsonFail('task_url_not_allowed', ['detail' => '定时任务只能回调平台数据工厂的接口地址'], 400);
			return;
		}
		$status = (!empty($res['status']) && ($res['status'] === '启用' || $res['status'] === '停用')) ? $res['status'] : '停用';
		$type = (!empty($res['type']) && ($res['type'] === '周期' || $res['type'] === '定时')) ? $res['type'] : '定时';
		$tasktitle = isset($res['tasktitle']) ? trim((string)$res['tasktitle']) : '';
		if ($tasktitle === '') {
			$tasktitle = $title;
		}
		$arr = [];
		$arr['t_adminid'] = $this->admin_id;
		$arr['t_tasktype'] = 'factory';
		$arr['t_cid'] = $this->company_id;
		$arr['t_title'] = $title;
		$arr['t_serverip'] = $this->timingtaskinfo->getDefaultServerIp();
		$arr['t_platformid'] = '1';
		$arr['t_platform'] = 'cube';
		$arr['t_task'] = $task;
		$arr['t_taskid'] = $taskid;
		$arr['t_tasktitle'] = $tasktitle;
		$arr['t_type'] = $type;
		$arr['t_month'] = (isset($res['month']) && $res['month'] !== '') ? $res['month'] : '*';
		$arr['t_day'] = (isset($res['day']) && $res['day'] !== '') ? $res['day'] : '*';
		$arr['t_hour'] = (isset($res['hour']) && $res['hour'] !== '') ? $res['hour'] : '*';
		$arr['t_minute'] = (isset($res['minute']) && $res['minute'] !== '') ? $res['minute'] : '0';
		$arr['t_week'] = $this->requestWeek($res);
		$arr['t_status'] = $status;
		$this->timingtaskinfo->createtimingtask();
		$where = [
			"t_cid = '" . $this->company_id . "'",
			"t_taskid = '" . $taskid . "'",
			"t_platform = 'cube'",
		];
		$existing = $this->timingtaskinfo->gettablebywhere('timingtask', $where);
		if (!empty($existing)) {
			$ok = $this->timingtaskinfo->edittable('timingtask', $arr, $where);
		} else {
			$ok = $this->timingtaskinfo->addtimingtask($arr);
		}
		$this->timingtaskinfo->addoperaterecord('addfactorymessage', null, $res, $ok, $this->admin_id, $this->admin_account);
		if (!$this->isOk($ok)) {
			$this->jsonFail('add_failed');
			return;
		}
		$updatecrontabs = $this->updatecrontab();
		if ($updatecrontabs !== '1') {
			$this->jsonFail($updatecrontabs === 'serverip_empty' ? 'serverip_empty'
				: ($updatecrontabs === 'crontab_dir_error' ? 'crontab_dir_error' : 'crontab_update_failed'));
			return;
		}
		$row = $this->timingtaskinfo->gettablebywhere('timingtask', $where);
		$this->jsonOk([
			't_id' => isset($row['t_id']) ? $row['t_id'] : '',
			'status' => $status,
		]);
	}
	
	
	//删除定时任务消息
	public function actDelcompanymessage()
    {
		if(!$this->requireCompany()) return;
		$res = $this->getdata();
		$id = $this->intParam($res, 'id');
		if ($id <= 0) {
			$this->jsonFail('invalid_id');
			return;
		}
		$ok = $this->companyinfo->deltable('taskmessage', ["id = '" . $id . "'"]);
		$this->companyinfo->addoperaterecord('deltaskmessage', null, $res, $ok, $this->admin_id, $this->admin_account);	
		if ($this->isOk($ok)) {
			$this->disableTimingTasksAndRefreshCron($id, $this->company_id);
			$this->jsonOk();
		} else {
			$this->jsonFail('delete_failed');
		}
	}
	
	//定时任务发送消息记录列表（此表数据由定时任务管理器触发生成新数据）
	public function actCompanymessagesendrecordlist()
    {
		if(!$this->requireCompany()) return;
		$res = $this->getdata();
		$where = [];
		$where[] = "isdel = '0'";
		if(isset($res['adminid']) && is_numeric($res['adminid'])) $where[] = "adminid = '" . $res['adminid'] . "'";
		else $where[] = "adminid = '" . $this->admin_id . "'";
		if(isset($res['used']) && is_numeric($res['used'])) $where[] = "used = '" . $res['used'] . "'";
		if(isset($res['confirmend']) && is_numeric($res['confirmend'])) $where[] = "confirmend = '" . $res['confirmend'] . "'";
		$this->companyinfo->createtaskmessagesendrecord();
		$messagesendrecordlist = $this->companyinfo->gettablelist('taskmessagesendrecord', $where);
		$list = [];
		foreach($messagesendrecordlist as $v){
			$taskmessage = $this->companyinfo->gettablebywhere('taskmessage', ["id = '" . $v['taskmessage_id'] . "'"]);
			$taskmessage = jdy2_scope_filter_sendrecord_task($taskmessage); // jdy2-audit: XL send record task fields
			foreach($taskmessage as $kk => $vv){
				$v[$kk] = $vv;
			}
			$list[] = $v;
		}
		$this->emitPagedList($list, is_array($res) ? $res : []);
	}
	
	//按定时任务ID查看发送消息记录列表
	public function actCompanymessagesendrecorddetail()
    {
		if(!$this->requireCompany()) return;
		$res = $this->getdata();
		$where = [];
		$where[] = "isdel = '0'";
		$id = $this->intParam($res, 'id');
		if($id > 0){
			$where[] = "taskmessage_id = '" . $id . "'";
		}
		$messagesendrecordlist = $this->companyinfo->gettablelist('taskmessagesendrecord', $where);
		$list = [];
		foreach($messagesendrecordlist as $v){
			$taskmessage = $this->companyinfo->gettablebywhere('taskmessage', ["id = '" . intval($v['taskmessage_id']) . "'"]);
			foreach($taskmessage as $kk => $vv){
				$v[$kk] = $vv;
			}
			$list[] = $v;
		}
		$this->emitPagedList($list, is_array($res) ? $res : []);
	}
		
	
	//按定时任务ID查看变更记录列表
	public function actCompanymessagechangerecordlist()
    {
		if(!$this->requireCompany()) return;
		$res = $this->getdata();
		$this->companyinfo->createtaskmessagechangerecord();
		$where = [];
		$where[] = "isdel = '0'";
		$id = $this->intParam($res, 'id');
		if($id > 0){
			$where[] = "taskmessage_id = '" . $id . "'";
		}
		$messagelist = $this->companyinfo->gettablelist('taskmessagechangerecord', $where);
		$this->emitPagedList($messagelist, is_array($res) ? $res : []);
	}
	
	
	//添加定时任务变更记录
	public function actAddcompanymessagechangerecord()
    {
		if(!$this->requireCompany()) return;
		$res = $this->getdata();
		$id = $this->intParam($res, 'id');
		if ($id <= 0) {
			$this->jsonFail('invalid_id');
			return;
		}
		$arr = [];
		$arr['taskmessage_id'] = $id;
		$arr['admins'] = isset($res['admins']) ? $res['admins'] : '';
		$arr['adminid'] = isset($res['adminid']) ? $res['adminid'] : '';
		$arr['content'] = isset($res['content']) ? $res['content'] : '';
		$arr['status'] = isset($res['status']) ? $res['status'] : '';
		$arr['timer'] = date('Y-m-d H:i:s');
		$ok = $this->companyinfo->addtable('taskmessagechangerecord', $arr);
		$this->companyinfo->addoperaterecord('addtaskmessagechangerecord', null, $res, $ok, $this->admin_id, $this->admin_account);		
		$this->isOk($ok) ? $this->jsonOk() : $this->jsonFail('add_failed');
	}
	
	
	//更新用户查看/确认状态
	public function actUpdatecompanymessagesendstatus()
    {
		if(!$this->requireCompany()) return;
		$res = $this->getdata();
		$arr = [];
		if(isset($res['used']) && is_numeric($res['used']) && $res['used'] == '1'){
			$arr['used'] = '1';
			$arr['usedtime'] = date('Y-m-d H:i:s');
		}
		if(isset($res['confirmend']) && is_numeric($res['confirmend']) && $res['confirmend'] == '1'){
			$arr['confirmend'] = '1';
			$arr['confirmendtime'] = date('Y-m-d H:i:s');
		}
		$recordid = $this->intParam($res, 'recordid');
		if (empty($arr) || $recordid <= 0) {
			$this->jsonFail('invalid_params');
			return;
		}
		$ok = $this->companyinfo->edittable('taskmessagesendrecord', $arr, ["recordid = '" . $recordid . "'", "adminid = '" . intval($this->admin_id) . "'"]); // jdy2-audit: R2-08 own company record only
		$this->isOk($ok) ? $this->jsonOk() : $this->jsonFail('update_failed');
	}
	
	
	//更新定时任务启用/停用状态
	public function actUpdatecompanystatus()
    {
		if(!$this->requireCompany()) return;
		$res = $this->getdata();
		$id = $this->intParam($res, 'id');
		if ($id <= 0) {
			$this->jsonFail('invalid_id');
			return;
		}
		$status = (!empty($res['status']) && ($res['status'] === '启用' || $res['status'] === '停用')) ? $res['status'] : '停用';
		if ($status === '启用' && !$this->jdy2ModuleOpen($this->company_id, $id)) { // jdy2: module lock (enable)
			return;
		}
		$arr = [];
		$arr['status'] = $status;
		$result = $this->companyinfo->edittable('taskmessage', $arr, ["id = '" . $id . "'"]);
		$results = false;
		$taskmessage = $this->companyinfo->gettablebywhere('taskmessage', ["id = '" . $id . "'"]);
		$msgTypes = (is_array($taskmessage) && isset($taskmessage['types'])) ? $taskmessage['types'] : '';
		if ($msgTypes === 'form') {
			$this->timingtaskinfo->edittable('timingtask', ['t_status' => '停用'], [
				"t_cid = '" . $this->company_id . "'",
				"t_taskid = '" . $id . "'",
				"t_platform = 'crontab'",
				"(t_tasktype IS NULL OR t_tasktype = '' OR t_tasktype <> 'form')",
			]);
			$formWhere = [
				"t_cid = '" . $this->company_id . "'",
				"t_taskid = '" . $id . "'",
				"t_platform = 'crontab'",
				"t_tasktype = 'form'",
			];
			$existingForm = $this->timingtaskinfo->gettimingtasklist($formWhere);
			if (!empty($existingForm)) {
				$results = $this->timingtaskinfo->edittable('timingtask', ['t_status' => $status], $formWhere);
			} else {
				$results = true;
			}
		} elseif ($msgTypes === 'auto' || $msgTypes === '') {
			// 自定义时间提醒：对齐平台端 types=push —— 按 sendmonth/day/hour/minute/week 写 timingtask + .cron
			$this->timingtaskinfo->edittable('timingtask', ['t_status' => '停用'], [
				"t_cid = '" . $this->company_id . "'",
				"t_taskid = '" . $id . "'",
				"t_platform = 'crontab'",
				"t_tasktype = 'form'",
			]);
			$timingWhere = [
				"t_cid = '" . $this->company_id . "'",
				"t_taskid = '" . $id . "'",
				"t_platform = 'crontab'",
				"(t_tasktype IS NULL OR t_tasktype = '' OR t_tasktype = 'auto')",
			];
			$timingtask = $this->timingtaskinfo->gettablebywhere('timingtask', $timingWhere);
			$schedule = $this->timingScheduleFromMessage(is_array($taskmessage) ? $taskmessage : []);
			if (!empty($timingtask)) {
				$arrs = $schedule;
				$arrs['t_tasktype'] = 'auto';
				$arrs['t_status'] = $status;
				$results = $this->timingtaskinfo->edittable('timingtask', $arrs, $timingWhere);
			} else {
				$arrs = $schedule;
				$arrs['t_adminid'] = $this->admin_id;
				$arrs['t_tasktype'] = 'auto';
				$arrs['t_cid'] = $this->company_id;
				$arrs['t_title'] = isset($taskmessage['title']) ? $taskmessage['title'] : '';
				$arrs['t_serverip'] = $this->timingtaskinfo->getDefaultServerIp();
				$arrs['t_platformid'] = '10';
				$arrs['t_platform'] = 'crontab';
				$root = $this->crontabRoot();
				$arrs['t_task'] = $root . '/sendcompanymessage.php';
				$arrs['t_taskid'] = $id;
				$arrs['t_tasktitle'] = isset($taskmessage['title']) ? $taskmessage['title'] : '';
				$arrs['t_status'] = $status;
				$results = $this->timingtaskinfo->addtable('timingtask', $arrs);
			}
		} else {
			// types=data 等：仍按通用 cron 任务处理，但不与 form 作业混用同一行
			$this->timingtaskinfo->edittable('timingtask', ['t_status' => '停用'], [
				"t_cid = '" . $this->company_id . "'",
				"t_taskid = '" . $id . "'",
				"t_platform = 'crontab'",
				"t_tasktype = 'form'",
			]);
			$timingWhere = [
				"t_cid = '" . $this->company_id . "'",
				"t_taskid = '" . $id . "'",
				"t_platform = 'crontab'",
				"(t_tasktype IS NULL OR t_tasktype = '' OR t_tasktype = '" . addslashes($msgTypes) . "')",
			];
			$timingtask = $this->timingtaskinfo->gettablebywhere('timingtask', $timingWhere);
			$schedule = $this->timingScheduleFromMessage(is_array($taskmessage) ? $taskmessage : []);
			if (!empty($timingtask)) {
				$arrs = $schedule;
				$arrs['t_tasktype'] = $msgTypes;
				$arrs['t_status'] = $status;
				$results = $this->timingtaskinfo->edittable('timingtask', $arrs, $timingWhere);
			} else {
				$arrs = $schedule;
				$arrs['t_adminid'] = $this->admin_id;
				$arrs['t_tasktype'] = $msgTypes;
				$arrs['t_cid'] = $this->company_id;
				$arrs['t_title'] = isset($taskmessage['title']) ? $taskmessage['title'] : '';
				$arrs['t_serverip'] = $this->timingtaskinfo->getDefaultServerIp();
				$arrs['t_platformid'] = '10';
				$arrs['t_platform'] = 'crontab';
				$root = $this->crontabRoot();
				$arrs['t_task'] = $root . '/sendcompanymessage.php';
				$arrs['t_taskid'] = $id;
				$arrs['t_tasktitle'] = isset($taskmessage['title']) ? $taskmessage['title'] : '';
				$arrs['t_status'] = $status;
				$results = $this->timingtaskinfo->addtable('timingtask', $arrs);
			}
		}
		$this->companyinfo->addoperaterecord('updatestatus', null, $res, $results, $this->admin_id, $this->admin_account);
		if (!$this->isOk($result) || !$this->isOk($results)) {
			$this->jsonFail('update_failed');
			return;
		}
		$updatecrontabs = $this->updatecrontab();
		if ($updatecrontabs !== '1') {
			$this->jsonFail($updatecrontabs === 'serverip_empty' ? 'serverip_empty'
				: ($updatecrontabs === 'crontab_dir_error' ? 'crontab_dir_error' : 'crontab_update_failed'));
			return;
		}
		$this->jsonOk(['status' => $status]);
	}
	
	/**
	 * 接收字段编辑器拼接数据（魔方字段编码器回调）
	 * types=form 时按单据日期字段 + 提醒时机拆成 timingtask，到点执行 sendcompanymessage.php {cid} {taskid} {jobid}
	 */
	public function actAcceptfieldeditor()
	{
		if (!$this->requireCompany()) {
			return;
		}
		$res = $this->getdata();
		$id = $this->intParam($res, 'id');
		if ($id <= 0) {
			$id = $this->intParam($res, 'taskid');
		}
		if ($id <= 0) {
			$this->jsonFail('invalid_id');
			return;
		}
		$this->companyinfo->createtaskmessage();
		$taskmessage = $this->companyinfo->gettablebywhere('taskmessage', ["id = '" . $id . "'", "isdel = '0'"]);
		if (empty($taskmessage) || !is_array($taskmessage)) {
			$this->jsonFail('not_found');
			return;
		}
		$types = isset($taskmessage['types']) ? $taskmessage['types'] : '';
		if ($types !== 'form') {
			$this->jsonFail('invalid_params', ['hint' => '仅 types=form（表单日期提醒）走本接口拆分 timingtask']);
			return;
		}

		$records = [];
		if (isset($res['records']) && is_array($res['records'])) {
			$records = $res['records'];
		} elseif (isset($res['items']) && is_array($res['items'])) {
			$records = $res['items'];
		} else {
			$records[] = $res;
		}

		$this->companyinfo->createtaskmessagejob();
		$this->timingtaskinfo->createtimingtask();
		$created = 0;
		$skipped = 0;
		$jobs = [];
		$skipReasons = [];
		foreach ($records as $row) {
			if (!is_array($row)) {
				continue;
			}
			$item = $this->scheduleFormDateJob($taskmessage, $row, $res);
			if (isset($item['ok']) && $item['ok']) {
				$created++;
				$jobs[] = $item;
			} else {
				$skipped++;
				if (count($skipReasons) < 20) {
					$skipReasons[] = $item;
				}
			}
		}

		$this->companyinfo->addoperaterecord('acceptfieldeditor', null, $res, $created, $this->admin_id, $this->admin_account);
		$payload = [
			'created' => $created,
			'skipped' => $skipped,
			'jobs' => $jobs,
			'reasons' => $skipReasons,
		];
		if ($created > 0 || $skipped > 0) {
			$updatecrontabs = $this->updatecrontab();
			$payload['crontab'] = $updatecrontabs;
			if ($created > 0 && $updatecrontabs !== '1') {
				$this->jsonFail($updatecrontabs === 'serverip_empty' ? 'serverip_empty'
					: ($updatecrontabs === 'crontab_dir_error' ? 'crontab_dir_error' : 'crontab_update_failed'), [
					'created' => $created,
					'skipped' => $skipped,
					'hint' => '作业已写入 taskmessagejob，但重写 .cron 失败',
				]);
				return;
			}
		}
		$this->jsonOk($payload);
	}

	private function skipFormDateJob($taskId, $instanceid)
	{
		$taskId = intval($taskId);
		$instanceid = (string)$instanceid;
		if ($taskId <= 0 || $instanceid === '') {
			return;
		}
		$safe = addslashes($instanceid);
		$list = $this->companyinfo->gettablelist('taskmessagejob', [
			"taskmessage_id = '" . $taskId . "'",
			"(instanceid = '" . $safe . "' OR instanceid LIKE '" . $safe . "#%')",
		]);
		if (empty($list) || !is_array($list)) {
			return;
		}
		foreach ($list as $existing) {
			if (!isset($existing['job_id'])) {
				continue;
			}
			$jobId = intval($existing['job_id']);
			$this->companyinfo->edittable('taskmessagejob', ['status' => 'skip'], ["job_id = '" . $jobId . "'"]);
			$this->timingtaskinfo->hardDeleteTable('timingtask', [
				"t_cid = '" . $this->company_id . "'",
				"t_taskid = '" . $taskId . "'",
				"t_jobid = '" . $jobId . "'",
				"t_tasktype = 'form'",
			]);
		}
	}
	
	
	
	
	/**
	 * 将一条表单实例拆成 taskmessagejob + timingtask（到点 sendcompanymessage.php）
	 * @return array
	 */
	private function scheduleFormDateJob(array $taskmessage, array $row, array $req)
	{
		$taskId = isset($taskmessage['id']) ? intval($taskmessage['id']) : 0;
		$fields = $this->formRecordFields($row, $req);
		$conditiontype = isset($taskmessage['conditiontype']) ? $taskmessage['conditiontype'] : '';
		if (in_array($conditiontype, ['condition', '满足条件的数据'], true)) {
			$matched = $this->formConditionsMatched($taskmessage, $fields);
			if ($matched === false) {
				$instanceid = $this->formInstanceId($row, $req, '');
				$this->skipFormDateJob($taskId, $instanceid);
				return ['ok' => false, 'error' => 'condition_not_matched', 'instanceid' => $instanceid];
			}
		}

		$dateValue = $this->formDateValue($taskmessage, $row, $fields, $req);
		if ($dateValue === '') {
			$instanceid = $this->formInstanceId($row, $req, '');
			$this->skipFormDateJob($taskId, $instanceid);
			return [
				'ok' => false,
				'error' => 'date_empty',
				'instanceid' => $instanceid,
				'hint' => '请传 datevalue，或 fields 中包含任务 datefield；不写 job',
			];
		}
		$fireTimes = $this->formFireTimes($taskmessage, $dateValue);
		if (empty($fireTimes)) {
			$instanceid = $this->formInstanceId($row, $req, $dateValue);
			$this->skipFormDateJob($taskId, $instanceid);
			return [
				'ok' => false,
				'error' => 'fire_at_past',
				'datevalue' => $dateValue,
				'instanceid' => $instanceid,
				'hint' => '算出的发送时刻已过，不会写入 taskmessagejob',
			];
		}

		$content = '';
		if (isset($row['content']) && is_string($row['content']) && $row['content'] !== '') {
			$content = $row['content'];
		} elseif (isset($req['content']) && is_string($req['content'])) {
			$content = $req['content'];
		} elseif (isset($taskmessage['content'])) {
			$content = (string)$taskmessage['content'];
		}
		$sendmanids = $this->resolveFormRecipients($taskmessage, $row, $req, $fields);
		if ($sendmanids === '') {
			$instanceid = $this->formInstanceId($row, $req, $dateValue);
			$this->skipFormDateJob($taskId, $instanceid);
			return [
				'ok' => false,
				'error' => 'recipients_empty',
				'instanceid' => $instanceid,
				'hint' => 'sendmantype=all/organization/specifial/form 需能解析出接收人，或请求带 sendmanids',
			];
		}

		$instanceid = $this->formInstanceId($row, $req, $dateValue);
		// 先作废同实例旧作业（含上次重复拆出的 instanceid#n），再按本次 fireTimes 重建
		$this->skipFormDateJob($taskId, $instanceid);
		$createdJobs = [];
		foreach ($fireTimes as $idx => $fireAt) {
			$jobKey = $instanceid . ($idx > 0 ? ('#' . $idx) : '');
			$existing = $this->companyinfo->gettablebywhere('taskmessagejob', [
				"taskmessage_id = '" . $taskId . "'",
				"instanceid = '" . addslashes($jobKey) . "'",
			]);
			$job = [
				'taskmessage_id' => (string)$taskId,
				'instanceid' => $jobKey,
				'content' => $content,
				'sendmanids' => $sendmanids,
				'fire_at' => $fireAt,
				'status' => 'pending',
				'timer' => date('Y-m-d H:i:s'),
			];
			$jobId = 0;
			if (!empty($existing) && isset($existing['job_id'])) {
				$jobId = intval($existing['job_id']);
				$this->companyinfo->edittable('taskmessagejob', $job, ["job_id = '" . $jobId . "'"]);
				$this->timingtaskinfo->hardDeleteTable('timingtask', [
					"t_cid = '" . $this->company_id . "'",
					"t_taskid = '" . $taskId . "'",
					"t_jobid = '" . $jobId . "'",
					"t_tasktype = 'form'",
				]);
			} else {
				$jobId = intval($this->companyinfo->addtables('taskmessagejob', $job));
			}
			if ($jobId <= 0) {
				return ['ok' => false, 'error' => 'job_save_failed', 'instanceid' => $jobKey];
			}

			$ts = strtotime($fireAt);
			if ($ts === false) {
				continue;
			}
			$cronStatus = '停用';
			if ((isset($taskmessage['status']) && $taskmessage['status'] === '启用')
				|| (isset($req['status']) && ($req['status'] === '启用' || $req['status'] === true || $req['status'] === '1'))) {
				$cronStatus = '启用';
			}
			$title = isset($taskmessage['title']) ? $taskmessage['title'] : '';
			$arrs = [];
			$arrs['t_adminid'] = $this->admin_id;
			$arrs['t_tasktype'] = 'form';
			$arrs['t_cid'] = $this->company_id;
			$arrs['t_title'] = $this->clipText($title !== '' ? ($title . '#' . $jobId) : ('form#' . $jobId), 100);
			$arrs['t_serverip'] = $this->timingtaskinfo->getDefaultServerIp();
			$arrs['t_platformid'] = '10';
			$arrs['t_platform'] = 'crontab';
			$arrs['t_task'] = $this->crontabRoot() . '/sendcompanymessage.php';
			$arrs['t_taskid'] = (string)$taskId;
			$arrs['t_jobid'] = (string)$jobId;
			$arrs['t_tasktitle'] = $title;
			$arrs['t_type'] = '定时';
			$arrs['t_month'] = date('n', $ts);
			$arrs['t_day'] = date('j', $ts);
			$arrs['t_hour'] = date('G', $ts);
			$arrs['t_minute'] = date('i', $ts);
			$arrs['t_week'] = '*';
			$arrs['t_status'] = $cronStatus;
			$this->timingtaskinfo->addtimingtask($arrs);
			$createdJobs[] = [
				'job_id' => $jobId,
				'instanceid' => $jobKey,
				'fire_at' => $fireAt,
				'sendmanids' => $sendmanids,
				'status' => $cronStatus,
			];
		}
		if (empty($createdJobs)) {
			return ['ok' => false, 'error' => 'timingtask_failed', 'instanceid' => $instanceid];
		}
		return ['ok' => true, 'instanceid' => $instanceid, 'jobs' => $createdJobs];
	}

	private function formRecordFields(array $row, array $req)
	{
		foreach (['fields', 'record', 'data', 'values'] as $k) {
			$decoded = $this->asAssocArray(isset($row[$k]) ? $row[$k] : null);
			if (is_array($decoded) && $decoded !== []) {
				return $decoded;
			}
		}
		foreach (['fields', 'record', 'data', 'values'] as $k) {
			$decoded = $this->asAssocArray(isset($req[$k]) ? $req[$k] : null);
			if (is_array($decoded) && $decoded !== []) {
				return $decoded;
			}
		}
		return [];
	}

	private function asAssocArray($v)
	{
		if (is_array($v)) {
			return $v;
		}
		if (is_string($v) && $v !== '') {
			$decoded = json_decode($v, true);
			if (is_array($decoded)) {
				return $decoded;
			}
		}
		return null;
	}

	private function formInstanceId(array $row, array $req, $fallback)
	{
		foreach (['instanceid', 'instance_id', 'record_id', 'recordid', 'data_id', 'dataid'] as $k) {
			if (isset($row[$k]) && $row[$k] !== '' && $row[$k] !== null) {
				return (string)$row[$k];
			}
		}
		foreach (['instanceid', 'instance_id', 'record_id', 'recordid'] as $k) {
			if (isset($req[$k]) && $req[$k] !== '' && $req[$k] !== null) {
				return (string)$req[$k];
			}
		}
		return $fallback !== '' ? (string)$fallback : ('row-' . substr(md5(json_encode($row)), 0, 12));
	}

	private function formDateValue(array $taskmessage, array $row, array $fields, array $req = [])
	{
		foreach ([$row, $req] as $src) {
			foreach (['datevalue', 'datetime', 'sendtime', 'date'] as $k) {
				if (!isset($src[$k]) || $src[$k] === '' || $src[$k] === null) {
					continue;
				}
				$v = $src[$k];
				if (is_array($v)) {
					$v = $this->stringifyField($v);
				}
				$v = trim((string)$v);
				if ($v !== '') {
					return $v;
				}
			}
		}
		$datefield = isset($taskmessage['datefield']) ? trim((string)$taskmessage['datefield']) : '';
		if ($datefield !== '') {
			$v = $this->formFieldRaw($fields, $datefield);
			if ($v !== '') {
				return $v;
			}
		}
		return '';
	}

	/**
	 * 提醒时机：在日期字段之前/之后 N 分|时|天，或当前时刻。
	 * 只提醒一次 → 一个时间点；每天/每周直到 repeatend（最多 90 个点）。
	 * @return string[] Y-m-d H:i:s
	 */
	private function formFireTimes(array $taskmessage, $dateValue)
	{
		$base = strtotime((string)$dateValue);
		if ($base === false) {
			return [];
		}
		if (!preg_match('/\d{1,2}:\d{2}/', (string)$dateValue)) {
			$hour = (isset($taskmessage['sendhour']) && $taskmessage['sendhour'] !== '' && $taskmessage['sendhour'] !== '*')
				? intval($taskmessage['sendhour']) : 9;
			$minute = (isset($taskmessage['sendminute']) && $taskmessage['sendminute'] !== '' && $taskmessage['sendminute'] !== '*')
				? intval($taskmessage['sendminute']) : 0;
			if ($hour < 0 || $hour > 23) {
				$hour = 9;
			}
			if ($minute < 0 || $minute > 59) {
				$minute = 0;
			}
			$base = strtotime(date('Y-m-d', $base) . sprintf(' %02d:%02d:00', $hour, $minute));
			if ($base === false) {
				return [];
			}
		}
		$compare = strtolower(trim((string)(isset($taskmessage['compare']) ? $taskmessage['compare'] : '')));
		$num = isset($taskmessage['comparenum']) && is_numeric($taskmessage['comparenum']) ? intval($taskmessage['comparenum']) : 0;
		$rate = strtolower(trim((string)(isset($taskmessage['comparerate']) ? $taskmessage['comparerate'] : '')));
		$seconds = 0;
		if (in_array($rate, ['minute', 'min', '分钟'], true)) {
			$seconds = $num * 60;
		} elseif (in_array($rate, ['hour', '小时'], true)) {
			$seconds = $num * 3600;
		} elseif (in_array($rate, ['day', '天'], true)) {
			$seconds = $num * 86400;
		}
		if (in_array($compare, ['before', '之前'], true)) {
			$base -= $seconds;
		} elseif (in_array($compare, ['after', '之后'], true)) {
			$base += $seconds;
		}
		$now = time();
		$repeat = isset($taskmessage['repeat']) ? (string)$taskmessage['repeat'] : '';
		$once = ($repeat === '' || in_array($repeat, ['只提醒一次', '不重复', 'once', 'none'], true));
		$times = [];
		if ($once) {
			if ($base >= $now) {
				$times[] = date('Y-m-d H:i:s', $base);
			}
			return $times;
		}
		require_once dirname(__DIR__, 3) . '/configs/jdy2_repeat.php'; // jdy2-audit: form repeat cycle
		return jdy2_form_fire_times($base, $repeat, isset($taskmessage['repeatend']) ? $taskmessage['repeatend'] : '', $now);
		$end = $now + 90 * 86400;
		if (!empty($taskmessage['repeatend'])) {
			$endTs = strtotime((string)$taskmessage['repeatend']);
			if ($endTs !== false && $endTs < $end) {
				$end = $endTs;
			}
		}
		$step = 86400;
		if (in_array($repeat, ['每周', 'week', 'weekly'], true)) {
			$step = 7 * 86400;
		} elseif (is_numeric($repeat) && intval($repeat) > 0) {
			$step = intval($repeat) * 86400;
		}
		$t = $base;
		$guard = 0;
		while ($t <= $end && $guard < 90) {
			if ($t >= $now) {
				$times[] = date('Y-m-d H:i:s', $t);
			}
			$t += $step;
			$guard++;
		}
		return $times;
	}

	private function resolveFormRecipients(array $taskmessage, array $row, array $req, array $fields)
	{
		$sendmantype = isset($taskmessage['sendmantype']) ? $taskmessage['sendmantype'] : '';
		$ids = [];
		if ($sendmantype === 'all') {
			$userlist = $this->getmembers($this->company_id, $this->authorization);
			list($joined,) = $this->usersToRecipientIds($userlist);
			return $joined;
		}
		if ($sendmantype === 'organization' || (isset($taskmessage['sendmandeptid']) && $taskmessage['sendmandeptid'] !== '' && $sendmantype !== 'specifial')) {
			if ($sendmantype === 'organization' || $sendmantype === 'form') {
				$deptid = isset($taskmessage['sendmandeptid']) ? $taskmessage['sendmandeptid'] : '';
				$userlist = [];
				foreach (explode(',', (string)$deptid) as $dept) {
					$dept = trim((string)$dept);
					if ($dept === '') {
						continue;
					}
					$part = $this->getorganizationmembers($dept, $this->authorization, $this->company_id);
					if (is_array($part)) {
						$userlist = array_merge($userlist, $part);
					}
				}
				list($joined,) = $this->usersToRecipientIds($userlist);
				$ids = array_merge($ids, $this->splitIds($joined));
			}
		}
		if ($sendmantype === 'specifial' || $sendmantype === 'form' || $sendmantype === '') {
			$ids = array_merge($ids, $this->splitIds(isset($taskmessage['sendmanids']) ? $taskmessage['sendmanids'] : ''));
		}
		$formIds = $this->extractFormMemberIds($taskmessage, $row, $req, $fields);
		if ($sendmantype === 'form' || !empty($formIds)) {
			$ids = array_merge($ids, $formIds);
		}
		$ids = array_values(array_unique(array_filter($ids, function ($v) {
			return $v !== '';
		})));
		return implode(',', $ids);
	}

	private function extractFormMemberIds(array $taskmessage, array $row, array $req, array $fields)
	{
		$ids = [];
		foreach (['sendmanids', 'formMemberIds', 'form_member_ids', 'memberIds', 'member_ids'] as $k) {
			if (isset($row[$k])) {
				$ids = array_merge($ids, $this->idsFromMixed($row[$k]));
			} elseif (isset($req[$k])) {
				$ids = array_merge($ids, $this->idsFromMixed($req[$k]));
			}
		}
		$keys = isset($taskmessage['sendman']) ? $taskmessage['sendman'] : '';
		$ignoreKeys = ['all_staff', 'super_admin_and_admin', 'super_admin_only', 'specified_users', 'org_tree', 'form_designer', 'all', 'organization', 'specifial', 'form'];
		if ($keys !== '' && !in_array($keys, $ignoreKeys, true)) {
			foreach (explode(',', $keys) as $key) {
				$key = trim($key);
				if ($key === '' || in_array($key, $ignoreKeys, true)) {
					continue;
				}
				$ids = array_merge($ids, $this->idsFromMixed($this->formFieldRaw($fields, $key)));
			}
		}
		$ids = array_values(array_unique(array_filter($ids)));
		if (!empty($ids)) {
			return $ids;
		}
		$instanceid = $this->formInstanceId($row, $req, '');
		return $this->fetchCubeFormMemberIds($taskmessage, $instanceid, $fields);
	}

	/** 魔方表单实例成员（字段编码器未带齐 ID 时兜底） */
	private function fetchCubeFormMemberIds(array $taskmessage, $instanceid, array $fields)
	{
		if ($instanceid === '') {
			return [];
		}
		$cube = '';
		try {
			$cfg = \H2O::getAppConfigs();
			if (!empty($cfg['URL_CUBE'])) {
				$cube = rtrim((string)$cfg['URL_CUBE'], '/');
			}
		} catch (\Exception $e) {
			$cube = '';
		}
		if ($cube === '') {
			return [];
		}
		$url = $cube . '/api/v1/forms/records/' . rawurlencode((string)$instanceid);
		$info = $this->timingtaskinfo->curlget($url, $this->authorization, $this->company_id);
		if (!isset($info['code']) || $info['code'] != 1 || !is_array($info['data'])) {
			return [];
		}
		$data = $info['data'];
		if (isset($data['data']) && is_array($data['data'])) {
			$data = $data['data'];
		}
		$recordFields = [];
		if (isset($data['fields']) && is_array($data['fields'])) {
			$recordFields = $data['fields'];
		} elseif (isset($data['values']) && is_array($data['values'])) {
			$recordFields = $data['values'];
		} else {
			$recordFields = $data;
		}
		$merged = array_merge($fields, $recordFields);
		$ids = [];
		$keys = isset($taskmessage['sendman']) ? $taskmessage['sendman'] : '';
		$ignoreKeys = ['all_staff', 'super_admin_and_admin', 'super_admin_only', 'specified_users', 'org_tree', 'form_designer', 'all', 'organization', 'specifial', 'form'];
		foreach (explode(',', (string)$keys) as $key) {
			$key = trim($key);
			if ($key === '' || in_array($key, $ignoreKeys, true)) {
				continue;
			}
			$ids = array_merge($ids, $this->idsFromMixed($this->formFieldRaw($merged, $key)));
		}
		return array_values(array_unique(array_filter($ids)));
	}

	private function formConditionsMatched(array $taskmessage, array $fields)
	{
		$raw = isset($taskmessage['condition']) ? $taskmessage['condition'] : '';
		if ($raw === '' || $raw === null) {
			return true;
		}
		$decoded = is_array($raw) ? $raw : json_decode((string)$raw, true);
		if (!is_array($decoded)) {
			return true;
		}
		$conditions = [];
		if (isset($decoded['conditions']) && is_array($decoded['conditions'])) {
			$conditions = $decoded['conditions'];
		} elseif (isset($decoded[0]) && is_array($decoded[0])) {
			$conditions = $decoded;
		} else {
			return true;
		}
		if (empty($conditions)) {
			return true;
		}
		if (empty($fields)) {
			return true;
		}
		foreach ($conditions as $cond) {
			if (!is_array($cond)) {
				continue;
			}
			if (!$this->matchFormCondition($cond, $fields)) {
				return false;
			}
		}
		return true;
	}

	private function matchFormCondition(array $cond, array $fields)
	{
		$key = '';
		foreach (['fieldKey', 'field_key', 'fieldCode', 'field'] as $k) {
			if (isset($cond[$k]) && $cond[$k] !== '') {
				$key = (string)$cond[$k];
				break;
			}
		}
		$actual = $this->formFieldRaw($fields, $key);
		$op = strtolower(trim((string)(isset($cond['operator']) ? $cond['operator'] : 'eq')));
		if ($op === '等于任意' || $op === 'eq_any') {
			$op = 'eq_any';
		} elseif ($op === '等于') {
			$op = 'eq';
		}
		$value = isset($cond['value']) ? $cond['value'] : '';
		$valueEnd = isset($cond['valueEnd']) ? $cond['valueEnd'] : (isset($cond['value_end']) ? $cond['value_end'] : '');
		$memberIds = isset($cond['memberIds']) ? $this->idsFromMixed($cond['memberIds']) : [];
		$departmentIds = isset($cond['departmentIds']) ? $this->idsFromMixed($cond['departmentIds']) : [];

		if ($op === 'empty') {
			return $actual === '';
		}
		if ($op === 'not_empty') {
			return $actual !== '';
		}
		if (in_array($op, ['eq', 'ne', 'contains', 'not_contains', 'gt', 'gte', 'lt', 'lte'], true)
			&& (string)$value === '' && empty($memberIds) && empty($departmentIds)) {
			return true;
		}
		if ($op === 'between' && ((string)$value === '' || (string)$valueEnd === '')) {
			return true;
		}
		$actualIds = $this->idsFromMixed($actual);
		if ($op === 'eq_any' || ($op === 'eq' && (!empty($memberIds) || !empty($departmentIds)))) {
			$need = array_merge($memberIds, $departmentIds, $this->idsFromMixed($value));
			if (empty($need)) {
				return true;
			}
			foreach ($need as $n) {
				if (in_array((string)$n, $actualIds, true) || $this->formContains($actual, $n)) {
					return true;
				}
			}
			return false;
		}
		if ($op === 'eq') {
			return (string)$actual === (string)$value;
		}
		if ($op === 'ne') {
			return (string)$actual !== (string)$value;
		}
		if ($op === 'contains') {
			return $this->formContains($actual, $value);
		}
		if ($op === 'not_contains') {
			return !$this->formContains($actual, $value);
		}
		$aNum = is_numeric($actual) ? (float)$actual : strtotime($actual);
		$vNum = is_numeric($value) ? (float)$value : strtotime((string)$value);
		if ($aNum === false || $vNum === false) {
			return false;
		}
		if ($op === 'gt') {
			return $aNum > $vNum;
		}
		if ($op === 'gte') {
			return $aNum >= $vNum;
		}
		if ($op === 'lt') {
			return $aNum < $vNum;
		}
		if ($op === 'lte') {
			return $aNum <= $vNum;
		}
		if ($op === 'between') {
			$endNum = is_numeric($valueEnd) ? (float)$valueEnd : strtotime((string)$valueEnd);
			if ($endNum === false) {
				return false;
			}
			return $aNum >= $vNum && $aNum <= $endNum;
		}
		return true;
	}

	private function formFieldRaw(array $fields, $key)
	{
		$key = (string)$key;
		if ($key === '') {
			return '';
		}
		if (array_key_exists($key, $fields)) {
			return $this->stringifyField($fields[$key]);
		}
		foreach ($fields as $k => $v) {
			if ((string)$k === $key) {
				return $this->stringifyField($v);
			}
			if (is_array($v) && isset($v['key']) && (string)$v['key'] === $key) {
				return $this->stringifyField(isset($v['value']) ? $v['value'] : $v);
			}
			if (is_array($v) && isset($v['fieldKey']) && (string)$v['fieldKey'] === $key) {
				return $this->stringifyField(isset($v['value']) ? $v['value'] : $v);
			}
			if (is_array($v) && isset($v['label']) && (string)$v['label'] === $key) {
				return $this->stringifyField(isset($v['value']) ? $v['value'] : $v);
			}
		}
		return '';
	}

	private function stringifyField($v)
	{
		if ($v === null) {
			return '';
		}
		if (is_bool($v)) {
			return $v ? '1' : '0';
		}
		if (is_scalar($v)) {
			return (string)$v;
		}
		if (is_array($v)) {
			if (array_key_exists('value', $v)) {
				return $this->stringifyField($v['value']);
			}
			if (isset($v['user_id']) || isset($v['id'])) {
				return isset($v['user_id']) ? (string)$v['user_id'] : (string)$v['id'];
			}
			$parts = [];
			foreach ($v as $item) {
				$s = $this->stringifyField($item);
				if ($s !== '') {
					$parts[] = $s;
				}
			}
			return implode(',', $parts);
		}
		return '';
	}

	private function idsFromMixed($v)
	{
		if ($v === null || $v === '') {
			return [];
		}
		if (is_array($v)) {
			$ids = [];
			foreach ($v as $item) {
				$ids = array_merge($ids, $this->idsFromMixed($item));
			}
			return $ids;
		}
		return $this->splitIds((string)$v);
	}

	private function splitIds($raw)
	{
		$list = [];
		foreach (explode(',', (string)$raw) as $id) {
			$id = trim((string)$id);
			if ($id !== '') {
				$list[] = $id;
			}
		}
		return $list;
	}

	private function formContains($haystack, $needle)
	{
		$haystack = (string)$haystack;
		$needle = (string)$needle;
		if ($needle === '') {
			return true;
		}
		if (function_exists('mb_strpos')) {
			return mb_strpos($haystack, $needle) !== false;
		}
		return strpos($haystack, $needle) !== false;
	}

	private function clipText($text, $max = 100)
	{
		$text = (string)$text;
		if (function_exists('mb_substr') && function_exists('mb_strlen')) {
			return mb_strlen($text) > $max ? mb_substr($text, 0, $max) : $text;
		}
		return strlen($text) > $max ? substr($text, 0, $max) : $text;
	}

	/********** 企业端所有接口 **********/
	
	private function inboxCollect($adminid, $cid)
	{
		$cid = intval($cid);
		$items = [];
		try {
			$pdo = crontab_pdo(0);
			$items = array_merge($items, crontab_inbox_fetch($pdo, $adminid, 0));
		} catch (\Exception $e) {
		}
		if ($cid > 0) {
			try {
				$pdo = crontab_pdo($cid);
				$items = array_merge($items, crontab_inbox_fetch($pdo, $adminid, $cid));
			} catch (\Exception $e) {
			}
		}
		usort($items, function ($a, $b) {
			return strcmp((string)$b['sendTime'], (string)$a['sendTime']);
		});
		$seen = [];
		$out = [];
		foreach ($items as $item) {
			$id = $item['id'];
			if (isset($seen[$id])) {
				continue;
			}
			$seen[$id] = true;
			$out[] = $item;
		}
		return crontab_inbox_for_company($out, $cid);
	}

	private function inboxIdsParam($res)
	{
		$ids = [];
		if (isset($res['ids'])) {
			$raw = $res['ids'];
		} elseif (isset($res['id'])) {
			$raw = $res['id'];
		} else {
			$raw = [];
		}
		if (!is_array($raw)) {
			$raw = explode(',', (string)$raw);
		}
		foreach ($raw as $id) {
			$id = trim((string)$id);
			if ($id !== '') {
				$ids[] = $id;
			}
		}
		return $ids;
	}

	private function inboxMark($ids, $confirm)
	{
		$adminid = (string)$this->admin_id;
		if ($adminid === '' || $adminid === '0') {
			$this->jsonFail('authorization_required', [], 401);
			return;
		}
		$grouped = [];
		foreach ($ids as $id) {
			$parsed = crontab_inbox_parse_id($id);
			if ($parsed === null) {
				continue;
			}
			$cid = $parsed['cid'];
			if ($cid === null) {
				$cid = intval($this->company_id) > 0 ? intval($this->company_id) : 0;
			}
			if (!isset($grouped[$cid])) {
				$grouped[$cid] = [];
			}
			$grouped[$cid][] = $parsed['recordid'];
		}
		$updated = 0;
		foreach ($grouped as $cid => $recordIds) {
			try {
				$pdo = crontab_pdo($cid);
				$updated += crontab_inbox_mark($pdo, $adminid, $recordIds, $confirm);
			} catch (\Exception $e) {
			}
		}
		$this->jsonOk(['updated' => $updated]);
	}

	/** 我的站内信列表（平台+当前企业合并） */
	public function actMymessagelist()
	{
		$res = $this->getdata();
		$adminid = (string)$this->admin_id;
		if ($adminid === '' || $adminid === '0') {
			$this->jsonFail('authorization_required', [], 401);
			return;
		}
		$cid = $this->intParam($res, 'cid', $this->company_id);
		$all = $this->inboxCollect($adminid, $cid);
		$badgeAll = crontab_inbox_badge($all);
		$filtered = crontab_inbox_filter($all, $res);
		$page = isset($res['page']) && is_numeric($res['page']) ? max(1, intval($res['page'])) : 1;
		$pageSize = isset($res['page_size']) && is_numeric($res['page_size']) ? intval($res['page_size']) : 10;
		if ($pageSize <= 0) {
			$pageSize = 10;
		}
		if ($pageSize > 100) {
			$pageSize = 100;
		}
		$total = count($filtered);
		$offset = ($page - 1) * $pageSize;
		$list = array_slice($filtered, $offset, $pageSize);
		$this->jsonOut([
			'list' => $list,
			'total' => $total,
			'page' => $page,
			'page_size' => $pageSize,
			'badge' => $badgeAll,
		]);
	}

	public function actMymessagebadge()
	{
		$res = $this->getdata();
		$adminid = (string)$this->admin_id;
		if ($adminid === '' || $adminid === '0') {
			$this->jsonFail('authorization_required', [], 401);
			return;
		}
		$cid = $this->intParam($res, 'cid', $this->company_id);
		$all = $this->inboxCollect($adminid, $cid);
		$this->jsonOut(crontab_inbox_badge($all));
	}

	public function actMymessagemarkread()
	{
		$res = $this->getdata();
		$this->inboxMark($this->inboxIdsParam($res), false);
	}

	public function actMymessagemarkconfirm()
	{
		$res = $this->getdata();
		$this->inboxMark($this->inboxIdsParam($res), true);
	}

	/** 预计接收人预览（与到点发送同一套算法） */
	public function actRecipientpreview()
	{
		if (!$this->requireCompany()) {
			return;
		}
		$res = $this->getdata();
		$task = [];
		$id = $this->intParam($res, 'id');
		if ($id > 0) {
			$this->companyinfo->createtaskmessage();
			$row = $this->companyinfo->gettablebywhere('taskmessage', ["id = '" . $id . "'", "isdel = '0'"]);
			if (is_array($row) && !empty($row)) {
				$task = $row;
			}
		}
		if (isset($res['receive_scope']) && is_array($res['receive_scope'])) {
			$scope = $res['receive_scope'];
			if (!empty($scope['all_staff'])) {
				$res['sendmantype'] = 'all';
			} elseif (!empty($scope['org_tree'])) {
				$res['sendmantype'] = 'organization';
			} elseif (!empty($scope['specified_users'])) {
				$res['sendmantype'] = 'specifial';
			}
			if (!empty($scope['form_designer'])) {
				$res['receiveTargets'] = (isset($res['receiveTargets']) ? $res['receiveTargets'] . ',' : '') . 'form_designer';
			}
			if (isset($scope['recipient_member_ids'])) {
				$res['sendmanids'] = $scope['recipient_member_ids'];
			}
			if (isset($scope['recipient_department_ids'])) {
				$res['sendmandeptid'] = $scope['recipient_department_ids'];
			}
			if (isset($scope['form_member_field_keys'])) {
				$res['formMemberFieldKeys'] = $scope['form_member_field_keys'];
			}
		}
		if (isset($res['filter_rules']) && !isset($res['filterRules'])) {
			$res['filterRules'] = $res['filter_rules'];
		}
		$resolved = crontab_resolve_enterprise_recipients($this->company_id, $task, $this->authorization, $res);
		$limit = 60;
		if (isset($res['preview']) && is_array($res['preview']) && isset($res['preview']['sample_limit'])) {
			$limit = intval($res['preview']['sample_limit']);
		} elseif (isset($res['sample_limit'])) {
			$limit = intval($res['sample_limit']);
		}
		if ($limit <= 0) {
			$limit = 60;
		}
		if ($limit > 200) {
			$limit = 200;
		}
		$fixedSet = array_fill_keys($resolved['fixed_ids'], true);
		$items = [];
		foreach ($resolved['user_ids'] as $uid) {
			$source = 'fixed';
			if (isset($fixedSet[$uid]) && in_array($uid, $resolved['dynamic_ids'], true)) {
				$source = 'fixed';
			} elseif (!isset($fixedSet[$uid])) {
				$source = 'dynamic';
			} elseif (!empty($resolved['scope']['org_tree']) && empty($resolved['scope']['specified_users'])) {
				$source = 'org';
			}
			$items[] = [
				'id' => $uid,
				'name' => isset($resolved['name_map'][$uid]) ? $resolved['name_map'][$uid] : $uid,
				'source' => $source,
			];
			if (count($items) >= $limit) {
				break;
			}
		}
		$total = count($resolved['user_ids']);
		$this->jsonOut([
			'total_count' => $total,
			'sample_count' => count($items),
			'truncated' => count($items) < $total,
			'items' => $items,
			'scope_summary' => [
				'all_staff' => !empty($resolved['all_staff']),
				'org_expanded' => !empty($resolved['org_tree']),
			],
			'stats' => [
				'matched_instance_count' => $resolved['matched_instance_count'],
				'fixed_recipient_count' => count($resolved['fixed_ids']),
				'dynamic_recipient_count' => count($resolved['dynamic_ids']),
			],
			'note' => $resolved['note'] !== '' ? $resolved['note'] : '样本预览；发送时按实际单据确定',
			'preview_mode' => 'sample',
			'skip_send' => !empty($resolved['skip_send']),
		]);
	}

	private function isOk($v)
	{
		return $v === true || $v === 1 || $v === '1';
	}

	private function crontabRoot()
	{
		try {
			$cfg = \H2O::getAppConfigs();
			if (!empty($cfg['CRONTAB_ROOT'])) {
				return rtrim($cfg['CRONTAB_ROOT'], '/\\');
			}
		} catch (\Exception $e) {
		}
		return '/opt/jdy2/crontab';
	}
	
	/**
	 * 更新定时任务管理器（重写各服务器 .cron，非对外业务路由）
	 * @return string '1'|'0'
	 */
	/** 表单、系统或字段删除后停用关联的推送任务（jdy2-audit: XL disable form tasks；规则见 configs/jdy2_formtask.php） */
	public function actDisablecompanyformtasks()
	{
		require_once dirname(__DIR__, 3) . '/configs/jdy2_formtask.php';
		if (!jdy2_scope_is_service()) {
			$this->jsonFail('permission_denied', ['detail' => '该操作只给平台服务调用'], 403);
			return;
		}
		if (!$this->requireCompany()) return;
		$res = $this->getdata();
		try {
			$out = jdy2_formtask_disable(crontab_pdo($this->company_id), crontab_pdo(0), $this->company_id, is_array($res) ? $res : []);
		} catch (\Exception $e) {
			jdy2_guard_log('formtask_disable_failed', ['cid' => $this->company_id, 'error' => get_class($e)]);
			$this->jsonFail('disable_failed', [], 500);
			return;
		}
		if (empty($out['ok'])) {
			$this->jsonFail($out['error'], ['detail' => '要带 systemId，并且带 columnId 加 formDeleted 或 deletedFieldKeys，或者带 systemDeleted']);
			return;
		}
		if ($out['matched'] > 0) {
			$this->companyinfo->addoperaterecord('disableformtasks', null, $res, json_encode($out['task_ids']), $this->admin_id, $this->admin_account);
			$cron = $this->updatecrontab();
			if ($cron !== '1') {
				// 任务已停用、跑批行已删；cron 文件没刷新时下一轮执行也会因为任务停用而不发
				jdy2_guard_log('formtask_cron_refresh_failed', ['cid' => $this->company_id, 'result' => $cron]);
			}
		}
		$this->jsonOk(['disabled' => $out['disabled'], 'matched' => $out['matched']]);
	}

	public function updatecrontab()
	{
		return $this->timingtaskinfo->updateCrontabFiles();
	}
}