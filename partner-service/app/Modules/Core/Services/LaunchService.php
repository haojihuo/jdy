<?php

namespace App\Modules\Core\Services;

use App\Modules\Flow\Support\AgreementText;
use App\Support\PartnerException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Jdy2\OpsClient\LaunchConfigStore;
use Jdy2\OpsClient\SameStaff;
use RuntimeException;

/** 上线准备（product/32 C1）：发信邮箱、第二个审核人、演练用测试企业 */
final class LaunchService
{
    public const TEST_COMPANY = 'TEST_COMPANY';

    private const FIELDS = [
        MailSettings::ITEM => ['host' => 'plain', 'port' => 'plain', 'username' => 'tail', 'password' => 'secret', 'from_address' => 'plain', 'from_name' => 'plain'],
        self::TEST_COMPANY => ['company_id' => 'plain', 'company_name' => 'plain'],
    ];

    public function __construct(
        private readonly LaunchConfigStore $store,
        private readonly MailSettings $mail,
        private readonly CompanyDirectory $companies,
    ) {}

    /** @return array<string, mixed> */
    public function present(string $item): array
    {
        $this->assertItem($item);
        $row = $this->store->row($item);
        $latest = $this->store->latest($item);
        $filled = $row !== null && ($row->candidate_rev_id !== null || $row->active_rev_id !== null);
        $fromEnv = $item === MailSettings::ITEM && ! $filled && $this->mail->fromEnv();
        $fields = [];
        foreach (self::FIELDS[$item] as $f => $how) {
            $v = (string) ($latest['values'][$f] ?? '');
            $fields[$f] = ['filled' => $v !== '', 'text' => $v === '' ? '' : ($how === 'plain' ? $v : ($how === 'secret' ? '已填写' : self::maskUser($v)))];
        }

        return [
            'item' => $item,
            'state' => match (true) {
                $filled && $latest === null, $row !== null && $row->last_test_ok !== null && ! $row->last_test_ok => 'PROBLEM',
                $filled && ($row->candidate_rev_id !== null || ! $row->enabled) => 'UNTESTED',
                $filled || $fromEnv => 'OK',
                default => 'EMPTY',
            },
            'version' => (int) ($row->version ?? 0),
            'fields' => $fields,
            'message' => $filled && $latest === null ? '这台服务器解不开已保存的资料（加密密钥不一致），请联系技术人员，或重新填写一次。'
                : ($fromEnv ? '现在用的是部署时写好的发信邮箱。在这里重新填写并测试后，以这里为准。' : ($row->last_test_message ?? null)),
            'code' => $row->last_test_code ?? null,
            'tested_at' => ($row->last_test_at ?? null) !== null ? Carbon::parse($row->last_test_at)->toIso8601String() : null,
            'updated_at' => $filled ? Carbon::parse($row->updated_at)->toIso8601String() : null,
            'updated_by_name' => $filled ? $row->updated_by_name : null,
            'pending_change' => $filled && $row->active_rev_id !== null && $row->candidate_rev_id !== null && $row->enabled,
            'disabled' => $row !== null && $row->active_rev_id !== null && ! $row->enabled,
            'hosts' => $this->store->hosts($item),
        ];
    }

