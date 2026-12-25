<?php
namespace app\unit\models;
use H2O\db\Command;

class Timingtask extends Command {

    public function __construct() {
        parent::__construct();
    }
	
	//按SQL获取
    public function gettablebysql($sql)
    {
        return $this->setSql($sql)->fetchAll();
    }
	
	public function createtablebysql($sql)
    {
        $this->setSql($sql)->execute();
    }

    public function gettablelist($table, $where = null, $orderby = '')
    {
        $result = [];
        if(is_array($where) && count($where) > 0){
            if($orderby != ''){
                $result = $this->setSql("select * from " . $table . " where " . implode(' and ', $where) . " order by " . $orderby)->fetchAll();
            }
            else{
                $result = $this->setSql("select * from " . $table . " where " . implode(' and ', $where))->fetchAll();
            }
        }
        else{
            if($orderby != ''){
                $result = $this->setSql("select * from " . $table . " order by " . $orderby)->fetchAll();
            }
            else{
                $result = $this->setSql("select * from " . $table)->fetchAll();
            }
        }
        return $result;
    }

    public function gettablepage($table, $where = null, $orderby = '', $pagesize = 10)
    {
        $result = [];
        if($orderby != ''){
            $orderby = ' order by ' . $orderby;
        }
        if(is_array($where) && count($where) > 0){
            $result = $this->setSql("select * from " . $table . " where " . implode(' and ', $where) . $orderby)->pageData($pagesize);
        }
        else{
            $result = $this->setSql("select * from " . $table . $orderby)->pageData($pagesize);
        }
        return $result;
    }
	
	public function gettablebywhere($table, $where, $orderby = '') {
        if($orderby != '') $orderby = ' order by ' . $orderby;
		$row = $this->setSql("select * from " . $table . " where " . implode(' and ', $where) . $orderby)->fetch();
		return is_array($row) ? $row : [];
    }
	
	public function truncatetable($table)
    {
        $sql = "truncate table " . $table;
        $this->setSql($sql)->execute();
    }
	
	public function addtable($table, $res)
    {
        return $this->insert($table, $res)->execute();
    }
	
	public function addtables($table, $res)
    {
        $this->insert($table, $res)->execute();
		return $this->lastInsertId();
    }
	
	public function edittable($table, $res, $where) {
        return $this->update($table, $res, implode(' and ', $where))->execute();
    }
	
	public function deltable($table, $where) {
		return $this->update($table, ['isdel' => '1'], implode(' and ', $where))->execute();
    }

	/** 物理删除（timingtask 等无 isdel 字段的表） */
	public function hardDeleteTable($table, $where) {
		if (!is_array($where) || count($where) === 0) {
			return false;
		}
		return $this->setSql('DELETE FROM `' . $table . '` WHERE ' . implode(' and ', $where))->execute();
	}
	
