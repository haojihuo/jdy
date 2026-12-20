<?php
const W='/srv/jdy-work/C2'; $TK=json_decode(file_get_contents(W.'/run/tokens.json'),true);
function gw($u,$m,$p,$b=null,&$code=null){global $TK;$c=curl_init('http://127.0.0.1:21601/api/v1/'.ltrim($p,'/'));
 curl_setopt_array($c,[CURLOPT_CUSTOMREQUEST=>$m,CURLOPT_RETURNTRANSFER=>1,CURLOPT_TIMEOUT=>180,CURLOPT_HTTPHEADER=>['Accept: application/json','Content-Type: application/json','Authorization: Bearer '.$TK[$u]]]);
 if($b!==null)curl_setopt($c,CURLOPT_POSTFIELDS,json_encode($b,JSON_UNESCAPED_UNICODE)); $r=curl_exec($c); $code=curl_getinfo($c,CURLINFO_RESPONSE_CODE); $j=json_decode((string)$r,true); return is_array($j)?$j:['_raw'=>mb_substr((string)$r,0,600)];}
function ok($u,$m,$p,$b=null,$what=''){ $r=gw($u,$m,$p,$b,$c); if($c<200||$c>=300){ echo "FAIL [$c] $what $m $p ",cut($r,900),"\n"; throw new Exception("$what $c"); } return $r['data']??$r; }
function cut($x,$n=500){return mb_substr(is_string($x)?$x:json_encode($x,JSON_UNESCAPED_UNICODE),0,$n);}
function db($s){static $d=[];if(!isset($d[$s])){$e=parse_ini_file(W.'/run/db.env');$d[$s]=new PDO("mysql:host=127.0.0.1;charset=utf8mb4;dbname=wrap_C2_$s",$e['DB_USERNAME'],$e['DB_PASSWORD'],[PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);}return $d[$s];}
function q($s,$sql,$a=[]){$t=db($s)->prepare($sql);$t->execute($a);return $t->columnCount()?$t->fetchAll():[];}
function one($s,$sql,$a=[]){return q($s,$sql,$a)[0]??null;}
function val($s,$sql,$a=[]){$r=one($s,$sql,$a);return $r?reset($r):null;}
function wait($f,$sec=180){$t=time();while(time()-$t<$sec){$r=$f();if($r)return $r;usleep(700000);}return null;}
function laravel($svc){$root=W.'/'.$svc;require $root.'/vendor/autoload.php';$a=require $root.'/bootstrap/app.php';$a->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();return $a;}
// 提审 → 机审 + 试装 → 第二人批 → 签名 → 上架（submit 用 1 号，批用 2 号）
function release($pid,$vid,$onsale=true){
 ok(1,'POST',"market/admin/listing/products/$pid/submit",['version_id'=>$vid],'提审');
 $rv=wait(fn()=>($x=one('market','select id,status,reason from mkl_reviews where version_id=? order by id desc limit 1',[$vid]))&&in_array($x['status'],['MANUAL','REJECTED','RELEASED'])?$x:null,400);
 if(!$rv||$rv['status']!=='MANUAL'){ echo "机审/试装没过: ",json_encode($rv??one('market','select id,status,reason from mkl_reviews where version_id=? order by id desc limit 1',[$vid]),JSON_UNESCAPED_UNICODE),"\n"; return false; }
 echo "机审+试装通过，等人审\n"; $r=gw(1,'POST',"market/admin/reviews/{$rv['id']}/approve",['note'=>'c2'],$c); echo "提审人自己批 → $c ",cut($r['message']??$r,80),"\n";
 $r=gw(2,'POST',"market/admin/reviews/{$rv['id']}/approve",['note'=>'c2'],$c); if($c!==200){echo "第二人批 → $c ",cut($r),"\n";return false;}
 $s=wait(fn()=>($x=val('market','select review_status from mkt_product_versions where id=?',[$vid]))==='RELEASED'?$x:null,120); if(!$s){echo "没签出来 ",val('market','select review_status from mkt_product_versions where id=?',[$vid]),"\n";return false;}
 if($onsale&&val('market','select status from mkt_products where id=?',[$pid])!=='ON_SALE'){ $r=gw(1,'POST',"market/admin/products/$pid/status",['to'=>'ON_SALE','reason'=>'c2 隔离测试'],$c); if($c!==200){echo "上架 $c ",cut($r),"\n";return false;} }
 echo "已签名上架（隔离环境）\n"; return true; }
