<?php

namespace App\Billing\Launch;

use App\Billing\AlertService;
use App\Billing\Payments\ChannelException;
use App\Billing\Payments\ChannelRegistry;
use App\Billing\Payments\OnlineChannel;
use App\Billing\Payments\Rsa;
use App\Billing\Support\BillingException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Jdy2\OpsClient\LaunchConfigStore;
use RuntimeException;
use Throwable;

/**
 * 上线准备 · 收款部分（product/32 C1）：对公账户、微信支付、支付宝、汇付扫码支付（H4）。
 * 填写只进「待测试」，测试通过才切换；客户侧只看正在用的那一版。明文只在本类和渠道类里用，对外一律掩码。
 */
class LaunchService
{
    /** 字段 → 掩码方式：plain 原样显示、tail 只露末 4 位、secret 只显示已填写（短密钥也只露末 4 位） */
    private const FIELDS = [
        'BANK_TRANSFER' => ['payee_name' => 'plain', 'payee_account' => 'tail', 'payee_bank' => 'plain', 'payee_branch' => 'plain'],
        'WECHAT_PAY' => ['mch_id' => 'plain', 'app_id' => 'plain', 'serial_no' => 'tail', 'private_key' => 'secret', 'api_v3_key' => 'tail', 'public_key_id' => 'tail', 'public_key' => 'secret'],
        'ALIPAY' => ['app_id' => 'plain', 'private_key' => 'secret', 'alipay_public_key' => 'secret'],
        // H4：汇付托管支付（一个码支持微信 / 支付宝 / 云闪付）
        'HUIFU' => ['sys_id' => 'plain', 'product_id' => 'plain', 'huifu_id' => 'plain', 'project_id' => 'plain', 'private_key' => 'secret', 'huifu_public_key' => 'secret'],
    ];

    public function __construct(
        private readonly LaunchConfigStore $store,
        private readonly AlertService $alerts,
    ) {}

    /** 正在用的收款资料。每次都读库：改了立即对所有机器生效 @return array{rev: int, values: array<string, string>}|null */
    public function active(string $item): ?array
    {
        return $this->store->active($item) ?? $this->fromEnv($item);
    }

    /** @return array{rev: int, values: array<string, string>}|null */
    public function revision(int $rev, string $item): ?array
    {
        return $this->store->revision($rev, $item);
    }

    /** @return list<array{rev: int, values: array<string, string>}> */
    public function everActive(string $item): array
    {
        return $this->store->everActive($item);
    }

    /** 对公账户沿用部署配置里的旧值（页面上没填过时）。微信、支付宝以前没有真正接通，不认旧值 */
    private function fromEnv(string $item): ?array
    {
        if ($item !== 'BANK_TRANSFER' || ($this->store->row($item)?->active_rev_id) !== null) {
            return null; // 在页面上配过（含停用）就只看页面
        }
        $c = (array) config('billing.channels.BANK_TRANSFER', []);
        $v = ['payee_name' => (string) ($c['payee_name'] ?? ''), 'payee_account' => (string) ($c['payee_account'] ?? ''), 'payee_bank' => (string) ($c['payee_bank'] ?? ''), 'payee_branch' => (string) ($c['payee_branch'] ?? '')];

        return $v['payee_name'] !== '' && $v['payee_account'] !== '' ? ['rev' => 0, 'values' => $v] : null;
    }

    /** @return array<string, mixed> 一张卡的状态，没有任何明文密钥 */
    public function present(string $item): array
    {
        $this->assertItem($item);
        $row = $this->store->row($item);
        $active = $this->active($item);
        $latest = $this->store->latest($item);
        $fromEnv = $active !== null && $active['rev'] === 0;
        $filled = $row !== null && ($row->candidate_rev_id !== null || $row->active_rev_id !== null);
        $state = match (true) {
            $row !== null && $row->last_test_ok !== null && ! $row->last_test_ok => 'PROBLEM',
            $filled && $latest === null => 'PROBLEM',
            $filled && ($row->candidate_rev_id !== null || ! $row->enabled) => 'UNTESTED',
            $filled || $fromEnv => 'OK',
            default => 'EMPTY',
        };
        $fields = [];
        $show = $latest['values'] ?? $active['values'] ?? [];
        foreach (self::FIELDS[$item] as $f => $how) {
            $v = (string) ($show[$f] ?? '');
            $fields[$f] = ['filled' => $v !== '', 'text' => $v === '' ? '' : ($how === 'plain' ? $v : ($how === 'secret' ? '已填写' : LaunchConfigStore::mask($v)))];
        }
        $message = $row->last_test_message ?? null;
        if ($filled && $latest === null) {
            $message = '这台服务器解不开已保存的资料（加密密钥不一致），请联系技术人员，或重新填写一次。';
        } elseif ($fromEnv) {
            $message = '现在用的是部署时写好的收款账户。在这里重新填写并核对后，以这里为准。';
        }
        $channel = app(ChannelRegistry::class)->get($item);

        return [
            'item' => $item,
            'state' => $state,
            'version' => (int) ($row->version ?? 0),
            'fields' => $fields,
            'message' => $message,
            'code' => $row->last_test_code ?? null,
            'tested_at' => ($row->last_test_at ?? null) !== null ? \Illuminate\Support\Carbon::parse($row->last_test_at)->toIso8601String() : null,
            'updated_at' => ($row->updated_at ?? null) !== null && $filled ? \Illuminate\Support\Carbon::parse($row->updated_at)->toIso8601String() : null,
            'updated_by_name' => $filled ? ($row->updated_by_name ?? null) : null,
            // 客户现在能不能用这种方式付款
            'customer_visible' => $channel->enabled(),
            // 新填的还没生效、客户看到的还是上一版
            'pending_change' => $active !== null && ($row->candidate_rev_id ?? null) !== null,
            'disabled' => $row !== null && $row->active_rev_id !== null && ! $row->enabled,
            'notify_url' => $channel instanceof OnlineChannel ? $channel->notifyUrl() : null,
            'hosts' => $this->store->hosts($item),
        ];
    }

