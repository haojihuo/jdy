<?php
// 做一个真安装包：平台商品 1（进销存）走「打包 → 提审 → 审核流水线 → 签名 → 发布」。签名用靶场自己的测试密钥（run/keys），不碰开发站和正式站的密钥。
// 用法：STEP=build|show|submit|review|approve php pkg.php   （每步都能重跑，打印当前状态）
require __DIR__.'/seed/lib.php'; $P='plat_super'; $PID=(int)(getenv('PID')?:1); $st=$IDS['pkg']??[]; $step=getenv('STEP')?:'show';
$sh=fn($r)=>mb_substr(preg_replace('/1\d{10}/','手机',json_encode($r,JSON_UNESCAPED_UNICODE)),0,700);
if($step==='build'){
 if(empty($st['sys'])){ // 源系统：平台企业里建一个带一张表单的小系统
  $st['sys']=$sid=idof(t($P,'POST','system-apps',['name'=>'靶场打包源系统','description'=>'给安装包用'],'源系统')??[]);
  $st['col']=$col=idof(t($P,'POST',"system-apps/$sid/columns",['node_type'=>'flow_form','name'=>'台账'],'栏目')??[]);
  $fs=[['id'=>'f1','code'=>'item','type'=>'input','label'=>'物品','props'=>(object)[]],['id'=>'f2','code'=>'qty','type'=>'input_number','label'=>'数量','props'=>(object)[]]];
  $st['def']=$def=idof(t($P,'POST','forms/designer/definitions',['system_id'=>$sid,'column_id'=>$col,'schema'=>['formSchema'=>['title'=>'台账','labelWidth'=>100],'fieldSchema'=>$fs,'runtimeState'=>(object)[]]],'表单')??[]);
  save('pkg',$st); }
 if(empty($st['pub'])||empty($st['flow'])){ $sid=$st['sys']; $col=$st['col']; $def=$st['def'];
  // 流程表单必须有启用的审批流，否则机审 G1 会拦（FLOW_FORM_WITHOUT_FLOW）。审批人就是平台超管自己
  if(empty($st['flow'])){ $me=api($P,'GET','auth/me'); $me=$me['data']??$me; $uid=(int)($me['user']['id']??$me['id']??$me['user_id']??0); echo "审批人 $uid\n"; $st['uid']=$uid;
   $r=t($P,'POST','approval-flows',['system_id'=>$sid,'column_id'=>$col,'flow'=>['nodes'=>[['id'=>'start','type'=>'start','name'=>'开始'],['id'=>'n1','type'=>'approval','name'=>'复核','approver'=>['mode'=>'member','members'=>[['user_id'=>$uid,'iam_user_id'=>$uid,'name'=>'平台']]]],['id'=>'end','type'=>'end','name'=>'结束']]]],'审批流'); if($r!==null){ $st['flow']=idof($r); t($P,'POST',"approval-flows/{$st['flow']}/enable",['system_id'=>$sid,'column_id'=>$col],'启用审批流'); save('pkg',$st); } }
  if(t($P,'PUT',"system-apps/$sid/columns/$col/publish",['definition_id'=>$def,'scopes'=>[['name'=>'全部数据','data_scope'=>'manage_all','member_scope'=>'all']]],'发布表单')!==null){ t($P,'POST','forms/instances',['definition_id'=>$def,'submit_mode'=>'submit','root_values'=>['f1'=>'样例物品','f2'=>3],'system_id'=>$sid,'column_id'=>$col],'样例数据'); $st['pub']=1; save('pkg',$st); } }
 $r=t($P,'POST',"market/admin/listing/products/$PID/build",['version'=>getenv('VER')?:'1.1.0','system_id'=>$st['sys'],'changelog'=>'靶场真包','roles'=>[['key'=>'reviewer','name'=>'复核人','members'=>[$st['uid']??1]]]],'打包'); echo $sh($r),"\n"; if($r){ $st['build']=$r['build_id']??$r['id']??null; $st['version_id']=$r['version_id']??null; save('pkg',$st); }
}
if($step==='submit'){ // 提审要 3~10 张截图：先用平台商品编辑接口补上（假图地址，只为过资料检查）
 t($P,'PUT',"market/admin/products/$PID",['media'=>array_map(fn($i)=>['type'=>'image','url'=>"https://range.invalid/shot$i.png"],[1,2,3])],'补截图');
 $r=t($P,'POST',"market/admin/listing/products/$PID/submit",array_filter(['version_id'=>$st['version_id']??null]),'提审'); echo $sh($r),"\n"; if($r){ $st['review']=$r['review_id']??$r['id']??null; save('pkg',$st); } }
