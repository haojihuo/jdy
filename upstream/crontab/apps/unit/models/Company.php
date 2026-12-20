<?php
namespace app\unit\models;
use H2O\db\Command;

class Company extends Command {

    public function __construct($company_id) {
        $company_id = intval($company_id);
        if ($company_id <= 0) {
            throw new \InvalidArgumentException('Invalid company_id');
        }
        // company 配置只描述远程实例（可不写 dbname），库名由 cid 决定为 company_{cid}
        $db = \H2O::getAppConfigs('db');
        if (!isset($db['company']) || !is_array($db['company'])) {
            throw new \Exception('Connect failure config is not found"company');
        }
        $config = $db['company'];
        $error = [];
        foreach (['host' => 'string', 'username' => 'string', 'password' => 'string'] as $k => $type) {
            if (!isset($config[$k]) || !is_string($config[$k])) {
                $error[] = $k . ':' . $type;
            }
        }
        if (!empty($error)) {
            throw new \Exception('Config error is "' . implode(',', $error) . '"');
        }
        $port = isset($config['port']) ? (int)$config['port'] : 3306;
        $charset = 'utf8mb4';
        // 不选默认库，避免依赖 configs/db.php 中的 company.dbname
        $dsn = 'mysql:host=' . $config['host'] . ';port=' . $port . ';charset=' . $charset;
        try {
            $this->pdo = new \PDO($dsn, $config['username'], $config['password']);
            $this->pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
            $this->pdo->setAttribute(\PDO::ATTR_EMULATE_PREPARES, false);
            $this->pdo->exec('SET NAMES ' . $charset);
        } catch (\PDOException $e) {
            throw new \Exception('PDOException:' . $e->getMessage(), (int)$e->getCode(), $e);
        }
        $dbname = 'jdy2_company_' . $company_id;
        $stmt = $this->pdo->query('SHOW DATABASES LIKE ' . $this->pdo->quote($dbname));
        $exists = $stmt ? $stmt->fetch() : false;
        if (!$exists) {
            throw new \RuntimeException('company_db_not_found:' . $dbname);
        }
        $this->pdo->exec('USE `' . $dbname . '`');
        $this->dbname = $dbname;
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
	
	//创建定时任务消息表
    public function createtaskmessage() {
        $sql = "CREATE TABLE IF NOT EXISTS taskmessage(
					  `id` int(11) NOT NULL AUTO_INCREMENT COMMENT '自增ID',
					  `title` varchar(255) DEFAULT NULL COMMENT '任务名称',
					  `sendgrade` varchar(100) DEFAULT NULL COMMENT '级别',	
					  `types` varchar(100) DEFAULT NULL COMMENT '提醒类型(自定义时间提醒auto/表单日期提醒form/新数据提交时提醒data)',
					  `sendmantype` varchar(100) DEFAULT NULL COMMENT '推送对象类型(企业全员all/组织organization/指定人员specifial/表单控件form)',					  
					  `sendman` varchar(255) DEFAULT NULL COMMENT '推送对象',
                      `sendmandeptid` varchar(100) DEFAULT NULL COMMENT '推送对象部门ID',
					  `sendmanids` text DEFAULT NULL COMMENT '推送对象ID集合',
					  `sendmanopenids` text DEFAULT NULL COMMENT '推送对象OPENID集合',
					  `systemid` varchar(100) DEFAULT NULL COMMENT '系统ID',
					  `projectid` varchar(100) DEFAULT NULL COMMENT '栏目ID',
					  `contenttype` varchar(100) DEFAULT NULL COMMENT '消息内容类型',
					  `content` text DEFAULT NULL COMMENT '消息正文',
					  `image` text DEFAULT NULL COMMENT '上传图片',
					  `imageposition` varchar(100) DEFAULT NULL COMMENT '图片位置',
					  `repeat` varchar(100) DEFAULT NULL COMMENT '重复周期',
					  `repeatend` varchar(100) DEFAULT NULL COMMENT '结束时间',
					  `datefield` varchar(100) DEFAULT NULL COMMENT '日期字段',
					  `compare` varchar(100) DEFAULT NULL COMMENT '提醒时机(当前local/之前before/之后after)',
					  `comparenum` varchar(100) DEFAULT NULL COMMENT '提醒时机数字',
					  `comparerate` varchar(100) DEFAULT NULL COMMENT '提醒时机频率(分钟minute/小时hour/天day)',
					  `conditiontype` varchar(100) DEFAULT NULL COMMENT '提醒条件类型(任意数据anyone/满足条件的数据condition)',
					  `condition` text DEFAULT NULL COMMENT '提醒条件',
					  `readend` varchar(100) DEFAULT '0' COMMENT '已读ID集合',
					  `confirm` varchar(100) DEFAULT NULL COMMENT '确认机制',
					  `confirmendids` varchar(100) DEFAULT '0' COMMENT '已确认ID集合',
					  `status` varchar(100) DEFAULT '停用' COMMENT '状态',
					  `sendstyle` varchar(100) DEFAULT NULL COMMENT '推送方式(站内信/微信)',
					  `sendurl` text DEFAULT NULL COMMENT '跳转链接',
					  `sendtime` varchar(100) DEFAULT NULL COMMENT '发送时间',
					  `sendmonth` varchar(100) DEFAULT NULL COMMENT '任务月份',
					  `sendday` varchar(100) DEFAULT NULL COMMENT '任务日期',
					  `sendhour` varchar(100) DEFAULT NULL COMMENT '任务小时',
					  `sendminute` varchar(100) DEFAULT NULL COMMENT '任务分钟',
					  `sendweek` varchar(100) DEFAULT '*' COMMENT '任务星期(0-7，0和7为周日)',
					  `isdel` varchar(100) DEFAULT '0' COMMENT '是否删除',
                      PRIMARY KEY (`id`)
					) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;";
        $this->setSql($sql)->execute();
		$this->ensuretaskmessagecolumns();
    }