    /** @param array<string, mixed> $in @return array<string, mixed> */
    public function save(string $item, int $version, #[\SensitiveParameter] array $in, int $actor, string $actorName): array
    {
        $this->assertItem($item);
        $row = $this->wrap(fn () => $this->store->save($item, $version, fn (?array $old) => $this->validated($item, $in, $old), $actor, $actorName));
        if ($item === 'BANK_TRANSFER') {
            $this->alerts->raise(null, 'WARN', 'LAUNCH_BANK_CHANGED', '对公收款账户有新的填写，等待核对', ($actorName !== '' ? $actorName : '用户 '.$actor).' 填写了新的对公收款账户。核对通过后，客户看到的收款账户会换成新的；如果不是你们自己改的，请马上检查。',
                ['version' => (int) $row->version], 'launch-bank:'.$row->version);
        }

        return $this->present($item);
    }

    /**
     * 测试并启用。对公账户没有可以自动测的接口：$confirmed = 当面核对过完整账号。
     *
     * @return array<string, mixed>
     */
    public function test(string $item, int $version, bool $confirmed): array
    {
        $this->assertItem($item);
        $row = $this->store->row($item);
        if ($row === null || (int) $row->version !== $version) {
            throw $this->conflict();
        }
        $rev = (int) ($row->candidate_rev_id ?? $row->active_rev_id ?? 0);
        $cfg = $rev > 0 ? $this->store->revision($rev, $item) : null;
        if ($cfg === null) {
            throw BillingException::conflict('LAUNCH_EMPTY', '还没有填写，先填写再测试');
        }
        try {
            $message = $this->probe($item, $cfg['values'], $confirmed);
        } catch (ChannelException $e) {
            // 正在用的这一版被对方明确拒绝：先不让客户看到，免得点了付不了；只是连不上就不动
            $this->wrap(fn () => $this->store->failed($item, $version, $e->reason, $e->getMessage(), $e->rejected && $rev === (int) $row->active_rev_id));

            return ['passed' => false] + $this->present($item);
        }
        $r = $this->wrap(fn () => $this->store->activate($item, $version, $rev, $message, fn (int $id) => $this->verifyHosts($item, $id)));
        $this->store->heartbeat([$item]);

        return ['passed' => $r['ok']] + $this->present($item);
    }

    private function probe(string $item, #[\SensitiveParameter] array $values, bool $confirmed): string
    {
        $channel = app(ChannelRegistry::class)->get($item);
        if ($channel instanceof OnlineChannel) {
            return $channel->probe($values);
        }
        if (! $confirmed) {
            throw BillingException::invalid('CONFIRM_REQUIRED', '请先对照开户资料逐位核对，再点确认');
        }

        return '已核对，客户选择对公转账时会看到这个账户。';
    }

    /** 核对对公账户用：给出客户会看到的完整内容（只有超级管理员 + 本人验证后能调，调用会记审计） @return array<string, string> */
    public function preview(string $item, int $version): array
    {
        $row = $this->store->row($item);
        if ($item !== 'BANK_TRANSFER' || $row === null || (int) $row->version !== $version) {
            throw $this->conflict();
        }

        return $this->store->latest($item)['values'] ?? throw BillingException::conflict('LAUNCH_EMPTY', '还没有填写');
    }

    /** @return array<string, mixed> */
    public function disable(string $item, int $version, int $actor, string $actorName): array
    {
        $this->assertItem($item);
        $this->wrap(fn () => $this->store->disable($item, $version, $actor, $actorName));

        return $this->present($item);
    }

    /** 运行中发现的问题（例如回调解不开）：只留提示，不停用 */
    public function flagRuntime(string $item, string $code, string $message): void
    {
        DB::table('launch_configs')->where('item', $item)->update(['last_test_ok' => false, 'last_test_code' => $code, 'last_test_message' => mb_substr($message, 0, 300), 'updated_at' => now()]);
        $this->alerts->raise(null, 'WARN', 'LAUNCH_RUNTIME', '收款配置需要检查', $message, ['item' => $item], 'launch-runtime:'.$item.':'.$code.':'.now()->format('Ymd'));
    }

    /** 定时任务那台机器的「读得到」记录 */
    public function heartbeat(): void
    {
        $this->store->heartbeat(array_keys(self::FIELDS));
    }

    /** 各应用机能不能读到并解开这一版（内部口令直连）。返回第一台有问题的说明；没配置机器名单 = 单机，只查自己 */
    private function verifyHosts(string $item, int $rev): ?string
    {
        if ($this->store->revision($rev, $item) === null) {
            return '本机读不出这份资料';
        }
        foreach ((array) config('billing.launch.peers', []) as $i => $peer) {
            try {
                $r = Http::timeout(5)->connectTimeout(3)->acceptJson()->withHeaders(['X-Billing-Internal-Token' => (string) config('billing.internal_token'), 'X-Service-Name' => 'billing-launch'])
                    ->post(rtrim((string) $peer, '/').'/api/v1/internal/billing/launch/verify', ['item' => $item, 'rev' => $rev]);
                $ok = $r->successful() && $r->json('data.ok') === true;
            } catch (Throwable) {
                $ok = false;
            }
            if (! $ok) {
                return '第 '.((int) $i + 1).' 台应用服务器没有生效';
            }
        }

        return null;
    }

    public function hostCheck(string $item, int $rev): bool
    {
        $this->assertItem($item);
        $ok = $this->store->revision($rev, $item) !== null;
        $this->store->heartbeat([$item]);

        return $ok;
    }

    /** 审计用：掩码后的样子，加一个比对用的指纹（同值同指纹，推不回原文） @return array<string, string> */
    public function auditView(string $item): array
    {
        $cfg = $this->store->latest($item) ?? $this->active($item);
        $out = [];
        foreach (self::FIELDS[$item] ?? [] as $f => $how) {
            $v = (string) ($cfg['values'][$f] ?? '');
            $out[$f] = $v === '' ? '未填' : ($how === 'plain' ? $v : ($how === 'secret' ? '已填写' : LaunchConfigStore::mask($v)).' #'.substr(hash_hmac('sha256', $item.$f.$v, (string) config('app.key')), 0, 8));
        }

        return $out;
    }

    /** @param array<string, mixed> $in @param array<string, string>|null $old @return array<string, string> */
    private function validated(string $item, #[\SensitiveParameter] array $in, #[\SensitiveParameter] ?array $old): array
    {
        $v = [];
        $err = [];
        foreach (array_keys(self::FIELDS[$item]) as $f) {
            $raw = $in[$f] ?? '';
            $new = is_string($raw) ? trim(str_replace("\r", '', $raw)) : '';
            // 掩码原样交回来、或者留空：按没改算
            $v[$f] = $new === '' || str_contains($new, '•') ? (self::FIELDS[$item][$f] === 'plain' && array_key_exists($f, $in) ? '' : (string) ($old[$f] ?? '')) : $new;
            if (strlen($v[$f]) > 8192) {
                $err[$f] = '内容太长了';
            }
        }
        $need = function (string $f, string $label, ?string $re = null, string $bad = '') use (&$v, &$err): void {
            if ($v[$f] === '') {
                $err[$f] = '请填写'.$label;
            } elseif ($re !== null && preg_match($re, $v[$f]) !== 1) {
                $err[$f] = $bad;
            }
        };
        if ($item === 'BANK_TRANSFER') {
            $typed = trim((string) (is_string($in['payee_account'] ?? null) ? $in['payee_account'] : ''));
            $again = trim((string) (is_string($in['payee_account_confirm'] ?? null) ? $in['payee_account_confirm'] : ''));
            $clean = static fn (string $s): string => (string) preg_replace('/[\s\-]+/', '', $s);
            if ($typed !== '' && ! str_contains($typed, '•')) {
                if ($clean($typed) !== $clean($again)) {
                    $err['payee_account_confirm'] = '两次输入的账号不一样，请重新核对';
                }
                $v['payee_account'] = $clean($typed);
            }
            $need('payee_name', '收款户名', '/^[^\x00-\x1f<>]{2,100}$/u', '户名请按开户资料填写');
            $need('payee_account', '收款账号', '/^[0-9A-Za-z]{6,40}$/', '账号只能是数字（和字母），请检查有没有多余的符号');
            $need('payee_bank', '开户银行', '/^[^\x00-\x1f<>]{2,100}$/u', '开户银行填写有误');
            if (mb_strlen($v['payee_branch']) > 100 || preg_match('/[\x00-\x1f<>]/', $v['payee_branch']) === 1) {
                $err['payee_branch'] = '开户支行填写有误';
            }
        } elseif ($item === 'WECHAT_PAY') {
            $v['serial_no'] = strtoupper((string) preg_replace('/[\s:]+/', '', $v['serial_no']));
            $need('mch_id', '商户号', '/^\d{8,12}$/', '商户号是 10 位左右的数字');
            $need('app_id', '应用编号', '/^wx[0-9a-zA-Z]{16}$/', '应用编号以 wx 开头，共 18 位');
            $need('serial_no', '证书序列号', '/^[0-9A-F]{32,48}$/', '证书序列号是 40 位的数字和字母');
            $need('api_v3_key', 'APIv3 密钥', '/^[\x21-\x7e]{32}$/', 'APIv3 密钥必须正好 32 位');
            $need('public_key_id', '微信支付公钥 ID', '/^PUB_KEY_ID_[0-9A-Za-z]{10,60}$/', '公钥 ID 以 PUB_KEY_ID_ 开头');
            $need('private_key', '商户私钥');
            $need('public_key', '微信支付公钥');
            $this->checkKeys($v, $err, 'public_key', '这不是微信支付公钥：要粘贴 pub_key.pem 里的全部内容，不是商户证书');
        } elseif ($item === 'HUIFU') {
            foreach (['sys_id', 'product_id', 'huifu_id', 'project_id'] as $f) {
                $v[$f] = (string) preg_replace('/\s+/', '', $v[$f]);
            }
            $need('sys_id', '系统号', '/^\d{8,32}$/', '系统号是一串数字（直连商户一般就是自己的商户号）');
            $need('product_id', '产品号', '/^[0-9A-Za-z_]{2,32}$/', '产品号由字母和数字组成，例如 YYZY');
            $need('huifu_id', '商户号', '/^\d{8,32}$/', '商户号是一串数字（汇付开户时生成）');
            $need('project_id', '托管项目号', '/^[0-9A-Za-z_-]{2,32}$/', '托管项目号由字母和数字组成，到汇付控台「托管支付」里复制');
            $need('private_key', '商户私钥');
            $need('huifu_public_key', '汇付公钥');
            $this->checkKeys($v, $err, 'huifu_public_key', '这不是汇付公钥，请到汇付控台重新复制');
        } else {
            $need('app_id', '应用编号', '/^\d{16}$/', '支付宝应用编号是 16 位数字');
            $need('private_key', '应用私钥');
            $need('alipay_public_key', '支付宝公钥');
            $this->checkKeys($v, $err, 'alipay_public_key', '这不是支付宝公钥，请到支付宝开放平台重新复制');
        }
        if ($err !== []) {
            throw BillingException::invalid('LAUNCH_INVALID', '有内容需要修改', ['errors' => $err]);
        }

        return $v;
    }

    private function checkKeys(#[\SensitiveParameter] array $v, array &$err, string $pubField, string $badPub): void
    {
        $priv = $v['private_key'] !== '' ? Rsa::privateKey($v['private_key']) : null;
        if ($v['private_key'] !== '' && $priv === null) {
            $err['private_key'] = '私钥读不出来：请打开私钥文件，把里面的内容全部复制过来';
        }
        $pub = $v[$pubField] !== '' ? Rsa::publicKey($v[$pubField]) : null;
        if ($v[$pubField] !== '' && $pub === null) {
            $err[$pubField] = $badPub;
        } elseif ($pub !== null && $priv !== null && Rsa::publicPem($pub) === Rsa::publicPem($priv)) {
            $err[$pubField] = '这是你自己的应用公钥，这里要填对方平台给你的那一把';
        }
    }

    private function assertItem(string $item): void
    {
        if (! isset(self::FIELDS[$item])) {
            throw BillingException::notFound('没有这一项');
        }
    }

    private function conflict(): BillingException
    {
        return BillingException::conflict(LaunchConfigStore::CONFLICT, '刚才有别人改过这一项，页面上的内容已经旧了，请刷新后再操作');
    }

    private function wrap(callable $fn): mixed
    {
        try {
            return $fn();
        } catch (BillingException $e) {
            throw $e;
        } catch (RuntimeException $e) {
            throw $e->getMessage() === LaunchConfigStore::CONFLICT ? $this->conflict() : $e;
        }
    }
}
