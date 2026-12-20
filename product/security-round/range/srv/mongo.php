<?php
// Mongo：第一次启动时建管理员和靶场账号；账号只授权 wrap_<靶场>_* 的库（Mongo 没有通配授权，逐个列出）。每次启动都实测碰不到 jdy2_*
$R=getenv('R'); $RUN="/srv/jdy-work/$R/run"; $S=json_decode(file_get_contents("$RUN/secrets.json"),true); $C=json_decode(file_get_contents("$RUN/range.json"),true); $P="wrap_{$R}_"; $h="127.0.0.1:{$C['mongo']}";
function cmd($u,$db,$c){ try{ (new MongoDB\Driver\Manager($u))->executeCommand($db,new MongoDB\Driver\Command($c)); return ''; }catch(Throwable $e){ return $e->getMessage(); } }
$dbs=[$P.'newcube',$P.'dfm']; for($i=1;$i<=400;$i++) $dbs[]=$P."company_$i"; foreach($C['db'] as $d) $dbs[]=$d;
$role=array_map(fn($d)=>['role'=>'dbOwner','db'=>$d],array_values(array_unique($dbs))); $u="mongodb://wrap_$R:{$S['mongo']}@$h/?authSource=admin";
if(cmd($u,$P.'newcube',['find'=>'x','limit'=>1])!==''){ $ap=$S['mongo'].'a'; cmd("mongodb://$h",'admin',['createUser'=>'rangeadmin','pwd'=>$ap,'roles'=>['root']]); $e=cmd("mongodb://rangeadmin:$ap@$h/?authSource=admin",'admin',['createUser'=>"wrap_$R",'pwd'=>$S['mongo'],'roles'=>$role]); if($e!==''){ echo "建 Mongo 账号失败：$e\n"; exit(1);} }
if(($e=cmd($u,$P.'company_1',['insert'=>'_t','documents'=>[['a'=>1]]]))!==''){ echo "靶场 Mongo 账号用不了：$e\n"; exit(1); } cmd($u,$P.'company_1',['drop'=>'_t']);
foreach([[$u,'jdy2_company_1'],[$u,'jdy2_newcube'],["mongodb://$h",$P.'newcube']] as [$x,$d]) if(!preg_match('/not authorized|requires authentication/',cmd($x,$d,['find'=>'x','limit'=>1]))){ echo "Mongo 账号隔离没生效：$d\n"; exit(1); }
echo "Mongo 放行：独立实例 {$h}，靶场账号碰不到 jdy2_*，不带账号也读不了\n";
