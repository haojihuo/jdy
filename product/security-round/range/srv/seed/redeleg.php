<?php
// 重新换一张委托凭证（delegate_in_a）。产品规定委托凭证最长 8 小时（DELEGATE_TOKEN_MAX_HOURS），过期后委托身份全回 401，
// 扫描前看一下；换完要重拍快照（setup.sh snap），否则扫描开头的还原会把新凭证删掉。用法：range.sh run 'php range/srv/seed/redeleg.php'
require __DIR__.'/lib.php';
function ins($d,$t,$v){ foreach(q($d,"show columns from `$t`") as $c){ if(isset($v[$c['Field']])||$c['Extra']==='auto_increment'||$c['Null']==='YES'||$c['Default']!==null||str_contains($c['Extra'],'GENERATED')) continue; $y=$c['Type']; $v[$c['Field']]=preg_match('/int|decimal/',$y)?0:(str_contains($y,'json')?'[]':(preg_match('/time|date/',$y)?date('Y-m-d H:i:s'):'')); } $k=array_keys($v); q($d,"insert into `$t` (`".implode('`,`',$k)."`) values (".implode(',',array_fill(0,count($k),'?')).")",array_values($v)); return (int)db($d)->lastInsertId(); }
$now=date('Y-m-d H:i:s'); $dl=$IDS['partner']['delegation_id'];
$code=bin2hex(random_bytes(20)); ins('newcube_users','jdy2_delegate_enter_codes',['code_hash'=>hash('sha256',$code),'delegation_id'=>$dl,'user_id'=>303,'target_kind'=>'production','expires_at'=>gmdate('Y-m-d H:i:s',time()+600),'created_at'=>$now,'updated_at'=>$now]);
$r=t('p_delegate','POST','auth/delegate/exchange',['code'=>$code],'委托进入甲企业'); $tk=$r['token']??$r['access_token']??null;
if($tk){ $TK=json_decode(file_get_contents(W.'/run/tokens.json'),true); $TK['delegate_in_a']=$tk; file_put_contents(W.'/run/tokens.json',json_encode($TK)); echo "委托凭证已换（8 小时内有效）\n"; } else exit(1);
