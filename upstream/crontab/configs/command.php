<?php
/**
 * 系统控制配置信息
 */
$config = include(__DIR__.DS.'common.php'); //公共配置信息
$config['basePath'] = dirname(__DIR__).DS.'apps'.DS.'commands'; //程序主目录
$config['devauthor'] = [
    'program'   =>  'h2otest',
    'author'    =>  'ybluesky'
];
$config['daemon'] = [
    'route'    =>  [
        'Dtest.index', //进程测试
        'Ddock.index'
    ]
];
return $config;