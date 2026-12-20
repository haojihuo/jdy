<?php require __DIR__.'/lib.php'; // 下单付款 → 安装（角色指定到人）→ 加系统成员 → 写 inst-<slug>.json
const A=2101; $C=21; foreach(array_slice($argv,1) as $slug){ try{ $code='com.platform.'.$slug; $pid=(int)val('market','select id from mkt_products where code=?',[$code]); $sku=(int)val('market','select id from mkt_skus where product_id=?',[$pid]); echo "== $slug\n";
 $d=json_decode(file_get_contents(W."/drafts/systems/$slug.json"),true);
 $lic=val('market',"select id from lic_licenses where company_id=? and product_id=? and state='ACTIVE' order by id desc limit 1",[$C,$pid]);
 if(!$lic){ $qq=ok(A,'POST','market/checkout',['items'=>[['sku_id'=>$sku,'quantity'=>1]],'install_target'=>['kind'=>'new_system']],'算价'); $o=ok(A,'POST','market/orders',['submit_token'=>$qq['submit_token'],'install_now'=>true],'下单'); $bo=$o['billing_order_no']??$o['cashier']['billing_order_no']??$o['cashier']['order_no']??null; echo "下单 ",cut($o,300),"\n";
  if($bo){ $r=gw(A,'POST',"billing/orders/$bo/pay",['method'=>'BALANCE','use_gift'=>false],$c); echo "付款 $c ",cut($r,160),"\n"; }
  $lic=wait(fn()=>val('market',"select id from lic_licenses where company_id=? and product_id=? and state='ACTIVE' order by id desc limit 1",[$C,$pid]),60); }
 echo "license $lic\n"; if(!$lic) continue;
 $b=[]; foreach($d['roles'] as $i=>$r) $b[$r['key']]=[['id'=>[32,33][$i],'name'=>['李仓管','王财务'][$i]]];
 $body=['target'=>['kind'=>'new_system'],'name'=>$d['system'],'bindings'=>$b]; $pre=gw(A,'POST',"market/licenses/$lic/precheck",$body,$c); echo "预检 $c ",cut($pre['data']??$pre,400),"\n";
 $t=ok(A,'POST',"market/licenses/$lic/install",$body,'安装'); $t0=time(); $x=wait(fn()=>($y=gw(A,'GET','market/tasks/'.$t['task_id'])['data']??[])&&!in_array(strtoupper($y['status']??''),['PENDING','RUNNING','QUEUED'])?$y:null,240);
 echo "安装 ",$x['status']??'超时',' ',time()-$t0,"s ",cut($x['error']??'',500),' 待办 ',cut($x['result']['todo']??[],300),"\n"; $sys=(int)($x['result']['system_ids'][0]??0); if(!$sys){ echo cut($x,900),"\n"; continue; }
 $cur=array_map('intval',array_column(q('c_21','select iam_user_id from sys_app_access_member where system_app_id=? and status=1',[$sys]),'iam_user_id')); echo "装完的系统成员 ",json_encode($cur),"\n";
 ok(A,'PUT',"system-apps/$sys/access-members",['iam_user_ids'=>array_values(array_unique(array_merge($cur,[31,32,33,34,35])))],'加系统成员');
 file_put_contents(W."/run/inst-$slug.json",json_encode(['system_id'=>$sys,'license'=>$lic,'installation_id'=>$x['result']['installation_id']??null])); echo "system $sys 菜单 ",implode(' / ',array_column(q('c_21','select name from system_columns where system_app_id=? and deleted_at is null order by parent_id,sort_no',[$sys]),'name')),"\n";
}catch(Throwable $e){ echo 'ERR ',$e->getMessage(),"\n"; } }
