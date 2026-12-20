<?php

namespace App\Modules\Core\Services;

use Illuminate\Support\Facades\Mail;
use Jdy2\OpsClient\LaunchConfigStore;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Throwable;

/**
 * 发信邮箱（product/32 C1）：平台端「上线准备」里填的优先，没填过时沿用部署配置（.env 的 MAIL_*）。
 * 发信前调 apply()：读库即生效，各台机器不用重启。
 */
final class MailSettings
{
    public const ITEM = 'MAIL';

    public function __construct(private readonly LaunchConfigStore $store) {}

    /** 把正在用的资料放进框架的邮件配置；停用时清空，让调用方走「没配置 = 不发」 */
    public function apply(): void
    {
        try {
            $row = $this->store->row(self::ITEM);
            if ($row === null || $row->active_rev_id === null) {
                return; // 页面上没启用过：按部署配置
            }
            $cfg = $this->store->active(self::ITEM);
        } catch (Throwable) {
            return; // 表还没建（刚升级）：按部署配置
        }
        config(['mail.default' => $cfg === null ? 'log' : 'smtp', 'mail.mailers.smtp' => $cfg === null ? ['transport' => 'smtp', 'host' => ''] : $this->mailer($cfg['values'])]);
        if ($cfg !== null) {
            config(['partner.notify.mail_from' => $cfg['values']['from_address'], 'mail.from' => ['address' => $cfg['values']['from_address'], 'name' => $cfg['values']['from_name']]]);
        }
        Mail::purge('smtp');
    }

    public function fromEnv(): bool
    {
        return config('mail.default') === 'smtp' && (string) config('mail.mailers.smtp.host') !== '' && ($this->store->row(self::ITEM)?->active_rev_id) === null;
    }

    /** @param array<string, string> $v @return array<string, mixed> */
    private function mailer(#[\SensitiveParameter] array $v): array
    {
        // 465 = 一开始就加密；587 = 先连再加密。两种都必须加密，不允许明文把密码发出去
        return ['transport' => (string) config('partner.launch.mail_transport', 'smtp'), 'scheme' => $v['port'] === '465' ? 'smtps' : 'smtp', 'host' => $v['host'], 'port' => (int) $v['port'],
            'username' => $v['username'], 'password' => $v['password'], 'timeout' => 15, 'require_tls' => true];
    }

    /**
     * 发一封测试邮件。返回 null = 发出去了；否则 [代码, 给人看的原因]。不返回、不记录服务器原话（里面可能有账号）。
     *
     * @param  array<string, string>  $v
     * @return array{0: string, 1: string}|null
     */
    public function probe(#[\SensitiveParameter] array $v, string $to): ?array
    {
        if (app()->isProduction() && ! self::publicHost($v['host'])) {
            return ['BAD_HOST', '找不到这个发信服务器，请核对地址（例如 smtp.exmail.qq.com）'];
        }
        config(['mail.mailers.launch_test' => $this->mailer($v)]);
        Mail::purge('launch_test');
        try {
            Mail::mailer('launch_test')->raw("这是一封测试邮件。\n\n收到它，说明平台的发信邮箱已经可以正常使用。", function ($m) use ($v, $to): void {
                $m->to($to)->from($v['from_address'], $v['from_name'])->subject('发信邮箱测试');
            });
        } catch (TransportExceptionInterface $e) {
            $s = strtolower($e->getMessage());

            return match (true) {
                str_contains($s, 'authenticat') || str_contains($s, '535') => ['AUTH', '邮箱说账号或授权码不对。多数邮箱要填「授权码」，不是登录密码'],
                str_contains($s, 'tls') || str_contains($s, 'ssl') => ['TLS', '加密连接没建立起来，请核对端口（465 或 587）'],
                str_contains($s, 'connection') || str_contains($s, 'timed out') || str_contains($s, 'getaddrinfo') => ['UNREACHABLE', '连不上发信服务器，请核对地址和端口'],
                default => ['REJECTED', '发信服务器没有接受这封邮件，请核对发件人地址是不是和登录邮箱一致'],
            };
        } catch (Throwable) {
            return ['FAILED', '测试邮件没发出去，请核对填写的内容'];
        } finally {
            Mail::purge('launch_test');
            config(['mail.mailers.launch_test' => null]);
        }

        return null;
    }

    private static function publicHost(string $host): bool
    {
        $ips = @gethostbynamel($host) ?: [];
        foreach ($ips as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                return false;
            }
        }

        return $ips !== [];
    }
}
