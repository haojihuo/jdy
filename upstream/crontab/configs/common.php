<?php
/**
 * 系统公共配置信息
 */
return [
	'version'					=>	'0.1.0', //系统版本号
    'runenv'					=>	'prod', //prod:生产环境，dev:开发环境，test:测试环境 默认情况下为prod
    'debug'					    =>	false, //查看程序执行情况 例如运行时间、消耗内存等
    'db'						=>	include(__DIR__.DS.'db.php'), //数据库配置信息
	'URL_API' => 'https://cloud.ddjfb-jdy.com/crontab/', // 本 API 服务对外地址
	'URL_CLOUD' => 'https://cloud.ddjfb-jdy.com/', // 关联云平台（Vue 前端 / SSO 所在域）
	'URL_CUBE' => 'https://cloud.ddjfb-jdy.com/', // 魔方表单（字段编码器回调失败时兜底拉实例成员）
	// Crontab 文件生成（供 Timingtask::updateCrontabFiles 使用）
	'CRONTAB_ROOT' => '/opt/jdy2/crontab',
	'DEFAULT_SERVER_IP' => '114.66.45.215',
	// Api.getcrontablist 只读当前项目为默认服务器生成的 cron 文件
	'CRONTAB_LIST_FILE' => '/opt/jdy2/crontab/crontab/1146645215.cron',
];