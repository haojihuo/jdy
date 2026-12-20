<?php
namespace app\unit\models;
use H2O\db\Command;

/**
 * 轻量会话辅助（API 场景下主要用于操作日志落库；不再做后台页面登录跳转）
 */
class Session extends Command
{
	public function __construct()
    {
		if (session_status() === PHP_SESSION_NONE) {
			@session_start();
		}
    }
	public function getsession($session)
	{
		return isset($_SESSION[$session]) ? $_SESSION[$session] : null;
	}
	public function setsession($session, $value)
	{
	    $_SESSION[$session] = $value;
	}
	public function clearsession($session)
	{
	    unset($_SESSION[$session]);
	}
	public function delsession()
	{
		session_destroy();
	}

	/**
	 * API 鉴权检查：已登录返回 true，否则返回 false（由调用方输出 JSON 401）
	 */
	public function checklogin()
    {
        $admin_id = $this->getsession('admin_id');
        return is_numeric($admin_id);
    }
}
