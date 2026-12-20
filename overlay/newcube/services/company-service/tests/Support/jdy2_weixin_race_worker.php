<?php

/*
 * jdy2 overlay 新增文件：Jdy2WeixinBindRaceTest 的配角，一个文件两种用法。
 *  - php -S 的路由脚本：假微信。每个请求记一行到 WX_LOG，再慢 150 毫秒，好让并发请求真的撞在一起。
 *  - 命令行：一个独立进程发一个请求。参数是一段 JSON（见测试里的 race()），结果打印成 JSON。
 */

use App\Domain\Weixin\WeixinAccessService;
use Illuminate\Http\Request;

if (PHP_SAPI === 'cli-server') {
    $path = (string) parse_url((string) $_SERVER['REQUEST_URI'], PHP_URL_PATH);
    file_put_contents((string) getenv('WX_LOG'), $path."\n", FILE_APPEND | LOCK_EX);
    usleep(150_000);
    header('Content-Type: application/json');
    echo json_encode(match (true) {
        str_ends_with($path, '/stable_token') => ['access_token' => 'AT', 'expires_in' => 7200],
        str_ends_with($path, '/get_current_selfmenu_info') => ['is_menu_open' => 0, 'selfmenu_info' => ['button' => []]],
        str_ends_with($path, '/sns/oauth2/access_token') => ['access_token' => 'U', 'openid' => 'O'],
        default => ['errcode' => 0, 'errmsg' => 'ok'],
    });

    return;
}

$job = json_decode((string) $argv[1], true, 512, JSON_THROW_ON_ERROR);
require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config([
    'database.default' => 'sqlite', 'database.connections.sqlite.database' => $job['dir'].'/race.sqlite', 'database.connections.sqlite.busy_timeout' => 10000,
    'cache.default' => 'file', 'cache.stores.file.path' => $job['dir'].'/cache', 'cache.stores.file.lock_path' => $job['dir'].'/cache',
    'weixin.api_base_url' => $job['wx'], 'weixin.domain_verify_base_url' => 'https://site.test', 'jdy2_weixin.lock_wait' => 20, 'jdy2.internal_token_enforce' => false,
]);
Illuminate\Support\Facades\DB::purge('sqlite');
Illuminate\Support\Facades\Cache::forgetDriver('file');
$app->instance(WeixinAccessService::class, new class extends WeixinAccessService
{
    public function __construct() {}

    public function canEdit(int $companyId, int $userId): bool
    {
        return true;
    }
});
while (microtime(true) < $job['at']) {
    usleep(500);
}
if (isset($job['token_for'])) {
    echo json_encode(['status' => 200, 'body' => app(App\Domain\Weixin\WeixinOfficialAccountClient::class)->getAccessToken((int) $job['token_for'])]);

    return;
}
$r = Request::create($job['path'], 'POST', [], [], [], [
    'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_COMPANY_ID' => (string) $job['cid'], 'HTTP_X_USER_ID' => '7',
], json_encode($job['body']));
$res = $kernel->handle($r);
echo json_encode(['status' => $res->getStatusCode(), 'body' => json_decode((string) $res->getContent(), true)]);
