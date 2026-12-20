<?php
// 管理员权限组（系统 A 建好之后跑）。有维护权限的给全部权限点；没勾维护的：其余照给，只少 formDesignerMaintain
$R=getenv('R'); $W="/srv/jdy-work/$R"; $root="$W/app/newcube/services/company-service"; require "$root/vendor/autoload.php"; $app=require "$root/bootstrap/app.php"; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$p=$app->make(App\Domain\Menus\AdminPermService::class); $U=require __DIR__.'/people.php'; $A=json_decode(file_get_contents((getenv('NEWCO')?"$W/run/co/".explode(':',getenv('NEWCO'))[1]:"$W/run")."/ids.json"),true)['sysA']; $e=parse_ini_file("$W/run/db.env");
$h=new PDO("mysql:host=127.0.0.1;dbname=wrap_{$R}_newcube",$e['DB_USERNAME'],$e['DB_PASSWORD']); $keys=[]; foreach($h->query("select distinct perm_key,domain from platform_menu_template where perm_key is not null and perm_key<>''") as $r) $keys[$r['domain']?:'basic'][]=$r['perm_key'];
foreach($U as $id=>$u){ if($u['l']!=='admin') continue; $c=$u['c']; foreach($c===1?['basic','cloud']:['basic'] as $dom){ if(!($keys[$dom]??0)) continue; $g=$p->createGroup($c,$dom,$u['n'].'-'.$dom,1); $gid=(int)($g['id']??$g['group']['id']); $p->replaceMembers($c,$gid,[$id]);
 $p->replaceItems($c,$gid,array_map(fn($k)=>['perm_key'=>$k,'access_level'=>$k==='formDesignerMaintain'&&empty($u['m'])?'none':'edit'],$keys[$dom]));
 if($u['s']==='all') $p->replaceBuildScopes($c,$gid,'all'); elseif($u['s']==='A') $p->replaceBuildScopes($c,$gid,'custom',[['system_app_id'=>$A[$c]]]); } }
echo "权限组就绪：",json_encode(array_map('count',$keys)),"\n";
