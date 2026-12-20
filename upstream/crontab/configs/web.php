<?php
/**
 * API 服务配置（Vue 前后端分离，无服务端渲染页面）
*/
$config = include(__DIR__.DS.'common.php'); //公共配置信息
$config['basePath'] = dirname(__DIR__).DS.'apps'.DS.'unit'; //程序主目录
$config['defaultLayout'] = ''; // API 不使用布局
$config['request']	= include(__DIR__.'/request.php'); //路由规则
$config['logRecord'] = false;
$config['cloudHost'] = isset($config['URL_CLOUD']) ? $config['URL_CLOUD'] : 'https://cloud.jdyclouds.com/';
return $config;