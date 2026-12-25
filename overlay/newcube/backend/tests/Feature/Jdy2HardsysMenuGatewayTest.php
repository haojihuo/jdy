<?php

namespace Tests\Feature;

use App\Support\Jdy2\GatewayIdentity;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * 写死系统转发（overlay 新增文件）：没装写死系统时问菜单直接回空；连接最多等 2 秒，连上以后不受这 2 秒限制。
 * 用户、企业两个服务是假的响应；写死系统这一头是真连接：本机临时起的小服务、没人听的端口、连不上也不回话的端口。
 * 跑法：DB_CONNECTION=sqlite DB_DATABASE=:memory: php vendor/bin/phpunit --filter Jdy2HardsysMenuGatewayTest
 */
class Jdy2HardsysMenuGatewayTest extends TestCase
{
    private const EMPTY = ['items' => [], 'can_manage' => false];

    /** @var resource|null */
    private static $proc = null;

    private static int $up = 0;

    private static string $dir = '';

    /** @var list<resource> 连不上也不回话的端口：排队名额占满以后，系统会把新来的连接请求丢掉 */
    private array $hold = [];

    private int $toHardsys = 0;

    public function createApplication()
    {
        $app = require \Illuminate\Foundation\Application::inferBasePath().'/bootstrap/app.php';
        $app->make(\Illuminate\Contracts\Http\Kernel::class);
        $app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

        return $app;
    }

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::$dir = sys_get_temp_dir().'/hs'.bin2hex(random_bytes(4));
        mkdir(self::$dir);
        file_put_contents(self::$dir.'/r.php', <<<'R'
<?php
$p = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (str_contains($p, 'slow') || str_ends_with($p, '/uploads')) { sleep(4); }
if (str_ends_with($p, '/menu')) { header('Content-Type: application/json'); echo '{"items":[{"id":3,"name":"A"}],"can_manage":true}'; return; }
if (str_ends_with($p, '/deny')) { http_response_code(403); header('Content-Type: application/json'); echo '{"code":"X"}'; return; }
if (str_ends_with($p, '/export-slow')) { header('Content-Type: image/png'); header('Cache-Control: private, max-age=60'); echo str_repeat("\x89P\0", 50000); return; }
header('Content-Type: application/json');
echo json_encode(['m' => $_SERVER['REQUEST_METHOD'], 'u' => $_SERVER['REQUEST_URI'], 'len' => strlen(file_get_contents('php://input')), 'c' => $_SERVER['HTTP_X_COMPANY_ID'] ?? null, 'uid' => $_SERVER['HTTP_X_USER_ID'] ?? null]);
R);
        self::$up = self::freePort();
        self::$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:'.self::$up, self::$dir.'/r.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $x);
        for ($i = 0; $i < 100 && ! ($c = @fsockopen('127.0.0.1', self::$up)); $i++) {
            usleep(50000);
        }
        self::assertNotFalse($c, '小服务没起来');
        fclose($c);
    }

    public static function tearDownAfterClass(): void
    {
        proc_terminate(self::$proc);
        proc_close(self::$proc);
        unlink(self::$dir.'/r.php');
        rmdir(self::$dir);
        parent::tearDownAfterClass();
    }

    private static function freePort(): int
    {
        $s = stream_socket_server('tcp://127.0.0.1:0');
        $p = (int) substr(strrchr(stream_socket_get_name($s, false), ':'), 1);
        fclose($s);

        return $p;
    }

    /** 防火墙把请求丢掉时，来连的一方看到的就是这样：没人回话 */
    private function silentPort(): int
    {
        $s = stream_socket_server('tcp://127.0.0.1:0', $e, $m, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, stream_context_create(['socket' => ['backlog' => 0]]));
        $name = stream_socket_get_name($s, false);
        $this->hold[] = $s;
        for ($i = 0; $i < 6; $i++) {
            $this->hold[] = stream_socket_client('tcp://'.$name, $e, $m, 1, STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT);
        }
        usleep(100000);

        return (int) substr(strrchr($name, ':'), 1);
    }

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'tenant.enabled' => false, 'atomic.mode' => 'remote',
            'atomic.users_url' => 'http://users.stub', 'atomic.company_url' => 'http://company.stub', 'atomic.rules_url' => 'http://rules.stub',
            'jdy2_guard.me_cache_ttl' => 0, 'jdy2_guard.me_negative_ttl' => 0, 'jdy2_log.enabled' => false,
            'jdy2_ops.enforce' => 'off', 'jdy2_ops.stepup_enforce' => 'off',
        ]);
        $this->login();
    }

    protected function tearDown(): void
    {
        $this->hold = [];
        parent::tearDown();
    }

    private function login(int $status = 200): void
    {
        GatewayIdentity::flushMemo();
        Cache::flush();
        $this->toHardsys = 0;
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake(function (ClientRequest $r) use ($status) {
            $url = $r->url();
            if (str_starts_with($url, 'http://127.0.0.1:')) {
                $this->toHardsys++;

                return null; // 真的去连
            }
            if (str_contains($url, '/auth/me')) {
                return $status === 200
                    ? Http::response(['user_id' => 5, 'company_id' => 24, 'username' => 'u5', 'identity' => '企业超级管理员', 'company_status' => 'active'], 200)
                    : Http::response(['message' => '登录已过期'], $status);
            }
            if (str_contains($url, '/companies/me/subscription')) {
                return Http::response(['is_platform' => false, 'readonly' => false, 'status' => 'active'], 200);
            }

            return Http::response(['message' => 'unexpected'], 500);
        });
        $this->withHeader('Authorization', 'Bearer t');
    }

    private function hs(bool $menu, int $port): void
    {
        config(['atomic.hardsys_menu_inject' => $menu, 'atomic.hardsys_url' => 'http://127.0.0.1:'.$port, 'atomic.hardsys_bridge_token' => 'x']);
    }

    /** @return array{0: \Illuminate\Testing\TestResponse, 1: float} */
    private function timed(string $method, string $path, array $body = []): array
    {
        $t = microtime(true);
        $r = $this->json($method, '/api/v1/hardsys'.$path, $body);

        return [$r, microtime(true) - $t];
    }

    public function test_switch_off_menu_is_empty_at_once_and_never_connects(): void
    {
        foreach (['丢掉' => $this->silentPort(), '没人听' => self::freePort(), '通的' => self::$up] as $name => $port) {
            $this->hs(false, $port);
            foreach (['/menu', '/menu?x=1', '/menu/'] as $path) {
                [$r, $s] = $this->timed('GET', $path);
                $r->assertStatus(200)->assertExactJson(self::EMPTY);
                $this->assertLessThan(1, $s, $name);
            }
        }
        $this->assertSame(0, $this->toHardsys);
    }

    public function test_switch_on_menu_still_comes_from_hardsys(): void
    {
        $this->hs(true, self::$up);
        [$r] = $this->timed('GET', '/menu');
        $r->assertStatus(200)->assertExactJson(['items' => [['id' => 3, 'name' => 'A']], 'can_manage' => true]);
        $this->assertSame(1, $this->toHardsys);
    }

    public function test_switch_on_nobody_listening_fails_at_once(): void
    {
        $this->hs(true, self::freePort());
        [$r, $s] = $this->timed('GET', '/menu');
        $r->assertStatus(502)->assertJson(['code' => 'HS_CONSOLE_UNREACHABLE']);
        $this->assertLessThan(1, $s);
    }

    public function test_dropped_connection_gives_up_after_two_seconds(): void
    {
        $port = $this->silentPort();
        foreach ([[true, 'GET', '/menu'], [true, 'POST', '/uploads'], [false, 'GET', '/systems'], [false, 'PUT', '/plans/9']] as [$on, $method, $path]) {
            $this->hs($on, $port);
            [$r, $s] = $this->timed($method, $path);
            $r->assertStatus(502)->assertJson(['code' => 'HS_CONSOLE_UNREACHABLE']);
            $this->assertGreaterThan(1.8, $s, $path);
            $this->assertLessThan(4, $s, $path);
        }
    }

    public function test_long_work_after_connecting_is_not_cut(): void
    {
        foreach ([true, false] as $on) {
            $this->hs($on, self::$up);
            [$r, $s] = $this->timed('GET', '/systems/3/export-slow');
            $r->assertStatus(200)->assertHeader('Content-Type', 'image/png');
            $this->assertSame(str_repeat("\x89P\0", 50000), $r->getContent());
            $this->assertGreaterThan(3.9, $s);

            [$r, $s] = $this->timed('POST', '/systems/3/uploads', ['image' => str_repeat('a', 3_000_000)]);
            $r->assertStatus(200);
            $this->assertGreaterThan(3_000_000, $r->json('len'));
            $this->assertGreaterThan(3.9, $s);
        }
    }

    public function test_switch_off_other_paths_and_methods_still_go_through(): void
    {
        $this->hs(false, self::$up);
        foreach ([['GET', ''], ['GET', '/me'], ['GET', '/systems?page=2'], ['GET', '/systems/3/menus'], ['POST', '/menu-x'], ['PUT', '/plans/9'], ['PATCH', '/systems/3'], ['DELETE', '/systems/3']] as [$m, $p]) {
            [$r] = $this->timed($m, $p, $m === 'GET' ? [] : ['a' => 1]);
            $r->assertStatus(200)->assertJson(['m' => $m, 'u' => '/api/v1/hardsys'.$p, 'c' => '24', 'uid' => '5']);
        }
        $this->timed('GET', '/deny')[0]->assertStatus(403)->assertExactJson(['code' => 'X']);
    }

    public function test_not_logged_in_or_expired_is_still_401(): void
    {
        foreach ([true, false] as $on) {
            $this->login(401);
            $this->hs($on, self::$up);
            $this->timed('GET', '/menu')[0]->assertStatus(401);
            $this->login();
            $this->flushHeaders();
            $this->hs($on, self::$up);
            $this->timed('GET', '/menu')[0]->assertStatus(401);
            $this->assertSame(0, $this->toHardsys);
        }
    }
}
