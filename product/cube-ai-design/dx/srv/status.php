<?php
$R=getenv('R'); $C=json_decode(file_get_contents("/srv/jdy-work/$R/run/range.json"),true); $ok=0;$bad=[];
$g=function($p,$u){ $c=curl_init("http://127.0.0.1:$p$u"); curl_setopt_array($c,[CURLOPT_RETURNTRANSFER=>1,CURLOPT_TIMEOUT=>20,CURLOPT_PROXY=>'']); curl_exec($c); return curl_getinfo($c,CURLINFO_RESPONSE_CODE); };
foreach($C['svc'] as $n=>$p){ $x=$g($p,$n==='oss'?'/healthz':'/up'); // oss 的健康地址是 /healthz，产品就是这么定的
  if($x===200)$ok++; else $bad[]="$n:$x"; }
foreach(['crontab'=>[$C['crontab'],'/web/Api.x'],'qrstudio'=>[$C['qr'],'/actuator/health'],'zhenyin'=>[$C['zhenyin'],'/healthz'],'front'=>[$C['front'],'/'],'网关经入口'=>[$C['front'],'/up']] as $n=>[$p,$u]){ $x=$g($p,$u); echo "$n $x\n"; }
echo "Laravel 服务健康 $ok / ",count($C['svc']),$bad?'，不正常：'.implode(' ',$bad):'',"\n";
