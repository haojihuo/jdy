<?php
// 启动闸：任何一条不过就退出 1，stack.py 不会起任何服务。
// ① MySQL 账号只准碰 wrap_<靶场>_*：逐个线上库实测，必须被拒；没有全局权限；连接数上限 ≤ 40
// ② 各服务配置（已合并默认值的 bootstrap/cache/config.php）、crontab / 二维码 / nginx / fpm 配置里没有线上库名、线上端口、/opt/jdy2、正式站域名
$R=getenv('R'); $D="/srv/jdy-work/$R"; $P="wrap_{$R}_"; $bad=[]; mysqli_report(MYSQLI_REPORT_OFF);
$e=parse_ini_file("$D/run/db.env"); $h=@new mysqli('127.0.0.1',$e['DB_USERNAME'],$e['DB_PASSWORD']);
if($h->connect_errno){ echo "闸：测试账号连不上库 $h->connect_error\n"; exit(1); }
$g=array_map('current',$h->query('SHOW GRANTS')->fetch_all());
foreach($g as $x){ if(preg_match('/^GRANT USAGE ON \*\.\* TO/',$x)) continue; if(!str_starts_with($x,'GRANT ALL PRIVILEGES ON `wrap\_'.$R.'\_%`.*')) $bad[]='账号多了权限：'.preg_replace('/ TO .*/','',$x); }
$vis=array_map('current',$h->query('SHOW DATABASES')->fetch_all());
foreach($vis as $d) if(!str_starts_with($d,$P)&&!in_array($d,['information_schema','performance_schema'],true)) $bad[]="账号看得见别的库：$d";
$n=0; foreach(['jdy2_newcube','jdy2_newcube_users','jdy2_newcube_company','jdy2_newcube_forms','jdy2_newcube_oss','jdy2_billing','jdy2_market','jdy2_partner','jdy2_company_1','jdy2_crontab','jdy2_qrstudio','jdy2_log','mysql'] as $d){
 if(@$h->select_db($d)) $bad[]="账号进得了线上库 $d"; elseif($h->errno!==1044) $bad[]="访问 $d 的报错不是「拒绝」：$h->errno"; else $n++; }
$mx=$h->query('SELECT @@max_user_connections')->fetch_row()[0]; if((int)$mx<1||(int)$mx>40) $bad[]="连接数上限是 $mx";
$base=$R==='RG'?26000:26000+1000*(int)substr($R,2);
$live='~(?<![A-Za-z0-9_])jdy2_(newcube|company|billing|market|partner|log|custops|ops|survey|page|site|docgen|weboffice|bridge|installer|crontab|qrstudio|zhenyin|users|forms)(_[a-z0-9]*)*(?=[\'"`/?;:\s]|$)|(127\.0\.0\.1|localhost|\[::1\]):(808[012]|51[0-9]{2}|92[0-9]{2}|9301|27017|1883|5432)(?![0-9])|/opt/jdy2|/run/php-fpm/|/etc/nginx/conf\.d|jdyclouds\.com|diandianjfb\.cn~';
$scan=function(string $label,string $txt) use(&$bad,$live){ if(preg_match('~^run/(ngx|fpm)~',$label)) $live='~'.substr($live,strpos($live,'|(127')+1); if(str_starts_with($label,'app/crontab/')) $live=str_replace('jdy2_(newcube|company|billing|market|partner|log|custops|ops|survey|page|site|docgen|weboffice|bridge|installer|crontab|','jdy2_(newcube|company|crontab|',$live); foreach(explode("\n",$txt) as $i=>$l){ $t=ltrim($l); if($t===''||$t[0]==='#'||str_starts_with($t,'//')||str_starts_with($t,'*')) continue; if(preg_match($live,$l,$m)) $bad[]="$label 第 ".($i+1)." 行有「$m[0]」".(preg_match("/'([a-zA-Z0-9_]+)' =>/",$l,$k)?"（键 $k[1]）":''); } };
// nginx / fpm 里没有库名，只查端口、路径、域名（站点名 jdy2_xxx_fpm 不是库）
// 消息中心代码里 jdy2_billing_xxx / jdy2_market_xxx 是函数名不是库；它只会连 jdy2_crontab 和 jdy2_company_*
$ok=0; foreach(file("$D/run/services") as $l){ [$s,$p,$dir]=explode(' ',trim($l)); $f="$D/run/cfg/$s.php"; if(!is_file($f)){ $bad[]="$s 没有合并后的配置"; continue; }
 $c=require $f; $x=[]; array_walk_recursive($c,function($v,$k)use(&$x){ if(is_string($v)) $x[]="'$k' => '$v'"; }); $scan("$s 配置",implode("\n",$x));
 foreach($c['database']['connections']??[] as $cn=>$q) if(($q['driver']??'')==='mysql'){ if(($q['database']??'')!==''&&$q['database']!=='information_schema'&&!str_starts_with((string)$q['database'],$P)) $bad[]="$s 连接 $cn 的库名是 {$q['database']}"; if(($q['username']??'')!==$e['DB_USERNAME']&&($q['username']??'')!=='') $bad[]="$s 连接 $cn 的账号不是靶场账号"; }
 elseif(($q['driver']??'')==='mongodb'){ $u=json_encode($q,JSON_UNESCAPED_SLASHES); if(!str_contains($u,':'.($base+17).'/')&&!str_contains($u,'"port":'.($base+17))&&!str_contains($u,'"port":"'.($base+17).'"')) $bad[]="$s 的 Mongo 连接 $cn 不是靶场端口"; if(($q['database']??'')!==''&&!str_starts_with((string)$q['database'],$P)) $bad[]="$s 的 Mongo 库名是 {$q['database']}"; }
 $ok++; }
foreach(array_merge(glob("$D/run/ngx/*"),["$D/run/fpm.conf"],glob("$D/app/crontab/configs/*.php"),glob("$D/app/crontab/mqtt/config.php"),glob("$D/app/crontab/apps/unit/models/*.php"),glob("$D/app/crontab/apps/unit/controllers/*.php"),glob("$D/app/qrstudio/conf/*"),glob("$D/app/jianji/.env")) as $f) if(is_file($f)) $scan(str_replace("$D/",'',$f),file_get_contents($f));
// 代码里的默认值（没走配置的写死地址）
exec("cd ".escapeshellarg("$D/app")." && grep -rnE '(127\\.0\\.0\\.1|localhost):(808[12]|92[0-9][0-9]|27017)([^0-9]|$)|/opt/jdy2/' --include='*.php' --exclude-dir=vendor --exclude-dir=node_modules --exclude-dir=tests --exclude-dir=storage --exclude-dir=cache --exclude-dir=server newcube *-service packages crontab 2>/dev/null | head -20",$o); foreach($o as $x) if(!preg_match('~^[^:]+:\d+:\s*(//|\*|#|/\*)~',$x)) $bad[]='代码写死：'.mb_substr($x,0,160);
if($bad){ echo "闸：不放行，",count($bad)," 处：\n  ",implode("\n  ",array_slice($bad,0,60)),"\n"; exit(1); }
echo "闸：放行（线上库 $n 个都被拒绝；连接数上限 {$mx}；$ok 个服务的配置和 nginx / fpm / 消息中心 / 二维码配置都没有线上库名、端口、路径）\n";
