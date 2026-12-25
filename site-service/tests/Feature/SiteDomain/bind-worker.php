<?php

// 并发测试的子进程：在 CdnLock 里把一张证书并进网站。参数：证书登记行 id
require __DIR__.'/../../../vendor/autoload.php';
$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['site_domain.cdn_test_base' => getenv('STUB_BASE')]);

use App\SiteDomain\Cdn\Cdn007Client;
use App\SiteDomain\Cdn\Cdn007Driver;
use App\SiteDomain\Cdn\CdnLock;
use App\SiteDomain\Models\CdnResource;

$drv = new Cdn007Driver(new Cdn007Client('AKIDSTUB12345678', 'SECRETSTUB1234567890abcdef'));
$bind = static fn () => $drv->bindCert(CdnResource::query()->where('kind', 'server')->firstOrFail(), CdnResource::query()->findOrFail((int) $argv[1]));
CdnLock::run('cdn007', 'shared', $bind);
echo 'done';
