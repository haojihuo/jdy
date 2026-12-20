<?php
// 月付企业：先入账 5 万元（两名平台超管各点一次），自己下单买月付基础版，之后真走一次续费、一次升级报价（不付款，留给复测人员）
require __DIR__.'/lib.php'; [$c,$k]=explode(':',getenv('NEWCO')); $c=(int)$c; $su=$k.'_super';
$r=t('plat_super','POST','billing/admin/wallet-adjustments',['company_id'=>$c,'amount_cents'=>5000000,'direction'=>'INCREASE','account'=>'CASH','reason'=>'靶场入账'],'申请入账'); t('plat_super2','POST','billing/admin/wallet-adjustments/'.idof($r??[]).'/approve',['reason'=>'同意入账'],'第二人批准');
$buy=function($type,$sku,$cy,$pay=true)use($su){ $r=t($su,'POST','billing/quote',['type'=>$type,'sku_code'=>$sku,'cycle'=>$cy,'qty'=>1],"$type $sku 报价"); if(!$r||!$pay) return $r; $r=t($su,'POST','billing/orders',['quote_id'=>$r['quote_id']??''],'下单'); return t($su,'POST','billing/orders/'.($r['order_no']??'X').'/pay',(object)[],'付款'); };
// newco 默认给的是平台手工开通的旗舰版，先收回成没有套餐，再自己买
foreach(['subscriptions','subscription_periods'] as $t) q('billing',"delete from $t where company_id=?",[$c]); exec('cd '.W.'/app/billing-service && php artisan cache:clear 2>&1');
$buy('NEW','BASIC_MONTH','MONTH'); $buy('RENEW','BASIC_MONTH','MONTH'); $buy('UPGRADE','PRO_MONTH','MONTH',false);
$r=t($su,'GET','companies/me/subscription',null,'现在的套餐'); echo json_encode(['套餐'=>$r['edition_code']??$r['edition']['code']??null,'到期'=>$r['expires_at']??null,'钱包'=>array_intersect_key(t($su,'GET','billing/wallet',null,'钱包')??[],['cash_cents'=>1,'balance_cents'=>1,'available_cents'=>1])],JSON_UNESCAPED_UNICODE),"\n失败 ",count($FAIL),"\n";
