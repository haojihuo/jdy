<?php
// 第一段：系统、栏目、表单、流程（甲乙两家各一套；编号都写进 run/ids.json）
require __DIR__.'/lib.php'; $sysA=$IDS['sysA']??[]; $o=$IDS['obj']??[];
$nc=getenv('NEWCO')?explode(':',getenv('NEWCO')):null; if(!$nc) t('plat_super','POST','billing/admin/companies/1/subscription',['edition_code'=>'INTERNAL','remark'=>'靶场'],'平台开通内部版');
foreach($nc?[(int)$nc[0]=>$nc[1]]:[11=>'a',12=>'b',21=>'p'] as $c=>$k){ t('plat_super','POST',"billing/admin/companies/$c/subscription",['edition_code'=>'FLAGSHIP','remark'=>'靶场'],"$k 开通") ?? t('plat_super','POST',"billing/admin/companies/$c/subscription",['edition_code'=>'PRO','remark'=>'靶场'],"$k 开通 PRO"); }
$schema=fn($n)=>['formSchema'=>['title'=>$n,'labelWidth'=>100],'fieldSchema'=>[['id'=>'f1','code'=>'f1','type'=>'input_number','label'=>'数量','props'=>(object)[]],['id'=>'f2','code'=>'f2','type'=>'textarea','label'=>'说明','props'=>(object)[]],['id'=>'f3','code'=>'f3','type'=>'input','label'=>'名称','props'=>(object)[]]],'runtimeState'=>(object)[]];
foreach($nc?[(int)$nc[0]=>$nc[1]]:[11=>'a',12=>'b'] as $c=>$k){ $su=$k.'_super'; $x=$o[$k]??[]; if($c===12||$nc) require __DIR__."/bump.php";
 foreach(['A','B'] as $s){ if(isset($x["sys$s"])) continue; $r=t($su,'POST','system-apps',['name'=>"$k 的 $s 系统",'description'=>"机密标记-$k"],"系统 $s"); if(!$r) continue; $sid=idof($r); $x["sys$s"]=$sid; if($c===12||$nc) require __DIR__."/bump.php";
  foreach(['flow_form'=>'采购申请单','form'=>'客户台账','dashboard'=>'看板','aggregate'=>'汇总表'] as $nt=>$nm){ $r=t($su,'POST',"system-apps/$sid/columns",['node_type'=>$nt,'name'=>"$nm$s"],"栏目 $nt"); if($r) $x["col_{$nt}_$s"]=idof($r); }
  foreach(['flow_form','form'] as $nt){ $cid=$x["col_{$nt}_$s"]??0; $r=t($su,'POST','forms/designer/definitions',['system_id'=>$sid,'column_id'=>$cid,'schema'=>$schema("$nt$s")],"定义 $nt"); if($r) $x["def_{$nt}_$s"]=idof($r); if($c===12||$nc) require __DIR__."/bump.php"; t($su,'PUT',"system-apps/$sid/columns/$cid/publish",['definition_id'=>$x["def_{$nt}_$s"]??null,'scopes'=>[['name'=>'全员','data_scope'=>'manage_all','member_scope'=>'all']]],"发布 $nt"); }
  $cid=$x["col_flow_form_$s"]??0; $ap=$nc?$c*100+2:($c===11?102:202); $flow=['nodes'=>[['id'=>'start','type'=>'start','name'=>'开始'],['id'=>'n1','type'=>'approval','name'=>'主管审批','approver'=>['mode'=>'member','members'=>[['user_id'=>$ap,'iam_user_id'=>$ap,'name'=>$U[$ap]['n']]]]],['id'=>'end','type'=>'end','name'=>'结束']]];
  $r=t($su,'POST','approval-flows',['system_id'=>$sid,'column_id'=>$cid,'flow'=>$flow],'流程'); if($r){ $x["flow_$s"]=idof($r); if($c===12||$nc) require __DIR__."/bump.php"; t($su,'POST',"approval-flows/{$x["flow_$s"]}/enable",['system_id'=>$sid,'column_id'=>$cid],'启用流程'); }
  $m=array_keys(array_filter($U,fn($u)=>$u['c']===$c)); t($su,'PUT',"system-apps/$sid/access-members",['iam_user_ids'=>$m,'member_ids'=>$m,'user_ids'=>$m],'系统成员'); }
 $o[$k]=$x; save('obj',$o); $sysA[$c]=$x['sysA']??0; }
$sysA[1]=0; $sysA[21]=0; save('sysA',$sysA); echo '失败 ',count($FAIL),"\n";
