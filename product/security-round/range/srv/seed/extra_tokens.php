<?php
// 给用产品接口加进平台企业的测试账号设一个靶场密码、发登录口令，合并进 run/tokens.json、passwords.json。用法：R=RG php extra_tokens.php（读 run/tmp-newusers.json：{"账号名": 用户编号}）
$R=getenv('R'); $W="/srv/jdy-work/$R"; $root="$W/app/newcube/services/users-service"; require "$root/vendor/autoload.php"; $app=require "$root/bootstrap/app.php"; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); umask(0077);
$N=json_decode(file_get_contents("$W/run/tmp-newusers.json"),true); $pf="$W/run/passwords.json"; $tf="$W/run/tokens.json"; $pw=json_decode(file_get_contents($pf),true); $tk=json_decode(file_get_contents($tf),true);
foreach($N as $k=>$id){ $u=App\Models\User::find($id); if(!$u){ echo "$k 没有用户 $id\n"; continue; } $pw[$id]??='Rg'.bin2hex(random_bytes(6)).'7a';
 $u->forceFill(['password'=>Illuminate\Support\Facades\Hash::make($pw[$id]),'must_change_password'=>0])->save();
 $m=App\Models\UserCompany::query()->where('user_id',$id)->where('company_id',1)->first(); if(!$m){ echo "$k 不在平台企业\n"; continue; }
 $tk[$k]=$app->make(App\Domain\Auth\AuthService::class)->issueCompanySessionToken($u->refresh(),1,$m)['token']; echo "$k 用户 $id 口令已发\n"; }
file_put_contents($pf,json_encode($pw)); file_put_contents($tf,json_encode($tk));
