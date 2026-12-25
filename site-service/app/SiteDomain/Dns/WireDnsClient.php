<?php

namespace App\SiteDomain\Dns;

/** 最小 DNS 客户端：直接问指定的公共 DNS（UDP，截断或没回应时换 TCP），不走本机解析缓存。 */
final class WireDnsClient implements DnsClient
{
    private const TYPES = ['A' => 1, 'CNAME' => 5, 'TXT' => 16];

    /** 正式机房拦了 UDP 53：碰到一次「UDP 没回应、TCP 有」，这个进程后面直接走 TCP，不再每家等一次超时 */
    private static bool $tcpOnly = false;

    public function query(string $server, string $name, string $type): ?array
    {
        $t = self::TYPES[$type] ?? null;
        if ($t === null || filter_var($server, FILTER_VALIDATE_IP) === false || strlen($name) > 253) {
            return null;
        }
        $id = random_bytes(2);
        $q = '';
        foreach (explode('.', $name) as $l) {
            if ($l === '' || strlen($l) > 63) {
                return null;
            }
            $q .= chr(strlen($l)).$l;
        }
        $question = $q."\0".pack('nn', $t, 1);
        $msg = $id.pack('nnnnn', 0x0100, 1, 0, 0, 0).$question;
        $r = self::$tcpOnly ? null : $this->send($server, $msg, false);
        if ($r === null) {
            $r = $this->send($server, $msg, true);
            self::$tcpOnly = self::$tcpOnly || $r !== null;
        } elseif (strlen($r) >= 12 && (ord($r[2]) & 0x02) !== 0) {
            $r = $this->send($server, $msg, true);
        }

        return $r === null ? null : self::parse($r, $id, $question, $t);
    }

    private function send(string $server, string $msg, bool $tcp): ?string
    {
        $timeout = max(1, (int) config('site_domain.dns_timeout', 3));
        $host = str_contains($server, ':') ? '['.$server.']' : $server;
        $f = @stream_socket_client(($tcp ? 'tcp' : 'udp').'://'.$host.':53', $e, $m, $timeout);
        if ($f === false) {
            return null;
        }
        stream_set_timeout($f, $timeout);
        @fwrite($f, $tcp ? pack('n', strlen($msg)).$msg : $msg);
        if (! $tcp) {
            $r = @fread($f, 8192);
        } else {
            $h = @stream_get_contents($f, 2);
            $r = is_string($h) && strlen($h) === 2 ? @stream_get_contents($f, unpack('n', $h)[1]) : '';
        }
        fclose($f);

        return is_string($r) && $r !== '' ? $r : null;
    }

    /** @return list<string>|null */
    public static function parse(string $r, string $id, string $question, int $want): ?array
    {
        if (strlen($r) < 12 || substr($r, 0, 2) !== $id || (ord($r[2]) & 0x80) === 0 || strcasecmp(substr($r, 12, strlen($question)), $question) !== 0) {
            return null;
        }
        $rcode = ord($r[3]) & 0x0F;
        if ($rcode === 3) {
            return [];
        }
        if ($rcode !== 0) {
            return null;
        }
        $count = unpack('n', substr($r, 6, 2))[1];
        $p = 12 + strlen($question);
        $out = [];
        for ($i = 0; $i < $count && $i < 100; $i++) {
            if (self::name($r, $p) === null || $p + 10 > strlen($r)) {
                return null;
            }
            $h = unpack('ntype/nclass/Nttl/nlen', substr($r, $p, 10));
            $p += 10;
            if ($p + $h['len'] > strlen($r)) {
                return null;
            }
            if ($h['type'] === $want) {
                $d = substr($r, $p, $h['len']);
                if ($want === 16) {
                    $txt = '';
                    for ($j = 0; $j < strlen($d);) {
                        $n = ord($d[$j]);
                        $txt .= substr($d, $j + 1, $n);
                        $j += 1 + $n;
                    }
                    $out[] = mb_convert_encoding($txt, 'UTF-8', 'UTF-8');
                } elseif ($want === 5) {
                    $pp = $p;
                    $n = self::name($r, $pp);
                    if ($n !== null) {
                        $out[] = strtolower($n);
                    }
                } elseif (strlen($d) === 4) {
                    $out[] = (string) inet_ntop($d);
                }
            }
            $p += $h['len'];
        }

        return $out;
    }

    private static function name(string $r, int &$p): ?string
    {
        $labels = [];
        $pos = $p;
        $jumped = false;
        for ($i = 0; $i < 128; $i++) {
            if ($pos >= strlen($r)) {
                return null;
            }
            $n = ord($r[$pos]);
            if ($n === 0) {
                if (! $jumped) {
                    $p = $pos + 1;
                }

                return implode('.', $labels);
            }
            if (($n & 0xC0) === 0xC0) {
                if ($pos + 1 >= strlen($r)) {
                    return null;
                }
                if (! $jumped) {
                    $p = $pos + 2;
                }
                $jumped = true;
                $pos = (($n & 0x3F) << 8) | ord($r[$pos + 1]);

                continue;
            }
            $labels[] = substr($r, $pos + 1, $n);
            $pos += $n + 1;
        }

        return null;
    }
}
