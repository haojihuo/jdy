<?php // 现场给测试企业 24 的超管（用户 53）签一个会话凭证，写到 DV 的 run/dev-smoke.tk（只 nobody 可读），不输出
$root="/opt/jdy2/newcube/services/users-service"; require "$root/vendor/autoload.php"; $app=require "$root/bootstrap/app.php"; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$u=App\Models\User::findOrFail(53); $m=App\Models\UserCompany::where("user_id",53)->where("company_id",24)->firstOrFail(); umask(0077);
$f="/srv/jdy-work/DV/run/dev-smoke.tk"; file_put_contents($f,$app->make(App\Domain\Auth\AuthService::class)->issueCompanySessionToken($u,24,$m)["token"]); chown($f,"nobody"); echo "已签\n";
