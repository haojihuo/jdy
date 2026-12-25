<?php

namespace Tests\Feature\SiteDomain;

use App\SiteDomain\Dns\WireDnsClient;
use Tests\TestCase;

/** 真的在本机 53 端口起替身（127.0.0.x），断网环境里跑 */
class DnsTcpFallbackTest extends TestCase
{
    /** @var list<resource> */
    private array $procs = [];

    private string $dir = '';

    protected function setUp(): void
    {
        parent::setUp();
        (new \ReflectionProperty(WireDnsClient::class, 'tcpOnly'))->setValue(null, false);
        config(['site_domain.dns_timeout' => 1]);
        $this->dir = sys_get_temp_dir().'/dnsfb'.bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        foreach ($this->procs as $p) {
            proc_terminate($p);
            proc_close($p);
        }
        array_map('unlink', glob($this->dir.'/*') ?: []);
        rmdir($this->dir);
        (new \ReflectionProperty(WireDnsClient::class, 'tcpOnly'))->setValue(null, false);
        parent::tearDown();
    }

    /** mode：tcp = UDP 收了不答、TCP 正常；mute = 两个都不答；both = 都答；trunc = UDP 截断 */
    private function server(string $ip, string $mode): void
    {
        $code = <<<'PHP'
        [$_, $ip, $mode, $log] = $argv;
        $u = stream_socket_server("udp://$ip:5353", $e, $m, STREAM_SERVER_BIND);
        $t = stream_socket_server("tcp://$ip:5353", $e, $m);
        if (! $u || ! $t) { file_put_contents("$log.err", "$e $m"); exit(1); }
        file_put_contents("$log.up", '1');
        $ans = static function (string $q, bool $tc): string {
            $txt = 'jdy-site-verify=abc';
            $h = substr($q, 0, 2).pack('nnnnn', $tc ? 0x8380 : 0x8180, 1, $tc ? 0 : 1, 0, 0).substr($q, 12);
            return $tc ? $h : $h."\xc0\x0c".pack('nnNn', 16, 1, 60, strlen($txt) + 1).chr(strlen($txt)).$txt;
        };
        while (true) {
            $r = [$u, $t]; $w = $x = null;
            if (! stream_select($r, $w, $x, 10)) { exit; }
            foreach ($r as $s) {
                if ($s === $u) {
                    $q = stream_socket_recvfrom($u, 2048, 0, $from); file_put_contents($log, 'u', FILE_APPEND);
                    if ($mode === 'both' || $mode === 'trunc') { stream_socket_sendto($u, $ans($q, $mode === 'trunc'), 0, $from); }
                } else {
                    $c = stream_socket_accept($t); file_put_contents($log, 't', FILE_APPEND);
                    if ($mode === 'mute') { $keep[] = $c; continue; }
                    $l = unpack('n', fread($c, 2))[1]; $a = $ans(fread($c, $l), false);
                    fwrite($c, pack('n', strlen($a)).$a); fclose($c);
                }
            }
        }
        PHP;
        $log = $this->dir.'/'.$ip;
        $this->procs[] = proc_open([PHP_BINARY, '-r', $code, '--', $ip, $mode, $log], [], $pipes);
        for ($i = 0; $i < 100 && ! is_file($log.'.up'); $i++) {
            usleep(30000);
        }
        $this->assertFileExists($log.'.up', (string) @file_get_contents($log.'.err'));
    }

    private function log(string $ip): string
    {
        return (string) @file_get_contents($this->dir.'/'.$ip);
    }

    /** 端口写死是 53，普通用户占不了：把同一份代码的端口换成 5353 再测 */
    private function client(): object
    {
        static $n = null;
        if ($n === null) {
            $s = (string) file_get_contents(base_path('app/SiteDomain/Dns/WireDnsClient.php'));
            $this->assertSame(1, substr_count($s, "':53'"));
            $s = str_replace(["':53'", 'final class WireDnsClient', 'namespace App\SiteDomain\Dns;', '<?php'], ["':5353'", 'final class WireDnsClient5353', 'namespace App\SiteDomain\Dns;', ''], $s);
            eval($s);
            $n = 'App\SiteDomain\Dns\WireDnsClient5353';
        }
        (new \ReflectionProperty($n, 'tcpOnly'))->setValue(null, false);

        return new $n;
    }

    public function test_udp_blocked_falls_back_to_tcp_and_remembers(): void
    {
        $this->server('127.0.0.2', 'tcp');
        $this->server('127.0.0.3', 'tcp');
        $c = $this->client();
        $t = microtime(true);
        $this->assertSame(['jdy-site-verify=abc'], $c->query('127.0.0.2', '_jdy-site.www.haichuan.cn', 'TXT'));
        $this->assertGreaterThan(0.9, microtime(true) - $t);
        $t = microtime(true);
        $this->assertSame(['jdy-site-verify=abc'], $c->query('127.0.0.3', '_jdy-site.www.haichuan.cn', 'TXT'));
        $this->assertLessThan(0.5, microtime(true) - $t);   // 第二家不再等 UDP
        $this->assertSame(['ut', 't'], [$this->log('127.0.0.2'), $this->log('127.0.0.3')]);
    }

    public function test_both_silent_returns_null_in_bounded_time(): void
    {
        $this->server('127.0.0.4', 'mute');
        $c = $this->client();
        $t = microtime(true);
        $this->assertNull($c->query('127.0.0.4', 'www.haichuan.cn', 'TXT'));
        $this->assertLessThan(3.5, microtime(true) - $t);
        $this->assertNull($c->query('127.0.0.9', 'www.haichuan.cn', 'TXT'));   // 端口没人听
        $this->server('127.0.0.5', 'both');
        $this->assertSame(['jdy-site-verify=abc'], $c->query('127.0.0.5', 'www.haichuan.cn', 'TXT'));
        $this->assertSame('u', $this->log('127.0.0.5'));   // 都不通不算「只有 TCP 通」
    }

    public function test_truncated_udp_uses_tcp_but_keeps_udp(): void
    {
        $this->server('127.0.0.6', 'trunc');
        $c = $this->client();
        for ($i = 0; $i < 2; $i++) {
            $this->assertSame(['jdy-site-verify=abc'], $c->query('127.0.0.6', 'www.haichuan.cn', 'TXT'));
        }
        $this->assertSame('utut', $this->log('127.0.0.6'));
    }
}
