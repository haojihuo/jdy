<?php // 自建企业自检：真口令登录、看自己的、看不到甲的。用法 NEWCO=编号:名字 php cocheck.php（不输出口令和凭证）
require __DIR__.'/seed/lib.php'; $n=0; [$c,$k]=explode(':',getenv('NEWCO')); $pw=json_decode(file_get_contents(RD.'/passwords.json'),true); $a=json_decode(file_get_contents(W.'/run/ids.json'),true)['obj']; $A=$a['a']??reset($a);
foreach($U as $id=>$u){ $w=$u['k']; $m='199'.str_pad((string)$id,8,'0',STR_PAD_LEFT); $p=$pw[$id];
 $r=http('POST',"http://127.0.0.1:{$C['front']}/api/v1/auth/login",['username'=>$m,'mobile'=>$m,'password'=>$p,'company_id'=>(int)$c,'client'=>'pc'],[],$l); $me=api($w,'GET','auth/me',null,$x); $s=api($w,'GET','system-apps',null,$y); $o=api($w,'GET','org/members',null,$z);
 echo str_pad($w,20)," 登录 $l  auth/me $x 企业 ",($me['company_id']??'-'),"  system-apps $y 条数 ",$y<300?count($s):'-',"  成员 $z\n"; }
foreach(["甲的人拿我的系统编号"=>["a_super",$IDS["obj"][$k]["sysA"]],"我的人拿甲的系统编号"=>[$k."_super",$A["sysA"]]] as $t=>[$w,$i]){ api($w,"GET","system-apps/$i/columns",null,$x); echo "$t → {$x}（应为 403 或 404）\n"; }
