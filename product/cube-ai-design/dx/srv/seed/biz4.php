<?php
// 第四段（填充之后）：把扫描会用到、合成行又不合理的对象改成真的：二维码、AI 托管系统、资料库会话归平台超管、建表
require __DIR__.'/lib.php'; $o=$IDS['obj'];
$qr=function($w,$m,$p,$b=null)use($C,$TK){ $r=http($m,"http://127.0.0.1:{$C['front']}/qr/api/v1/$p",$b,['Authorization: Bearer '.$TK[$w]],$c); echo $c<300?'好  ':'败  ',"[$c] 二维码 $w $m $p ",$c<300?'':mb_substr(json_encode($r,JSON_UNESCAPED_UNICODE),0,160),"\n"; return $r; };
foreach(['a'=>11,'b'=>12] as $k=>$c){ $x=$o[$k]; $su=$k.'_super'; $base=['systemId'=>(string)$x['sysA'],'systemName'=>'A','formId'=>(string)$x['col_form_A'],'formName'=>'台账','expiryPolicy'=>'permanent'];
 $r=$qr($su,'POST','qr-configs',['name'=>"入口码-$k",'generationMode'=>'entry','purpose'=>'view_list']+$base); $x['qr']=$r['id']??0; $r=$qr($su,'POST','qr-configs',['name'=>"字段码-$k",'generationMode'=>'field','purpose'=>'view','sourceFieldId'=>'f3','sourceFieldName'=>'名称','sourceFieldCode'=>'f3','displayFields'=>[['label'=>'说明','type'=>'field_name','sourceFieldId'=>'f2','sourceFieldName'=>'说明']]]+$base); $x['qr_field']=$r['id']??0;
 if($x['qr_field']&&!empty($x['mongo_form_A'][0])){ $r=$qr($su,'POST',"qr-configs/{$x['qr_field']}/field-codes/issue",['recordId'=>$x['mongo_form_A'][0]]); $x['qr_code']=$r['shortCode']??''; }
 q('newcube_ai','update ai_gen_sessions set target_system_app_id=? where company_id=?',[$x['sysA'],$c]); $o[$k]=$x; } save('obj',$o);
foreach(['ai_gen_blueprints','ai_gen_messages'] as $t) q('newcube_ai',"update $t set stage='outline' where stage like '机密标记%'");
foreach(db('newcube_ai')->query("select table_name from information_schema.columns where table_schema='".PX."newcube_ai' and table_name like 'ai\\_guide\\_%' and column_name='company_id'")->fetchAll(PDO::FETCH_COLUMN) as $t) try{ q('newcube_ai',"update $t set company_id=1 where id=1"); q('newcube_ai',"update $t set user_id=1 where id=1"); }catch(Throwable $e){}
// 行业表不是迁移建的（正式站是另外导入的），按代码用到的列补一张
db('newcube_company')->exec("create table if not exists industry(id int primary key auto_increment,subid int default 0,title varchar(100),orderby int default 0,isdel tinyint default 0)"); if(!q('newcube_company','select id from industry limit 1')) q('newcube_company',"insert into industry(subid,title) values(0,'制造业'),(1,'机械')");
echo '失败 ',count($FAIL),"\n";

// 有官网素材包的两件商品上架，市场的公开页面才查得到
$S0=db('market'); $S0->exec("update mkt_products set status='ON_SALE' where id in (select product_id from mks_site_packages)");