	//创建定时任务消息表
    public function createtaskmessage() {
        $sql = "CREATE TABLE IF NOT EXISTS taskmessage(
					  `id` int(11) NOT NULL AUTO_INCREMENT COMMENT '自增ID',
					  `title` varchar(255) DEFAULT NULL COMMENT '任务名称',
					  `types` varchar(100) DEFAULT 'push' COMMENT '消息类型(推送消息push/自动消息auto)',
					  `sendgrade` varchar(100) DEFAULT NULL COMMENT '级别',
					  `sendcompany` varchar(100) DEFAULT NULL COMMENT '推送企业',
					  `sendcompanyids` text DEFAULT NULL COMMENT '推送企业ID集合',
					  `sendman` varchar(100) DEFAULT NULL COMMENT '推送对象/接收对象',
					  `sendmanids` text DEFAULT NULL COMMENT '推送对象/接收对象ID集合',
					  `sendmanopenids` text DEFAULT NULL COMMENT '推送对象OPENID集合',
					  `contenttype` varchar(100) DEFAULT NULL COMMENT '消息内容类型',
					  `content` text DEFAULT NULL COMMENT '消息正文',
					  `image` text DEFAULT NULL COMMENT '上传图片',
					  `imageposition` varchar(100) DEFAULT NULL COMMENT '图片位置',
					  `repeat` varchar(100) DEFAULT NULL COMMENT '重复周期',
					  `repeatend` varchar(100) DEFAULT NULL COMMENT '结束时间',
					  `readend` varchar(100) DEFAULT '0' COMMENT '已读ID集合',
					  `confirm` varchar(100) DEFAULT NULL COMMENT '确认机制',
					  `confirmendids` varchar(100) DEFAULT '0' COMMENT '已确认ID集合',
					  `status` varchar(100) DEFAULT '停用' COMMENT '状态',
					  `autotypes` varchar(100) DEFAULT NULL COMMENT '自动消息项目(套餐到期提醒package_expiry/套餐宽限提醒package_grace/企业认证结果通知enterprise_auth_result/套餐开通续费成功通知package_activated)',
					  `triggercondition` varchar(255) DEFAULT NULL COMMENT '推送条件(types推送消息类型push)/触发条件(types自动消息类型auto)/触发节点(types自动消息类型auto)',
					  `sendstyle` varchar(100) DEFAULT NULL COMMENT '推送方式/推送渠道(站内信/微信)',
					  `sendurl` text DEFAULT NULL COMMENT '跳转链接',
					  `sendtime` varchar(100) DEFAULT NULL COMMENT '发送时间',
					  `sendmonth` varchar(100) DEFAULT NULL COMMENT '任务月份',
					  `sendday` varchar(100) DEFAULT NULL COMMENT '任务日期',
					  `sendhour` varchar(100) DEFAULT NULL COMMENT '任务小时',
					  `sendminute` varchar(100) DEFAULT NULL COMMENT '任务分钟',
					  `sendweek` varchar(100) DEFAULT '*' COMMENT '任务星期(0-7，0和7为周日)',
					  `isdel` varchar(100) DEFAULT '0' COMMENT '是否删除',
                      PRIMARY KEY (`id`),
					  KEY `types` (`types`)
					) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;";
        $this->setSql($sql)->execute();
		$this->ensuretaskmessagecolumns();
    }

	/** 已有平台 taskmessage 表补齐 sendweek */
	public function ensuretaskmessagecolumns()
	{
		$cols = $this->setSql('SHOW COLUMNS FROM taskmessage')->fetchAll();
		$names = [];
		$types = [];
		foreach ((array)$cols as $c) {
			if (isset($c['Field'])) {
				$names[] = $c['Field'];
				$types[$c['Field']] = isset($c['Type']) ? strtolower((string)$c['Type']) : '';
			}
		}
		if (!in_array('sendweek', $names, true)) {
			try {
				$this->setSql("ALTER TABLE taskmessage ADD COLUMN `sendweek` varchar(100) DEFAULT '*' COMMENT '任务星期(0-7，0和7为周日)' AFTER `sendminute`")->execute();
			} catch (\Exception $e) {
			}
		}
		// 全部企业的 ID 名单会超过 100 字符，varchar(100) 会被截断
		if (isset($types['sendcompanyids']) && strpos($types['sendcompanyids'], 'varchar') === 0) {
			try {
				$this->setSql("ALTER TABLE taskmessage MODIFY COLUMN `sendcompanyids` text DEFAULT NULL COMMENT '推送企业ID集合'")->execute();
			} catch (\Exception $e) {
			}
		}
	}
	
	
	//创建定时任务发送消息记录表
    public function createtaskmessagesendrecord() {
		require_once dirname(__DIR__, 3) . '/configs/jdy2_guard.php'; // jdy2-audit: Z-190 schema check throttle
		if (jdy2_schema_fresh_pdo($this->pdo, 'model_taskmessagesendrecord')) {
			return;
		}
        $sql = "CREATE TABLE IF NOT EXISTS taskmessagesendrecord(
					  `recordid` int(11) NOT NULL AUTO_INCREMENT COMMENT '自增ID',
					  `taskmessage_id` varchar(100) DEFAULT NULL COMMENT '任务ID',
					  `adminid` varchar(100) DEFAULT NULL COMMENT '推送人员ID',
					  `used` varchar(100) DEFAULT '0' COMMENT '是否已看',
					  `usedtime` datetime DEFAULT NULL COMMENT '已看日期',
					  `confirmend` varchar(100) DEFAULT '0' COMMENT '是否已确认',
					  `confirmendtime` datetime DEFAULT NULL COMMENT '已确认日期',
					  `timer` datetime DEFAULT NULL COMMENT '记录日期',
					  `isdel` varchar(100) DEFAULT '0' COMMENT '是否删除',
                      PRIMARY KEY (`recordid`),
                      KEY `taskmessage_id` (`taskmessage_id`),
                      KEY `adminid` (`adminid`),
                      KEY `timer` (`timer`)
					) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;";
        $this->setSql($sql)->execute();
    }
	
	//创建定时任务变更记录表
    public function createtaskmessagechangerecord() {
        $sql = "CREATE TABLE IF NOT EXISTS taskmessagechangerecord(
					  `recordid` int(11) NOT NULL AUTO_INCREMENT COMMENT '自增ID',
					  `taskmessage_id` varchar(100) DEFAULT NULL COMMENT '任务ID',
					  `admins` varchar(255) DEFAULT NULL COMMENT '操作人',
					  `adminid` varchar(100) DEFAULT NULL COMMENT '操作人ID',
					  `content` text DEFAULT NULL COMMENT '变更内容',
					  `timer` datetime DEFAULT NULL COMMENT '操作日期',
					  `status` varchar(100) DEFAULT '待生效' COMMENT '状态',
					  `isdel` varchar(100) DEFAULT '0' COMMENT '是否删除',
                      PRIMARY KEY (`recordid`),
                      KEY `taskmessage_id` (`taskmessage_id`),
                      KEY `adminid` (`adminid`),
                      KEY `timer` (`timer`)
					) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;";
        $this->setSql($sql)->execute();
    }
	
	
	//获取IP
	public function getip()
	{
		if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
			return $_SERVER['HTTP_X_FORWARDED_FOR'];
		}
		return isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '';
	}
	
	
	//operaterecord
    public function createoperaterecord($admin_id) {
        $sql = "CREATE TABLE IF NOT EXISTS crontaboperaterecord_" . $admin_id . "(
					  `o_id` int(11) NOT NULL AUTO_INCREMENT COMMENT '记录自增ID',
                      `admin_account` varchar(100) DEFAULT NULL COMMENT '管理员帐号',
                      `operate` text DEFAULT NULL COMMENT '操作',
                      `gettext` longtext DEFAULT NULL COMMENT 'GET数据',
                      `posttext` longtext DEFAULT NULL COMMENT 'POST数据',
					  `result` longtext DEFAULT NULL COMMENT '返回数据',
                      `ip` varchar(100) DEFAULT NULL COMMENT 'IP地址',
                      `timer` datetime DEFAULT NULL COMMENT '记录日期',
                      PRIMARY KEY (`o_id`),
                      KEY `timer` (`timer`)
					) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;";
        $this->setSql($sql)->execute();
    }
	
	//记录日志（API 可传入 admin_id / admin_account，无 Session 时记到 admin_id=0）
    public function addoperaterecord($operate, $gettext = '', $posttext = '', $result = '', $admin_id = '0', $admin_account = null)
	{
		if ($admin_id === null || $admin_id === '' || !is_numeric($admin_id)) {
			$admin_id = '0';
		}
		$this->createoperaterecord($admin_id);
        $res['admin_account'] = $admin_account;
        $res['operate'] = $operate;
        $res['gettext'] = ($gettext != '' && json_encode($gettext) != '') ? json_encode($gettext) : '';
        $res['posttext'] = ($posttext != '' && json_encode($posttext) != '') ? json_encode($posttext) : '';
		$res['result'] = ($result != '' && json_encode($result) != '') ? json_encode($result) : '';
        $res['ip'] = $this->getip();
        $res['timer'] = date('Y-m-d H:i:s');
        $result = $this->insert('crontaboperaterecord_' . $admin_id, $res)->execute();
        return $result;
    }
	
	public function createconfig()
    {
        $sql = "CREATE TABLE IF NOT EXISTS config(
					  `c_id` int(11) NOT NULL AUTO_INCREMENT COMMENT '配置表自增ID',
                      `c_cpulimit` int(11) DEFAULT NULL COMMENT '内存重启限度',
					  `c_memlimit` int(11) DEFAULT NULL COMMENT 'CPU重启限度',
					  `c_disklimit` int(11) DEFAULT NULL COMMENT '磁盘清理限度',
                      PRIMARY KEY (`c_id`)
					) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;";
        $this->setSql($sql)->execute();
    }
	
	public function getconfig()
	{
        $this->createconfig();
		return $this->setSql("select * from config where c_id='1'")->fetch();
	}
	
	public function editconfig($res)
	{
        $this->createconfig();
		return $this->update('config', $res, "c_id='1'")->execute();
	}
	
	//创建定时任务配置表
    public function createtaskconfig() {
        $sql = "CREATE TABLE IF NOT EXISTS taskconfig(
					  `t_id` int(11) NOT NULL AUTO_INCREMENT COMMENT '自增ID',
					  `type` varchar(100) DEFAULT NULL COMMENT '设置/周期',
					  `processdate` int(10) DEFAULT '0' COMMENT '清理进程时间',
					  `processkeywords` varchar(255) DEFAULT NULL COMMENT '登录清理进程关键词',                    
                      PRIMARY KEY (`t_id`),
					  KEY `type` (`type`)
					) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;";
        $this->setSql($sql)->execute();
    }

    public function gettaskconfig($type = 'SETS') {
        $this->createtaskconfig();
        return $this->setSql("select * from taskconfig where `type` = :type")->bindValues([':type' => $type])->fetch();
    }
	
	public function edittaskconfig($res, $type = 'SETS')
	{
		$this->createtaskconfig();
		return $this->update('taskconfig', $res, "`type` = '" . $type . "'")->execute();
	}
	
    public function createtimingtask() {
        $sql = "CREATE TABLE IF NOT EXISTS timingtask(
					  `t_id` int(11) NOT NULL AUTO_INCREMENT COMMENT '定时任务表自增ID',
					  `t_adminid` varchar(100) DEFAULT '0' COMMENT '发送人员ID',
					  `t_tasktype` varchar(100) DEFAULT NULL COMMENT '消息类型',
					  `t_cid` varchar(100) DEFAULT '0' COMMENT '所属企业(0表示平台端)',
					  `t_title` varchar(100) DEFAULT NULL COMMENT '任务名称',
					  `t_serverip` varchar(100) DEFAULT NULL COMMENT '所属服务器IP',
					  `t_platformid` varchar(100) DEFAULT NULL COMMENT '任务平台ID',
					  `t_platform` varchar(100) DEFAULT NULL COMMENT '任务平台',
					  `t_task` varchar(255) DEFAULT NULL COMMENT '程序任务',
					  `t_taskid` varchar(100) DEFAULT NULL COMMENT '程序任务ID',
					  `t_jobid` varchar(100) DEFAULT NULL COMMENT '表单日期提醒作业ID(taskmessagejob.job_id)',
					  `t_tasktitle` varchar(100) DEFAULT NULL COMMENT '程序任务名称',
					  `t_type` varchar(100) DEFAULT NULL COMMENT '任务类型(周期/定时)',
					  `t_month` varchar(100) DEFAULT NULL COMMENT '任务月份',
					  `t_day` varchar(100) DEFAULT NULL COMMENT '任务日期',
					  `t_week` varchar(100) DEFAULT '*' COMMENT '任务星期(0-7，0和7为周日)',
					  `t_hour` varchar(100) DEFAULT NULL COMMENT '任务小时',
					  `t_minute` varchar(100) DEFAULT NULL COMMENT '任务分钟',
					  `t_status` varchar(100) DEFAULT '停用' COMMENT '任务状态',
					  `t_order` int(10) DEFAULT '0' COMMENT '任务顺序',
                      PRIMARY KEY (`t_id`),
                      KEY `t_adminid` (`t_adminid`),
					  KEY `t_cid` (`t_cid`),
					  KEY `t_title` (`t_title`),
					  KEY `t_serverip` (`t_serverip`),
					  KEY `t_platformid` (`t_platformid`),
					  KEY `t_taskid` (`t_taskid`),
					  KEY `t_type` (`t_type`),
					  KEY `t_status` (`t_status`),
					  KEY `t_order` (`t_order`)
					) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;";
        $this->setSql($sql)->execute();
		$this->ensuretimingtaskcolumns();
    }

	/** 已有 timingtask 表补齐 t_adminid / t_week（CREATE TABLE IF NOT EXISTS 不会加列） */
	public function ensuretimingtaskcolumns()
	{
		$cols = $this->setSql('SHOW COLUMNS FROM timingtask')->fetchAll();
		$names = [];
		foreach ((array)$cols as $c) {
			if (isset($c['Field'])) {
				$names[] = $c['Field'];
			}
		}
		if (!in_array('t_adminid', $names, true)) {
			try {
				$this->setSql("ALTER TABLE timingtask ADD COLUMN `t_adminid` varchar(100) DEFAULT '0' COMMENT '发送人员ID' AFTER `t_id`")->execute();
			} catch (\Exception $e) {
			}
			try {
				$this->setSql('ALTER TABLE timingtask ADD KEY `t_adminid` (`t_adminid`)')->execute();
			} catch (\Exception $e) {
			}
		}
		if (!in_array('t_week', $names, true)) {
			try {
				$this->setSql("ALTER TABLE timingtask ADD COLUMN `t_week` varchar(100) DEFAULT '*' COMMENT '任务星期(0-7，0和7为周日)' AFTER `t_minute`")->execute();
			} catch (\Exception $e) {
			}
		}
		if (!in_array('t_jobid', $names, true)) {
			try {
				$this->setSql("ALTER TABLE timingtask ADD COLUMN `t_jobid` varchar(100) DEFAULT NULL COMMENT '表单日期提醒作业ID(taskmessagejob.job_id)' AFTER `t_taskid`")->execute();
			} catch (\Exception $e) {
			}
		}
	}

    public function addtimingtask($res) {
        $this->createtimingtask();
        return $this->insert('timingtask', $res)->execute();
    }

    public function edittimingtask($res, $where = []) {
        $this->createtimingtask();
        return $this->update('timingtask', $res, implode(' and ', $where))->execute();
    }

    public function gettimingtasklist($where = [], $orderby = 't_order asc') {
        $this->createtimingtask();		
		if (count($where) > 0) {
            if ($orderby != '')
                $result = $this->setSql("select * from timingtask where " . implode(' and ', $where) . " order by " . $orderby)->fetchAll();
            else
                $result = $this->setSql("select * from timingtask where " . implode(' and ', $where))->fetchAll();
        }
        else {
            if ($orderby != '')
                $result = $this->setSql("select * from timingtask order by " . $orderby)->fetchAll();
            else
                $result = $this->setSql("select * from timingtask")->fetchAll();
        }
        return $result;
    }
	
	public function gettimingtaskpage($where = [], $orderby = 't_order asc, t_status asc, t_title asc', $pagesize = 10) {
        $this->createtimingtask();
        if (count($where) > 0) {
            if ($orderby != '')
                $result = $this->setSql("select * from timingtask where " . implode(' and ', $where) . " order by " . $orderby)->pageData($pagesize);
            else
                $result = $this->setSql("select * from timingtask where " . implode(' and ', $where))->pageData($pagesize);
        }
        else {
            if ($orderby != '')
                $result = $this->setSql("select * from timingtask order by " . $orderby)->pageData($pagesize);
            else
                $result = $this->setSql("select * from timingtask")->pageData($pagesize);
        }

        return $result;
    }

    public function gettimingtaskbyid($t_id) {
        $this->createtimingtask();
        return $this->setSql("select * from timingtask where t_id = :t_id")->bindValues([':t_id' => $t_id])->fetch();
    }

    public function deltimingtask($t_id) {
        $this->createtimingtask();
        return $this->setSql("delete from timingtask where t_id=" . $t_id)->execute();
    }
	
	//服务器IP
	public function createserverip() {
        $sql = "CREATE TABLE IF NOT EXISTS serverip(
					  `s_id` int(11) NOT NULL AUTO_INCREMENT COMMENT '服务器IP表自增ID',
					  `s_title` varchar(100) DEFAULT NULL COMMENT '服务器IP',
					  `s_php` varchar(255) DEFAULT NULL COMMENT '调用PHP命令地址',
					  `s_supplier` varchar(100) DEFAULT NULL COMMENT '所属供应商(阿里云/腾讯云)',
                      PRIMARY KEY (`s_id`),
                      KEY `s_title` (`s_title`),
                      KEY `s_supplier` (`s_supplier`)
					) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;";
        $this->setSql($sql)->execute();
    }

    public function addserverip($res) {
        $this->createserverip();
        return $this->insert('serverip', $res)->execute();
    }

    public function editserverip($res, $where = []) {
        $this->createserverip();
        return $this->update('serverip', $res, implode(' and ', $where))->execute();
    }

    public function getserveriplist($where = [], $orderby = 's_id asc') {
        $this->createserverip();		
		if (count($where) > 0) {
            if ($orderby != '')
                $result = $this->setSql("select * from serverip where " . implode(' and ', $where) . " order by " . $orderby)->fetchAll();
            else
                $result = $this->setSql("select * from serverip where " . implode(' and ', $where))->fetchAll();
        }
        else {
            if ($orderby != '')
                $result = $this->setSql("select * from serverip order by " . $orderby)->fetchAll();
            else
                $result = $this->setSql("select * from serverip")->fetchAll();
        }
        return $result;
    }

    public function getserveripbyid($s_id) {
        $this->createserverip();
        return $this->setSql("select * from serverip where s_id = :s_id")->bindValues([':s_id' => $s_id])->fetch();
    }

    public function delserverip($s_id) {
        $this->createserverip();
        return $this->setSql("delete from serverip where s_id=" . $s_id)->execute();
    }
	
					  
	//程序任务
	public function createtask() {
        $sql = "CREATE TABLE IF NOT EXISTS task(
					  `t_id` int(11) NOT NULL AUTO_INCREMENT COMMENT '程序任务表自增ID',
					  `t_title` varchar(100) DEFAULT NULL COMMENT '程序任务名称',
					  `t_task` varchar(255) DEFAULT NULL COMMENT '程序任务',
                      PRIMARY KEY (`t_id`),
                      KEY `t_title` (`t_title`)
					) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;";
        $this->setSql($sql)->execute();
    }

    public function addtask($res) {
        $this->createtask();
        return $this->insert('task', $res)->execute();
    }

    public function edittask($res, $where = []) {
        $this->createtask();
        return $this->update('task', $res, implode(' and ', $where))->execute();
    }

    public function gettasklist($where = [], $orderby = 't_id asc') {
        $this->createtask();		
		if (count($where) > 0) {
            if ($orderby != '')
                $result = $this->setSql("select * from task where " . implode(' and ', $where) . " order by " . $orderby)->fetchAll();
            else
                $result = $this->setSql("select * from task where " . implode(' and ', $where))->fetchAll();
        }
        else {
            if ($orderby != '')
                $result = $this->setSql("select * from task order by " . $orderby)->fetchAll();
            else
                $result = $this->setSql("select * from task")->fetchAll();
        }
        return $result;
    }

    public function gettaskbyid($t_id) {
        $this->createtask();
        return $this->setSql("select * from task where t_id = :t_id")->bindValues([':t_id' => $t_id])->fetch();
    }

    public function deltask($t_id) {
        $this->createtask();
        return $this->setSql("delete from task where t_id=" . $t_id)->execute();
    }
	
	public function curlget($url, $authorization = '', $companyId = '', $extraHeaders = [])
	{
		$result = ['code' => 1, 'data' => []];
		$headers = [
			'Accept: application/json',
		];
		if ($authorization !== '') {
			$headers[] = 'Authorization: ' . $authorization;
		}
		if ($companyId !== '' && $companyId !== null) {
			$headers[] = 'X-Company-Id: ' . $companyId;
		}
		foreach ((array)$extraHeaders as $k => $v) {
			if ($v === '' || $v === null) {
				continue;
			}
			$headers[] = is_int($k) ? (string)$v : ($k . ': ' . $v);
		}
		$ch = curl_init();
		curl_setopt_array($ch, [
			CURLOPT_URL => $url,
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_CONNECTTIMEOUT => 10,
			CURLOPT_TIMEOUT => 30,
			CURLOPT_SSL_VERIFYPEER => true,
			CURLOPT_HTTPHEADER => $headers,
		]);
		$response = curl_exec($ch);
		if ($response === false) {
			$result = ['code' => -1, 'data' => curl_error($ch)];
		} else {
			$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
			if ($httpCode >= 200 && $httpCode < 300) {
				$data = json_decode($response, true);
				$result = ['code' => 1, 'data' => $data];
			} else {
				$result = ['code' => $httpCode, 'data' => $response];
			}
		}
		curl_close($ch);
		return $result;
	}
	
	public function curlpost($url, $authorization = '', $companyId = '', $body = null, $extraHeaders = [])
	{
		$result = ['code' => 1, 'data' => []];
		$headers = [
			'Accept: application/json',
			'Content-Type: application/json',
		];
		if ($authorization !== '') {
			$headers[] = 'Authorization: ' . $authorization;
		}
		if ($companyId !== '' && $companyId !== null) {
			$headers[] = 'X-Company-Id: ' . $companyId;
		}
		foreach ((array)$extraHeaders as $k => $v) {
			if ($v === '' || $v === null) {
				continue;
			}
			$headers[] = is_int($k) ? (string)$v : ($k . ': ' . $v);
		}
		$ch = curl_init();
		$postFields = $body === null ? '{}' : (is_string($body) ? $body : json_encode($body));
		curl_setopt_array($ch, [
			CURLOPT_URL => $url,
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_TIMEOUT => 30,
			CURLOPT_POST => true,
			CURLOPT_POSTFIELDS => $postFields,
			CURLOPT_HTTPHEADER => $headers,
		]);
		$response = curl_exec($ch);
		if ($response === false) {
			$result = ['code' => -1, 'data' => curl_error($ch)];
		} else {
			$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
			if ($httpCode >= 200 && $httpCode < 300) {
				$data = json_decode($response, true);
				$result = ['code' => 1, 'data' => $data];
			} else {
				$result = ['code' => $httpCode, 'data' => $response];
			}
		}
		curl_close($ch);
		return $result;
	}
	
	public function getpageall($url, $type = '', $authorization = '', $companyId = '', $extraQuery = [])
	{
		if ($type !== 'post' && function_exists('crontab_cloud_list_all')) {
			$res = crontab_cloud_list_all($url, $authorization, $companyId, is_array($extraQuery) ? $extraQuery : []);
			return $res['items'];
		}
		$list = [];
		$baseUrl = $url;
		$pageSize = 100;
		$extraQuery = is_array($extraQuery) ? $extraQuery : [];
		$buildUrl = function ($page) use ($baseUrl, &$pageSize, $extraQuery) {
			$q = array_merge($extraQuery, [
				'page'      => $page,
				'page_size' => $pageSize,
			]);
			$sep = (strpos($baseUrl, '?') !== false) ? '&' : '?';
			return $baseUrl . $sep . http_build_query($q);
		};
		$url = $buildUrl(1);
		if($type == 'post') $info = $this->curlpost($url, $authorization, $companyId);
		else $info = $this->curlget($url, $authorization, $companyId);
		if($info['code'] != 1){
			return $list;
		}
		$data = (isset($info['data']) && is_array($info['data'])) ? $info['data'] : [];
		if(isset($data['data']) && is_array($data['data'])){
			$data = $data['data'];
		}
		if(isset($data['page_size']) && intval($data['page_size']) > 0){
			$pageSize = intval($data['page_size']);
		}
		$totalPages = 1;
		if(isset($data['total_page'])){
			$totalPages = intval($data['total_page']);
		}elseif(isset($data['pages'])){
			$totalPages = intval($data['pages']);
		}elseif(isset($data['total']) && $pageSize > 0){
			$totalPages = intval(ceil($data['total'] / $pageSize));
		}elseif(isset($data['page']) && intval($data['page']) > 1 && empty($data['items'])){
			$totalPages = intval($data['page']);
		}
		if($totalPages < 1) $totalPages = 1;
		$items = (isset($data['items']) && is_array($data['items'])) ? $data['items'] : [];
		foreach($items as $v){
			$list[] = $v;
		}
		for($i = 2; $i <= $totalPages; $i++){
			$url = $buildUrl($i);
			if($type == 'post') $infolist = $this->curlpost($url, $authorization, $companyId);
			else $infolist = $this->curlget($url, $authorization, $companyId);
			if($infolist['code'] != 1){
				continue;
			}
			$pageData = $infolist['data'];
			if(isset($pageData['data']) && is_array($pageData['data'])){
				$pageData = $pageData['data'];
			}
			$pageItems = (isset($pageData['items']) && is_array($pageData['items'])) ? $pageData['items'] : [];
			foreach($pageItems as $v){
				$list[] = $v;
			}
		}
		return $list;		
	}
	
	//发送短信接口
	public function sendsms($phone, $content) {
        // 短信宝账号和密码从环境变量读，不写在代码里（密码填平台要求的 md5 值）
        $curl = 'http://api.smsbao.com/sms?u=' . rawurlencode((string) getenv('SMSBAO_USER')) . '&p=' . rawurlencode((string) getenv('SMSBAO_PASS')) . '&m='.$phone.'&c=' . $content;
		$ch = curl_init();
		curl_setopt($ch, CURLOPT_URL, $curl);
		curl_setopt($ch, CURLOPT_CUSTOMREQUEST, "GET");
		curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, FALSE);
		curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, FALSE);
		curl_setopt($ch, CURLOPT_USERAGENT, 'Mozilla/5.0 (compatible; MSIE 5.01; Windows NT 5.0)');
		curl_setopt($ch, CURLOPT_FOLLOWLOCATION, 1);
		curl_setopt($ch, CURLOPT_AUTOREFERER, 1);
		curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
		$result = curl_exec($ch);
		return $result;
    }
	
	/**
     * 实现重写 array_column 方法
     * @param $input
     * @param $columnKey
     * @param $indexKey
     * @return array
     */
	function customArrayColumn($input, $columnKey, $indexKey = null)
    {
        $result = [];
        if (!is_array($input)) {
            return $result;
        }
        foreach ($input as $row) {
            if (!is_array($row)) {
                continue;
            }
            if (array_key_exists($columnKey, $row)) {
                if ($indexKey !== null && array_key_exists($indexKey, $row)) {
                    $result[$row[$indexKey]] = $row[$columnKey];
                } else {
                    $result[] = $row[$columnKey];
                }
            }
        }
        return $result;
    }

	/**
	 * 按 serverip 表重写各机 .cron 文件（API / CLI 共用）
	 * @return string '1' 成功；'serverip_empty' 无服务器；'crontab_dir_error' 目录不可写；'0' 其它失败
	 */
	public function updateCrontabFiles()
	{
		$cfg = [];
		try {
			$cfg = \H2O::getAppConfigs();
		} catch (\Exception $e) {
			$cfg = [];
		}
		$root = !empty($cfg['CRONTAB_ROOT']) ? rtrim($cfg['CRONTAB_ROOT'], '/\\') : '/opt/jdy2/crontab';
		$cronDir = $root . DIRECTORY_SEPARATOR . 'crontab';
		if (!is_dir($cronDir) && !@mkdir($cronDir, 0755, true)) {
			return 'crontab_dir_error';
		}
		if (!is_writable($cronDir)) {
			return 'crontab_dir_error';
		}

		$serveriplist = $this->getserveriplist();
		if (empty($serveriplist) || !is_array($serveriplist)) {
			return 'serverip_empty';
		}

		$ok = true;
		foreach ($serveriplist as $s) {
			$serverip = isset($s['s_title']) ? $s['s_title'] : '';
			$serverphp = isset($s['s_php']) ? $s['s_php'] : '';
			if ($serverip === '' || $serverphp === '') {
				$ok = false;
				continue;
			}

			$crontab = '';
			$crontab .= '######CRONTAB定时任务=>请进入CRONTAB系统操作######' . PHP_EOL;
			$crontab .= '#写入后由 installcrontab.sh 立即安装到 /var/spool/cron/root' . PHP_EOL;
			$crontab .= PHP_EOL;
			$seenExec = [];

			$timingtasklist = $this->gettimingtasklist(["t_status='启用'", "t_serverip='" . $serverip . "'"], "t_title asc");
			foreach ($timingtasklist as $v) {
				$t_minute = isset($v['t_minute']) ? $v['t_minute'] : '*';
				$t_hour = isset($v['t_hour']) ? $v['t_hour'] : '*';
				$t_day = isset($v['t_day']) ? $v['t_day'] : '*';
				$t_month = isset($v['t_month']) ? $v['t_month'] : '*';
				$t_week = (isset($v['t_week']) && $v['t_week'] !== '') ? $v['t_week'] : '*';
				$tasktype = isset($v['t_tasktype']) ? (string)$v['t_tasktype'] : '';
				$taskPath = isset($v['t_task']) ? (string)$v['t_task'] : '';
				$isMessageSchedule = in_array($tasktype, ['auto', 'push', 'form', 'data'], true)
					|| stripos($taskPath, 'sendmessage.php') !== false
					|| stripos($taskPath, 'sendcompanymessage.php') !== false;
				if (!$isMessageSchedule && isset($v['t_type']) && $v['t_type'] === '周期') {
					$t_minute = ($t_minute != '*' && $t_minute != '0') ? '*/' . $t_minute : $t_minute;
					$t_hour = ($t_hour != '*' && $t_hour != '0') ? '*/' . $t_hour : $t_hour;
					$t_day = ($t_day != '*' && $t_day != '0') ? '*/' . $t_day : $t_day;
					$t_month = ($t_month != '*' && $t_month != '0') ? '*/' . $t_month : $t_month;
					$t_week = ($t_week != '*' && $t_week != '0') ? '*/' . $t_week : $t_week;
				}
				$adminid = (isset($v['t_adminid']) && $v['t_adminid'] !== '') ? $v['t_adminid'] : '0';
				$cid = (isset($v['t_cid']) && $v['t_cid'] !== '') ? $v['t_cid'] : '0';
				$taskid = isset($v['t_taskid']) ? $v['t_taskid'] : '';
				$task = isset($v['t_task']) ? $v['t_task'] : '';
				$platform = isset($v['t_platform']) ? $v['t_platform'] : '';
				$isHttpTask = ($platform === 'cube')
					|| (stripos($task, 'http://') === 0)
					|| (stripos($task, 'https://') === 0);
				if ($isHttpTask) {
					$runner = $root . '/runfactory.php';
					$execs = $serverphp . ' ' . $runner . ' ' . $cid . ' ' . $adminid . ' ' . $taskid;
				} else {
					$jobid = (isset($v['t_jobid']) && $v['t_jobid'] !== '') ? $v['t_jobid'] : '';
					$execs = $serverphp . ' ' . $task . ' ' . $cid . ' ' . $taskid
						. ($jobid !== '' ? (' ' . $jobid) : '')
						. ' 2>&1 | ' . $serverphp . ' ' . $root . '/addcrontabrecord.php '
						. $task . ' ' . $cid . ' ' . $adminid . ' ' . $taskid;
				}
				$execLine = $t_minute . ' ' . $t_hour . ' ' . $t_day . ' ' . $t_month . ' ' . $t_week . ' ' . $execs;
				if (isset($seenExec[$execLine])) {
					continue;
				}
				$seenExec[$execLine] = true;
				$crontab .= '#' . $v['t_title'] . PHP_EOL;
				$crontab .= $execLine . PHP_EOL;
				$crontab .= PHP_EOL;
			}

			$file = $cronDir . DIRECTORY_SEPARATOR . str_replace('.', '', $serverip) . '.cron';
			if (@file_put_contents($file, $crontab) === false || !$this->installLocalCrontab($serverip, $file)) {
				$ok = false;
			}
		}
		return $ok ? '1' : '0';
	}

	/**
	 * 生成后立即安装本机 Cron，使下一分钟的任务使用刚写入的清单。
	 */
	public function installLocalCrontab($serverip, $file)
	{
		$serverip = trim((string)$serverip);
		$base = basename((string)$file);
		if ($serverip === '' || !preg_match('/^[0-9]+\.cron$/', $base)) {
			return false;
		}
		if (!in_array($serverip, $this->localIpv4List(), true)) {
			return true;
		}
		$script = dirname(dirname($file)) . DIRECTORY_SEPARATOR . 'installcrontab.sh';
		if (!is_file($script)) {
			return false;
		}
		$cmd = escapeshellarg($script) . ' ' . escapeshellarg($base);
		if (false) { // jdy2：不走 sudo；installcrontab.sh 只落同步标记，crontab-sync.sh 装进 jdy2cron 用户，不碰 /var/spool/cron/root
			$cmd = 'sudo -n ' . $cmd;
		}
		$output = [];
		$code = 1;
		@exec($cmd . ' 2>&1', $output, $code);
		return $code === 0;
	}

	private function localIpv4List()
	{
		$ips = [];
		if (!empty($_SERVER['SERVER_ADDR']) && $_SERVER['SERVER_ADDR'] !== '127.0.0.1') {
			$ips[] = (string)$_SERVER['SERVER_ADDR'];
		}
		$lines = [];
		@exec('hostname -I 2>/dev/null', $lines);
		foreach (preg_split('/\s+/', implode(' ', $lines)) as $ip) {
			$ip = trim((string)$ip);
			if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
				$ips[] = $ip;
			}
		}
		try {
			if (class_exists('H2O', false)) {
				$cfg = \H2O::getAppConfigs();
				$configured = isset($cfg['DEFAULT_SERVER_IP']) ? trim((string)$cfg['DEFAULT_SERVER_IP']) : '';
				if (filter_var($configured, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
					$ips[] = $configured;
				}
			}
		} catch (\Exception $e) {
		}
		return array_values(array_unique($ips));
	}

	/**
	 * 解析默认执行机 IP（优先 serverip 表首条，否则配置 DEFAULT_SERVER_IP）
	 */
	public function getDefaultServerIp()
	{
		$list = $this->getserveriplist();
		if (!empty($list[0]['s_title'])) {
			return $list[0]['s_title'];
		}
		try {
			$cfg = \H2O::getAppConfigs();
			if (!empty($cfg['DEFAULT_SERVER_IP'])) {
				return $cfg['DEFAULT_SERVER_IP'];
			}
		} catch (\Exception $e) {
		}
		return '114.66.45.215';
	}
	
}
