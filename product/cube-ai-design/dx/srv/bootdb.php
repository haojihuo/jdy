<?php
$R=getenv('R'); $D="/srv/jdy-work/$R"; $P="wrap_{$R}_"; $e=parse_ini_file("$D/run/db.env"); mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
$h=new mysqli('127.0.0.1',$e['DB_USERNAME'],$e['DB_PASSWORD']); $h->set_charset('utf8mb4');
$run=function($db,$sql)use($h){ $h->select_db($db); $h->multi_query($sql); do{ if($r=$h->store_result()) $r->free(); }while($h->more_results()&&$h->next_result()); };
$c=$P.'newcube_company'; if(!$h->query("SHOW TABLES FROM `$c` LIKE 'companies'")->num_rows){ $s=file_get_contents("$D/app/server/seed/company-schema.sql"); if(preg_match('/^\s*(USE|CREATE DATABASE)\b|jdy2_/mi',$s,$m)&&stripos($m[0],'jdy2_')===false){ echo "种子里有切库语句，停\n"; exit(1);} $run($c,$s); echo "企业库表结构已灌\n"; }
$x=file_get_contents("$D/app/server/14-crontab.sh"); preg_match('/CREATE TABLE IF NOT EXISTS serverip\(.*?ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;/s',$x,$a); preg_match('/CREATE TABLE IF NOT EXISTS timingtask\(.*?ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;/s',$x,$b);
$ip='127.0.0.1'; if(preg_match("/'DEFAULT_SERVER_IP' => '([0-9.]+)'/",file_get_contents("$D/app/crontab/configs/common.php"),$m)) $ip=$m[1];
$run($P.'crontab',str_replace('\\`','`',$a[0].$b[0])."INSERT INTO serverip(s_title,s_php,s_supplier) SELECT '$ip','/usr/bin/php','range' FROM DUAL WHERE NOT EXISTS(SELECT 1 FROM serverip);"); echo "消息中心平台表就绪\n";
