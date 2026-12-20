<?php

namespace Tests\E2E;

use GuzzleHttp\Client;
use PDO;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * MD 端到端底座。**只在 stack/up.sh 起好的整套环境里跑**：环境变量 E2E_ENV_FILE 指向 <工作目录>/e2e.env（600，口令是本次现生成的随机值）。
 * 没有这个变量时全部 skip —— market 自己的 `vendor/bin/phpunit`（sqlite 内存库）照常全绿，不受影响。
 *
 * 用例只经 HTTP 驱动各服务（带部署时的那几把口令），定时任务用各服务自己的 artisan 命令现跑（等价于 cron 到点），
 * 「时间流逝」用改临时库里的到期时间模拟（不改代码时钟）。
 *
 * 跑法：bash tests/E2E/run.sh（建环境 → phpunit tests/E2E → 收尾删库）。
 */
abstract class E2ETestCase extends TestCase
{
    /** @var array<string, string> */
    protected static array $env = [];

    protected static ?Client $http = null;

    /** @var array<string, PDO> */
    private static array $pdo = [];

    protected function setUp(): void
    {
        parent::setUp();
        if (self::$env === []) {
            $f = (string) getenv('E2E_ENV_FILE');
            if ($f === '' || ! is_readable($f)) {
                $this->markTestSkipped('端到端用例只在 tests/E2E/run.sh 起的环境里跑（E2E_ENV_FILE 未设置）');
            }
            foreach (file($f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
                [$k, $v] = array_pad(explode('=', $line, 2), 2, '');
                self::$env[$k] = $v;
            }
            self::$http = new Client(['http_errors' => false, 'timeout' => 120, 'connect_timeout' => 5]);
        }
    }

    protected static function env(string $k): string
    {
        return self::$env[$k] ?? '';
    }

    /** @return array{0: int, 1: array<string, mixed>} [状态码, JSON] */
    protected function http(string $method, string $url, ?array $body = null, array $headers = []): array
    {
        $opt = ['headers' => $headers + ['Accept' => 'application/json']];
        if ($body !== null) {
            strtoupper($method) === 'GET' ? $opt['query'] = $body : $opt['json'] = $body;
        }
        $r = self::$http->request($method, $url, $opt);
        $raw = (string) $r->getBody();
        $json = json_decode($raw, true);

        return [$r->getStatusCode(), is_array($json) ? $json : ['_raw' => mb_substr($raw, 0, 2000)]];
    }

    /** 网关转发到 market 的企业端 / 伙伴端 / 平台端请求（契约 §2 的头；委托会话带 X-Delegate-Id） */
    protected function gwHeaders(int $company, int $user = 10, string $role = 'super_admin', bool $platformAdmin = false, ?int $delegate = null): array
    {
        return array_filter([
            'X-Market-Gateway-Token' => self::env('E2E_MARKET_GATEWAY_TOKEN'),
            'X-Company-Id' => (string) $company, 'X-User-Id' => (string) $user, 'X-Company-Role' => $role,
            'X-Platform-Admin' => $platformAdmin ? '1' : '0', 'X-Delegate-Id' => $delegate !== null ? (string) $delegate : null,
        ], static fn ($v) => $v !== null);
    }

    protected function mkt(string $method, string $path, ?array $body = null, int $company = 22, int $user = 10, string $role = 'super_admin', bool $admin = false, bool $off = false): array
    {
        $base = self::env($off ? 'E2E_MARKET_OFF_URL' : 'E2E_MARKET_URL');

        return $this->http($method, $base.'/api/v1/market/'.ltrim($path, '/'), $body, $this->gwHeaders($company, $user, $role, $admin));
    }

    /** 平台管理员（平台企业 1） */
    protected function adm(string $method, string $path, ?array $body = null, int $user = 900, bool $off = false): array
    {
        return $this->mkt($method, 'admin/'.ltrim($path, '/'), $body, 1, $user, 'super_admin', true, $off);
    }

    protected function ok(array $r, string $what): array
    {
        $this->assertSame(200, $r[0], $what.'：'.json_encode($r[1], JSON_UNESCAPED_UNICODE));

        return (array) ($r[1]['data'] ?? []);
    }

    /** billing 企业端（网关转发）：财务付款 */
    protected function billingGw(string $method, string $path, ?array $body, int $company, int $user = 10): array
    {
        return $this->http($method, self::env('E2E_BILLING_URL').'/api/v1/billing/'.ltrim($path, '/'), $body, [
            'X-Billing-Gateway-Token' => self::env('E2E_BILLING_GATEWAY_TOKEN'), 'X-Company-Id' => (string) $company, 'X-User-Id' => (string) $user,
            'X-Company-Role' => 'super_admin', 'X-Platform-Admin' => $company === 1 ? '1' : '0',
        ]);
    }

    protected function billingAdmin(string $method, string $path, ?array $body = null, int $user = 900): array
    {
        return $this->http($method, self::env('E2E_BILLING_URL').'/api/v1/billing/admin/'.ltrim($path, '/'), $body, [
            'X-Billing-Gateway-Token' => self::env('E2E_BILLING_GATEWAY_TOKEN'), 'X-Company-Id' => '1', 'X-User-Id' => (string) $user,
            'X-Company-Role' => 'super_admin', 'X-Platform-Admin' => '1',
        ]);
    }

    /** 某个服务目录下跑 artisan（等价于 cron 到点），返回输出；退出码非 0 直接失败 */
    protected function artisan(string $svc, string $cmd, int $timeout = 300): string
    {
        $dir = self::env('E2E_'.strtoupper($svc).'_DIR');
        $p = Process::fromShellCommandline('php artisan '.$cmd.' --no-interaction', $dir, self::$env, null, $timeout);
        $p->run();
        $this->assertSame(0, $p->getExitCode(), $svc.' artisan '.$cmd.' 失败：'.mb_substr($p->getOutput().$p->getErrorOutput(), -3000));

        return $p->getOutput();
    }

    /** 跑一段 PHP（在某服务的应用上下文里，用于准备数据：如给企业钱包入账 = 线下充值到账） */
    protected function tinker(string $svc, string $php): string
    {
        $dir = self::env('E2E_'.strtoupper($svc).'_DIR');
        $boot = 'require "vendor/autoload.php"; $app = require "bootstrap/app.php"; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); ';
        $p = new Process(['php', '-r', $boot.$php], $dir, self::$env, null, 120);
        $p->run();
        $this->assertSame(0, $p->getExitCode(), $svc.' php 失败：'.mb_substr($p->getOutput().$p->getErrorOutput(), -3000));

        return trim($p->getOutput());
    }

    /**
     * 把异步的活都推完：installer worker → installer 事件外发（→ market）→ market 外发箱（→ partner / billing）→ billing 外发箱（→ market）。
     * 一直推到 installer 没有待办任务为止（最多 $rounds 轮）。
     */
    protected function pump(int $rounds = 8): void
    {
        for ($i = 0; $i < $rounds; $i++) {
            $this->artisan('installer', 'installer:work --max-seconds=240', 300);
            $this->artisan('installer', 'installer:market-events');
            $this->artisan('market', 'market:outbox');
            $this->artisan('billing', 'billing:market-outbox');
            $pending = (int) $this->db('installer')->query("SELECT COUNT(*) FROM installer_tasks WHERE status IN ('PENDING','RUNNING')")->fetchColumn();
            $events = $this->pendingInstallerEvents();
            if ($pending === 0 && $events === 0) {
                return;
            }
            if ($events > 0) {
                // 投递失败过一次的事件要退避 2 分钟起才重投，这里几轮加起来只有几秒，等不到：把「到点」提前（= 时间流逝），次数和错误留在表里可查
                $this->exec('installer', "UPDATE ins_task_events SET next_at = '2000-01-01 00:00:00' WHERE status = 'PENDING'");
            }
        }
    }

    private function pendingInstallerEvents(): int
    {
        try {
            return (int) $this->db('installer')->query("SELECT COUNT(*) FROM ins_task_events WHERE status = 'PENDING'")->fetchColumn();
        } catch (\Throwable) {
            return 0;
        }
    }

    /** 临时库连接（账号 mde2e，只对 jdy2_tmp_mkt_md_e2e% 有权限）。$name = market / billing / partner / installer / c_company / t22 … */
    protected function db(string $name): PDO
    {
        $db = str_starts_with($name, 't') && ctype_digit(substr($name, 1)) ? self::env('E2E_TENANT_PREFIX').substr($name, 1) : self::env('E2E_DB_PREFIX').'_'.$name;
        if (! isset(self::$pdo[$db])) {
            self::$pdo[$db] = new PDO('mysql:host=127.0.0.1;port=3306;dbname='.$db.';charset=utf8mb4', self::env('E2E_DB_USER'), self::env('E2E_DB_PASS'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        }

        return self::$pdo[$db];
    }

    protected function one(string $db, string $sql, array $args = []): ?array
    {
        $st = $this->db($db)->prepare($sql);
        $st->execute($args);
        $r = $st->fetch(PDO::FETCH_ASSOC);

        return $r === false ? null : $r;
    }

    protected function val(string $db, string $sql, array $args = []): mixed
    {
        $st = $this->db($db)->prepare($sql);
        $st->execute($args);

        return $st->fetchColumn();
    }

    protected function exec(string $db, string $sql, array $args = []): int
    {
        $st = $this->db($db)->prepare($sql);
        $st->execute($args);

        return $st->rowCount();
    }

    /** 替身收到的请求（stub.php 记录） @return list<array> */
    protected function stubCalls(string $pathContains): array
    {
        $out = [];
        foreach (file(self::env('E2E_STUB_LOG'), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $l) {
            $r = json_decode($l, true);
            if (is_array($r) && str_contains((string) $r['p'], $pathContains)) {
                $out[] = $r;
            }
        }

        return $out;
    }

    /** 企业钱包入账（= 线下充值到账；billing 测试的 fund() 同一写法）。只用于准备数据 */
    protected function fund(int $company, int $cents): void
    {
        $this->tinker('billing', 'Illuminate\Support\Facades\DB::transaction(function () { app(App\Billing\WalletService::class)->post('.$company.', "RECHARGE", "T", "e2e-fund-'.$company.'-".uniqid(), [["CHANNEL_IN_TRANSIT", "D", '.$cents.'], ["COMPANY_CASH", "C", '.$cents.']]); });');
    }

    /** 财务（超管）确认订单 → 下单，返回 market 订单 data */
    protected function order(int $company, array $items): array
    {
        $q = $this->ok($this->mkt('POST', 'checkout', ['items' => $items], $company), '确认订单');
        $this->assertNotEmpty($q['submit_token'] ?? null, '确认订单没有给提交令牌：'.json_encode($q['precheck'] ?? $q, JSON_UNESCAPED_UNICODE));

        return $this->ok($this->mkt('POST', 'orders', ['submit_token' => $q['submit_token']], $company), '下单') + ['_quote' => $q];
    }

    /** 用 billing 的企业端接口付款（余额），付款成功后 billing 外发回调 → market 反查已付 → 发授权 */
    protected function payInBilling(int $company, string $billingNo): array
    {
        return $this->ok($this->billingGw('POST', 'orders/'.$billingNo.'/pay', ['use_gift' => false], $company), 'billing 付款');
    }

    protected function seedInfo(): array
    {
        return (array) json_decode((string) file_get_contents(self::env('E2E_WORK').'/run/seed.json'), true);
    }
}