	/** 已有 taskmessage 表补齐企业端字段（CREATE TABLE IF NOT EXISTS 不会加列） */
	public function ensuretaskmessagecolumns()
	{
		$cols = $this->setSql('SHOW COLUMNS FROM taskmessage')->fetchAll();
		$names = [];
		foreach ((array)$cols as $c) {
			if (isset($c['Field'])) {
				$names[] = $c['Field'];
			}
		}
		$alters = [
			['sendmantype', "ALTER TABLE taskmessage ADD COLUMN `sendmantype` varchar(100) DEFAULT NULL COMMENT '推送对象类型(企业全员all/组织organization/指定人员specifial/表单控件form)' AFTER `sendgrade`"],
			['types', "ALTER TABLE taskmessage ADD COLUMN `types` varchar(100) DEFAULT NULL COMMENT '提醒类型(自定义时间提醒auto/表单日期提醒form/新数据提交时提醒data)' AFTER `sendgrade`"],
			['sendmandeptid', "ALTER TABLE taskmessage ADD COLUMN `sendmandeptid` text DEFAULT NULL COMMENT '推送对象部门ID' AFTER `sendman`"],
			['systemid', "ALTER TABLE taskmessage ADD COLUMN `systemid` varchar(100) DEFAULT NULL COMMENT '系统ID' AFTER `sendmanopenids`"],
			['projectid', "ALTER TABLE taskmessage ADD COLUMN `projectid` varchar(100) DEFAULT NULL COMMENT '栏目ID' AFTER `systemid`"],
			['datefield', "ALTER TABLE taskmessage ADD COLUMN `datefield` varchar(100) DEFAULT NULL COMMENT '日期字段' AFTER `repeatend`"],
			['compare', "ALTER TABLE taskmessage ADD COLUMN `compare` varchar(100) DEFAULT NULL COMMENT '提醒时机(当前local/之前before/之后after)' AFTER `datefield`"],
			['comparenum', "ALTER TABLE taskmessage ADD COLUMN `comparenum` varchar(100) DEFAULT NULL COMMENT '提醒时机数字' AFTER `compare`"],
			['comparerate', "ALTER TABLE taskmessage ADD COLUMN `comparerate` varchar(100) DEFAULT NULL COMMENT '提醒时机频率(分钟minute/小时hour/天day)' AFTER `comparenum`"],
			['conditiontype', "ALTER TABLE taskmessage ADD COLUMN `conditiontype` varchar(100) DEFAULT NULL COMMENT '提醒条件类型(任意数据anyone/满足条件的数据condition)' AFTER `comparerate`"],
			['condition', "ALTER TABLE taskmessage ADD COLUMN `condition` text DEFAULT NULL COMMENT '提醒条件' AFTER `conditiontype`"],
			['sendweek', "ALTER TABLE taskmessage ADD COLUMN `sendweek` varchar(100) DEFAULT '*' COMMENT '任务星期(0-7，0和7为周日)' AFTER `sendminute`"],
			['filter_rules', "ALTER TABLE taskmessage ADD COLUMN `filter_rules` text DEFAULT NULL COMMENT '筛选规则JSON' AFTER `condition`"],
		];
		foreach ($alters as $item) {
			if (in_array($item[0], $names, true)) {
				continue;
			}
			try {
				$this->setSql($item[1])->execute();
			} catch (\Exception $e) {
			}
		}
	}

	/** 表单日期提醒：魔方字段编码器拆出的待发送作业（每条单据一次） */
	public function createtaskmessagejob()
	{
		$sql = "CREATE TABLE IF NOT EXISTS taskmessagejob(
					  `job_id` int(11) NOT NULL AUTO_INCREMENT COMMENT '作业自增ID',
					  `taskmessage_id` varchar(100) DEFAULT NULL COMMENT '任务ID',
					  `instanceid` varchar(100) DEFAULT NULL COMMENT '表单实例ID',
					  `content` longtext DEFAULT NULL COMMENT '已替换变量的正文',
					  `sendmanids` text DEFAULT NULL COMMENT '本条接收人ID集合',
					  `fire_at` datetime DEFAULT NULL COMMENT '计划发送时间',
					  `status` varchar(20) DEFAULT 'pending' COMMENT 'pending/sent/skip',
					  `timingtask_id` varchar(100) DEFAULT NULL COMMENT '对应 timingtask.t_id',
					  `timer` datetime DEFAULT NULL COMMENT '写入时间',
					  PRIMARY KEY (`job_id`),
					  KEY `taskmessage_id` (`taskmessage_id`),
					  KEY `instanceid` (`instanceid`),
					  KEY `fire_at` (`fire_at`),
					  KEY `status` (`status`)
					) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;";
		$this->setSql($sql)->execute();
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
	
	public function getip()
	{
		$user_IP = isset($_SERVER["HTTP_VIA"]) && $_SERVER["HTTP_VIA"] ? (isset($_SERVER["HTTP_X_FORWARDED_FOR"]) ? $_SERVER["HTTP_X_FORWARDED_FOR"] : $_SERVER["REMOTE_ADDR"]) : (isset($_SERVER["REMOTE_ADDR"]) ? $_SERVER["REMOTE_ADDR"] : '');
		$user_IP = $user_IP ? $user_IP : (isset($_SERVER["REMOTE_ADDR"]) ? $_SERVER["REMOTE_ADDR"] : '');
		return $user_IP;
	}

	//记录日志（API 可传入 admin_id / admin_account）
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
}