if($step==='approve'){ $r=t(getenv('WHO')?:'plat_super2','POST',"market/admin/reviews/{$st['review']}/approve",['note'=>'靶场审核通过'],'审核通过'); echo $sh($r),"\n"; }
if($step==='install'){ // 已经有授权的企业（种子里甲、乙都有商品 1 的授权）：从授权直接装成一个新系统
 $me=getenv('BUYER')?:'a_super'; $lic=(int)(getenv('LIC')?:1);
 $r=t($me,'POST',"market/licenses/$lic/install",['target'=>['kind'=>'new_system'],'name'=>'靶场装的进销存'],'从授权安装'); echo $sh($r),"\n";
 $iid=$r['installation_id']??$r['installations'][0]['installation_id']??null; $tid=$r['task_id']??$r['tasks'][0]['task_id']??null;
 for($i=0;$i<30;$i++){ sleep(5); $t=q('installer','select id,status from installer_tasks where kind="install" order by id desc limit 1')[0]??null; if($t&&in_array($t['status'],['SUCCEEDED','FAILED','COMPENSATED','COMPENSATE_INCOMPLETE'],true)) break; }
 foreach(q('installer','select id,kind,status,company_id,left(error,200) err,left(result,500) res from installer_tasks where kind="install" order by id desc limit 1') as $b) echo '安装任务 ',$sh($b),"\n";
 $r=t($me,'GET','market/my/installations',null,'我的安装'); echo $sh($r),"\n";
}
if($step==='buy'){ // 买家（默认甲企业超管）买商品 1，用钱包余额付，下单时选马上安装；等安装结果
 $me=getenv('BUYER')?:'a_super'; if(($nc=getenv('NEWCO'))&&!getenv('NOTOPUP')){ $bc=(int)explode(':',$nc)[0]; $r=t('plat_super','POST','billing/admin/wallet-adjustments',['company_id'=>$bc,'amount_cents'=>1000000,'direction'=>'INCREASE','account'=>'CASH','reason'=>'靶场买家入账'],'申请入账'); t('plat_super2','POST','billing/admin/wallet-adjustments/'.idof($r??[]).'/approve',['reason'=>'同意'],'第二人批准'); } $sku=(int)val('market','select id from mkt_skus where product_id=? order by id limit 1',[$PID]);
 $r=t($me,'POST','market/checkout',['items'=>[['sku_id'=>$sku,'qty'=>1]]],'确认订单'); $r=t($me,'POST','market/orders',['submit_token'=>$r['submit_token']??'x','install_now'=>true],'下单'); $no=$r['order_no']??$r['no']??'X'; $st['order']=$no; save('pkg',$st);
 $mp=t($me,'POST',"market/orders/$no/pay",(object)[],'市场付款'); $bn=''; array_walk_recursive($mp,function($v,$k)use(&$bn){ if($k==='billing_order_no'&&$v) $bn=$v; }); if($bn) t($me,'POST',"billing/orders/$bn/pay",(object)[],'余额付款');
 for($i=0;$i<24;$i++){ sleep(5); $r=api($me,'GET',"market/orders/$no"); $r=$r['data']??$r; if(in_array($r['status']??'',['DELIVERED','COMPLETED','PARTIAL','FAILED'],true)) break; }
 echo '订单 ',$no,' 状态 ',$r['status']??'?',' 行 ',json_encode(array_map(fn($l)=>[$l['status']??null,$l['product_type']??null,$l['version_id']??null],$r['lines']??[]),JSON_UNESCAPED_UNICODE),"\n";
 $r=t($me,'GET','market/my/installations',null,'我的安装'); echo $sh($r),"\n";
 foreach(q('installer','select id,kind,status,company_id,left(error,160) err,left(result,300) res from installer_tasks where kind in ("install","bundle_install") order by id desc limit 2') as $b) echo '安装任务 ',$sh($b),"\n";
}
// 每步后都打印状态
echo '状态 ',json_encode($st,JSON_UNESCAPED_UNICODE),"\n";
foreach(q('market','select id,status,package_sha256,signed_sha256,installer_build_id,error from mkl_builds where product_id=? order by id desc limit 2',[$PID]) as $b) echo '打包 ',$sh($b),"\n";
foreach(q('market','select id,version,review_status,package_sha256,signed_at from mkt_product_versions where product_id=? order by id desc limit 2',[$PID]) as $b) echo '版本 ',$sh($b),"\n";
foreach(q('market','select id,version_id,status,stage from mkl_reviews where product_id=? order by id desc limit 2',[$PID]) as $b) echo '审核 ',$sh($b),"\n";
foreach(q('installer','select id,kind,status,company_id,left(error,160) err from installer_tasks order by id desc limit 4') as $b) echo '任务 ',$sh($b),"\n";
