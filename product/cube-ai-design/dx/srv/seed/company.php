<?php
$R=getenv('R'); $W="/srv/jdy-work/$R"; $root="$W/app/newcube/services/company-service"; require "$root/vendor/autoload.php"; $app=require "$root/bootstrap/app.php"; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\DB; use App\Services\Tenant\TenantConnectionManager as M; $U=require __DIR__.'/people.php'; $n=now(); $e=parse_ini_file("$W/run/db.env");
$nc=getenv('NEWCO')?explode(':',getenv('NEWCO')):null; foreach($nc?[(int)$nc[0]=>strtoupper($nc[1]).'（复测自建）']:[1=>'平台运营中心',11=>'甲企业（靶场）',12=>'乙企业（靶场）',21=>'丙服务商（靶场）'] as $c=>$name){ if(App\Models\Company::find($c)) continue;
 App\Models\Company::query()->forceCreate(['id'=>$c,'name'=>$name,'code'=>"rg$c",'status'=>'active','provision_status'=>'ready']);
 DB::table('company_subscriptions')->insert(['company_id'=>$c,'plan_id'=>5,'is_current'=>1,'status'=>'active','started_at'=>now()->subDay(),'created_at'=>$n,'updated_at'=>$n]);
 $app->make(App\Services\Tenant\TenantMysqlMigrationService::class)->ensureSchema($c); $t=DB::connection(M::MYSQL_CONNECTION);
 foreach([[1,null,$name,'/1/',0],[2,1,'业务部','/1/2/',1],[3,1,'仓储部','/1/3/',1]] as [$i,$pa,$dn,$path,$dep]) $t->table('org_dept')->updateOrInsert(['id'=>$i],['company_id'=>$c,'parent_id'=>$pa,'name'=>$dn,'path'=>$path,'depth'=>$dep,'status'=>1,'created_at'=>$n,'updated_at'=>$n]);
 foreach($U as $id=>$u) if($u['c']===$c){ $d=$id%2?2:3; $t->table('iam_user')->insert(['id'=>$id,'company_id'=>$c,'user_id'=>$id,'display_name'=>$u['n'],'primary_dept_id'=>$d,'permission_level'=>$u['l'],'employment_status'=>1,'created_at'=>$n,'updated_at'=>$n]);
  $r=['iam_user_id'=>$id,'dept_id'=>$d,'is_primary'=>1,'is_dept_head'=>$id%100===2?1:0,'created_at'=>$n,'updated_at'=>$n]; if(Illuminate\Support\Facades\Schema::connection(M::MYSQL_CONNECTION)->hasColumn('org_user_dept','company_id')) $r['company_id']=$c; $t->table('org_user_dept')->insert($r); }
 echo "企业 $c 就绪\n"; }