    /** @param array<string, mixed> $in @return array<string, mixed> */
    public function save(string $item, int $version, #[\SensitiveParameter] array $in, int $actor, string $name): array
    {
        $this->assertItem($item);
        $this->wrap(fn () => $this->store->save($item, $version, fn (?array $old) => $item === MailSettings::ITEM ? $this->mailValues($in, $old) : $this->companyValues($in), $actor, $name));

        return $this->present($item);
    }

    /** @return array<string, mixed> */
    public function test(string $item, int $version, string $myEmail): array
    {
        $this->assertItem($item);
        $row = $this->store->row($item);
        if ($row === null || (int) $row->version !== $version) {
            throw $this->conflict();
        }
        $rev = (int) ($row->candidate_rev_id ?? $row->active_rev_id ?? 0);
        $cfg = $rev > 0 ? $this->store->revision($rev, $item) : null;
        if ($cfg === null) {
            throw new PartnerException('LAUNCH_EMPTY', '还没有填写，先填写再测试', 409);
        }
        if ($item === MailSettings::ITEM) {
            // 只发给当前登录人；账号没有真实邮箱（系统占位地址）时，发给这个发信邮箱自己。绝不接受别的收件人
            $own = filter_var($myEmail, FILTER_VALIDATE_EMAIL) !== false && ! str_ends_with(strtolower($myEmail), '.local');
            $bad = $this->mail->probe($cfg['values'], $own ? $myEmail : $cfg['values']['from_address']);
            $ok = '测试邮件已发到'.($own ? '你的邮箱' : '这个发信邮箱自己的收件箱（你的账号没有绑定邮箱）').'，请打开看看；没看到请翻一下垃圾邮件。';
        } else {
            $bad = $this->companyProblem((int) $cfg['values']['company_id']);
            $ok = '这家企业可以用来演练。';
        }
        if ($bad !== null) {
            $this->wrap(fn () => $this->store->failed($item, $version, $bad[0], $bad[1]));

            return ['passed' => false] + $this->present($item);
        }
        // 各机器同一个库、同一把密钥；本服务只有任务机（或单机）在跑，读回来能解开即生效
        $r = $this->wrap(fn () => $this->store->activate($item, $version, $rev, $ok, fn (int $id) => $this->store->revision($id, $item) === null ? '本机读不出这份资料' : null));
        $this->store->heartbeat([$item]);

        return ['passed' => $r['ok']] + $this->present($item);
    }

    /** @return array<string, mixed> */
    public function disable(string $item, int $version, int $actor, string $name): array
    {
        $this->assertItem($item);
        $this->wrap(fn () => $this->store->disable($item, $version, $actor, $name));

        return $this->present($item);
    }

    public function mailReady(): bool
    {
        return $this->store->active(MailSettings::ITEM) !== null || $this->mail->fromEnv();
    }

    /** 演练脚本用：启用中的测试企业号，没有 = 0 */
    public function testCompanyId(): int
    {
        return (int) ($this->store->active(self::TEST_COMPANY)['values']['company_id'] ?? 0);
    }

    /** @return array<string, string> 审计用，没有密码 */
    public function auditView(string $item): array
    {
        $out = [];
        $v = $this->store->latest($item)['values'] ?? [];
        foreach (self::FIELDS[$item] ?? [] as $f => $how) {
            $x = (string) ($v[$f] ?? '');
            $out[$f] = $x === '' ? '未填' : ($how === 'plain' ? $x : ($how === 'secret' ? '已填写' : self::maskUser($x)).' #'.substr(hash_hmac('sha256', $item.$f.$x, (string) config('app.key')), 0, 8));
        }

        return $out;
    }

    // ---------------- 第二个审核人 ----------------

    private static function postCode(): string
    {
        return (string) config('partner.dual_review_post', '') ?: 'PARTNER_REVIEW';
    }

    /** @return array<string, mixed> */
    public function reviewers(): array
    {
        $members = DB::table('pf_review_post_members as m')->join('pf_review_posts as p', 'p.id', '=', 'm.post_id')->where('p.code', self::postCode())
            ->orderBy('m.id')->get(['m.user_id', 'm.user_name'])->map(fn ($m) => ['user_id' => (int) $m->user_id, 'name' => (string) ($m->user_name ?: '用户 '.$m->user_id)])->all();
        $people = [];
        $system = (int) config('partner.system_operator_id', 1);
        $unknown = [];
        foreach ($members as $m) { // 同一个员工的两个账号只算一个人；没登记为员工的不能审，不算数
            if (SameStaff::problem($m['user_id']) !== null) {
                $unknown[] = $m['name'];
            } else {
                $people['s'.SameStaff::staffOf($m['user_id'])][] = $m['user_id'];
            }
        }
        $note = $unknown === [] ? '' : implode('、', $unknown).' 没有登记为平台员工或已停用，不能审核，请先到员工管理里处理。';
        $canReview = count(array_filter($people, fn (array $ids) => array_diff($ids, [$system]) !== []));
        $state = match (true) {
            $members === [] => 'EMPTY',
            ! SameStaff::available() => 'PROBLEM',
            count($people) < 2 => 'UNTESTED',
            $canReview < 1 => 'PROBLEM',
            default => 'OK',
        };

        return [
            'item' => 'REVIEWER', 'state' => $state, 'version' => 0, 'fields' => [], 'members' => $members, 'people' => count($people), 'system_operator_id' => $system,
            'message' => $members !== [] && ! SameStaff::available() ? SameStaff::message(SameStaff::UNAVAILABLE).'。' : $note.match ($state) {
                'EMPTY' => '审核岗里还没有人，退保证金这类操作现在做不了。',
                'UNTESTED' => '审核岗里能审核的只有 '.count($people).' 个人，还差 '.(2 - count($people)).' 个。同一个人的两个账号只算一个人。',
                'PROBLEM' => '审核岗里的人都是系统操作账号，它不能复核资金操作，请再加一位。',
                default => $canReview >= 2 ? '审核岗已有 '.count($people).' 个人，可以正常双人审核。'
                    : '审核岗已有 '.count($people).' 个人，其中 1 个是系统操作账号：它能发起、不能复核。系统自动发起的退款要两个人复核，建议再加 1 位。',
            },
            'updated_at' => null, 'updated_by_name' => null, 'tested_at' => null, 'code' => null, 'pending_change' => false, 'disabled' => false, 'hosts' => [],
        ];
    }

    /** 平台企业在职的管理员（含超级管理员）。读不到名单返回 null @return list<array{user_id: int, name: string, super: bool}>|null */
    public function platformAdmins(): ?array
    {
        $out = [];
        foreach ((array) config('partner.platform_company_ids') as $cid) {
            $rows = $this->companies->admins((int) $cid);
            if ($rows === null) {
                return null;
            }
            foreach ($rows as $r) {
                $out[$r['user_id']] = $r;
            }
        }

        return array_values($out);
    }

    public function addReviewer(int $userId): array
    {
        $admins = $this->platformAdmins();
        if ($admins === null) {
            throw new PartnerException('ADMINS_UNKNOWN', '现在读不到平台管理员名单，请稍后再试', 503);
        }
        $who = collect($admins)->firstWhere('user_id', $userId);
        if ($who === null) {
            throw new PartnerException('NOT_PLATFORM_ADMIN', '只能选平台企业在职的管理员', 422);
        }
        DB::transaction(function () use ($userId, $who): void {
            DB::table('pf_review_posts')->insertOrIgnore(['code' => self::postCode(), 'name' => '资金审核岗', 'status' => 'ACTIVE', 'created_at' => now(), 'updated_at' => now()]);
            $pid = (int) DB::table('pf_review_posts')->where('code', self::postCode())->lockForUpdate()->value('id');
            DB::table('pf_review_post_members')->insertOrIgnore(['post_id' => $pid, 'user_id' => $userId, 'user_name' => mb_substr($who['name'], 0, 64), 'created_at' => now(), 'updated_at' => now()]);
        });

        return $this->reviewers();
    }

    public function removeReviewer(int $userId): array
    {
        $pid = (int) DB::table('pf_review_posts')->where('code', self::postCode())->value('id');
        if (DB::table('pf_review_post_members')->where('post_id', $pid)->where('user_id', $userId)->delete() === 0) {
            throw new PartnerException('NOT_MEMBER', '这个人已经不在审核岗里，请刷新', 409);
        }

        return $this->reviewers();
    }

    // ---------------- 合作伙伴协议 ----------------

    /** 只读：协议正文在「伙伴流程」里填，这里只说还差哪几份 @return array<string, mixed> */
    public function agreements(): array
    {
        $r = AgreementText::audit();
        $list = implode('、', array_map(static fn (array $m): string => '《'.$m['title'].'》（'.$m['flow_name'].'）', $r['missing']));

        return [
            'item' => 'AGREEMENT', 'state' => $r['missing'] === [] ? 'OK' : 'EMPTY', 'version' => 0, 'fields' => [],
            'message' => $r['missing'] === [] ? ($r['total'] > 0 ? '协议正文都已经填好。' : '现在的流程里没有要签的协议。') : '还没有正文：'.$list.'。申请人走到签协议这一步会停住，补好并发布后刷新就能继续。',
            'updated_at' => null, 'updated_by_name' => null, 'tested_at' => null, 'code' => null, 'pending_change' => false, 'disabled' => false, 'hosts' => [],
        ];
    }

    // ---------------- 校验 ----------------

    /** @return array<string, string> */
    private function mailValues(#[\SensitiveParameter] array $in, #[\SensitiveParameter] ?array $old): array
    {
        $g = fn (string $k): string => is_scalar($in[$k] ?? null) ? trim((string) $in[$k]) : '';
        $v = ['host' => strtolower($g('host')), 'port' => $g('port') ?: '465', 'from_address' => $g('from_address'), 'from_name' => $g('from_name')];
        foreach (['username', 'password'] as $f) { // 留空 / 掩码原样交回 = 不改
            $v[$f] = $g($f) === '' || str_contains($g($f), '•') ? (string) ($old[$f] ?? '') : $g($f);
        }
        $err = [];
        if (preg_match('/^(?=.{4,200}$)[a-z0-9]([a-z0-9\-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9\-]*[a-z0-9])?)+$/', $v['host']) !== 1 || (app()->isProduction() && filter_var($v['host'], FILTER_VALIDATE_IP) !== false)) {
            $err['host'] = '请填写发信服务器地址，例如 smtp.exmail.qq.com';
        }
        if (! in_array($v['port'], ['465', '587'], true) && ! (! app()->isProduction() && ctype_digit($v['port']))) {
            $err['port'] = '端口只能是 465 或 587（都是加密端口）';
        }
        foreach (['username' => '登录邮箱', 'password' => '授权码'] as $f => $label) {
            if ($v[$f] === '' || strlen($v[$f]) > 200 || preg_match('/[\x00-\x1f]/', $v[$f]) === 1) {
                $err[$f] = '请填写'.$label;
            }
        }
        if (filter_var($v['from_address'], FILTER_VALIDATE_EMAIL) === false) {
            $err['from_address'] = '发件人要填一个邮箱地址，一般和登录邮箱相同';
        }
        if ($v['from_name'] === '' || mb_strlen($v['from_name']) > 40 || preg_match('/[\x00-\x1f<>"]/', $v['from_name']) === 1) {
            $err['from_name'] = '请填写发件人名称（40 字以内），收件人会看到它';
        }
        // 换了服务器或账号却没重新填授权码：不能把旧密码发给新服务器
        if ($old !== null && ! isset($err['password']) && $v['password'] === $old['password'] && $g('password') === '' && ($v['host'] !== $old['host'] || $v['username'] !== $old['username'])) {
            $err['password'] = '换了服务器或登录邮箱，请重新填写授权码';
        }
        $this->fail($err);

        return $v;
    }

    /** @return array<string, string> */
    private function companyValues(array $in): array
    {
        $id = is_scalar($in['company_id'] ?? null) && preg_match('/^[1-9]\d{0,9}$/', (string) $in['company_id']) === 1 ? (int) $in['company_id'] : 0;
        $bad = $id === 0 ? ['', '请填写企业编号（数字）'] : $this->companyProblem($id);
        $this->fail($bad === null ? [] : ['company_id' => $bad[1]]);

        return ['company_id' => (string) $id, 'company_name' => (string) ($this->companies->company($id)['name'] ?? '')];
    }

    /** @return array{0: string, 1: string}|null */
    private function companyProblem(int $id): ?array
    {
        if (in_array($id, array_map('intval', (array) config('partner.platform_company_ids')), true)) {
            return ['IS_PLATFORM', '不能用平台自己的企业来演练，请另建一家测试企业'];
        }
        if (! $this->companies->enabled()) {
            return ['DIRECTORY_OFF', '现在读不到企业名单，请稍后再试'];
        }
        $c = $this->companies->company($id);
        if ($c === null) {
            return ['NOT_FOUND', '没有找到这家企业，请核对编号'];
        }

        return $c['status'] !== null && ! in_array(strtolower($c['status']), ['active', '1', 'normal'], true) ? ['NOT_ACTIVE', '这家企业不是正常使用状态，请换一家'] : null;
    }

    /** @param array<string, string> $err */
    private function fail(array $err): void
    {
        if ($err !== []) {
            throw new PartnerException('LAUNCH_INVALID', '有内容需要修改', 422, ['errors' => $err]);
        }
    }

    private static function maskUser(string $v): string
    {
        return str_contains($v, '@') ? mb_substr($v, 0, 2).'••••'.strstr($v, '@') : LaunchConfigStore::mask($v);
    }

    private function assertItem(string $item): void
    {
        if (! isset(self::FIELDS[$item])) {
            throw PartnerException::notFound('没有这一项');
        }
    }

    private function conflict(): PartnerException
    {
        return new PartnerException(LaunchConfigStore::CONFLICT, '刚才有别人改过这一项，页面上的内容已经旧了，请刷新后再操作', 409);
    }

    private function wrap(callable $fn): mixed
    {
        try {
            return $fn();
        } catch (PartnerException $e) {
            throw $e;
        } catch (RuntimeException $e) {
            throw $e->getMessage() === LaunchConfigStore::CONFLICT ? $this->conflict() : $e;
        }
    }
}
