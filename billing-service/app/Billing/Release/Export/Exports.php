<?php

namespace App\Billing\Release\Export;

use App\Billing\Jdy2Notify;
use App\Billing\Release\Day;
use App\Billing\Release\Events;
use App\Billing\Release\ReleaseCases;
use App\Billing\Release\ReleaseGates;
use App\Billing\Release\ReleaseRules;
use App\Billing\Release\Switches;
use App\Billing\SubscriptionService;
use App\Billing\Support\BillingException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Jdy2\Release\Export\Fs;

/**
 * 客户整包导出：谁能发起、发起、看、取消、记下载（契约 67 §18）。真正做的是 ExportRunner。
 * 一次会拿走整家企业的数据，所以每一条查询都带企业号，别家的编号一律当不存在。
 */
class Exports
{
    public const LIVE = ['QUEUED', 'RUNNING'];

    public const WINDOW_DAYS = 7;

    public const MAX = 3;

    /** 到期前多少天起可以导出 */
    private const BEFORE_DAYS = 30;

    public const CHUNK = 8388608;

    private const GONE = '数据已经在清除或已清除，不能再导出';

    public function __construct(
        private readonly ReleaseCases $cases,
        private readonly ReleaseRules $rules,
        private readonly SubscriptionService $subscriptions,
        private readonly ReleaseGates $gates,
    ) {}

    /** 这家现在在哪个阶段；null = 不归到期规则管（没买过、已续费……） */
    public function stage(int $cid): ?string
    {
        if ($this->rules->active() === null) {
            return null;
        }
        $c = $this->cases->current($cid);
        if ($c !== null && in_array($c->status, ['PURGING', 'PURGED'], true)) {
            return 'GONE';
        }
        $sub = $this->subscriptions->find($cid);
        $paid = $sub !== null && $sub->edition_code !== 'FREE' && ($sub->expires_at === null || Day::at($sub->expires_at)->gt(Day::now()));
        if ($c === null || $paid) {
            if ($sub === null || $sub->expires_at === null || ! $this->cases->inScope($sub)) {
                return null;
            }
            $left = Day::until(Day::of($sub->expires_at));

            return $left >= 0 && $left <= self::BEFORE_DAYS ? 'UPCOMING' : null;
        }

        return $c->status === 'KEPT' && ! Switches::freeze() ? null : $c->status;
    }

    /**
     * @return array{visible: bool, can: bool, reason: ?string, has_items: bool}
     */
    public function state(int $cid, string $role): array
    {
        $no = ['visible' => false, 'can' => false, 'reason' => null, 'has_items' => false];
        if (! Switches::enabled() || ! $this->gates->exportOpen()) {
            return $no;
        }
        $stage = $this->stage($cid);
        $has = self::open($cid) > 0;   // 在做的也算：做到一半续费了，仍要能看、能取消、能下载
        if ($stage === null && ! $has) {
            return $no;
        }
        $reason = match (true) {
            $role !== 'super_admin' => 'EXPORT_FORBIDDEN',
            $stage === 'GONE' => 'COMPANY_RELEASED',
            $stage === null => 'EXPORT_NOT_NEEDED',
            DB::table('rel_exports')->where('active_key', $cid)->exists() => 'EXPORT_RUNNING',
            $this->used($cid) >= self::MAX => 'EXPORT_LIMIT',
            default => null,
        };

        return ['visible' => true, 'can' => $reason === null, 'reason' => $reason, 'has_items' => $has && $role === 'super_admin'];
    }

    /** 能不能看这个功能；不能就当没有这个接口 @return array{visible: bool, can: bool, reason: ?string, has_items: bool} */
    public function mustSee(int $cid, string $role): array
    {
        $s = $this->state($cid, $role);
        if (! $s['visible']) {
            throw BillingException::notFound('没有这个功能');
        }
        if ($role !== 'super_admin') {
            throw self::refuse('EXPORT_FORBIDDEN');
        }

        return $s;
    }

    /** @return array<string, mixed> */
    public function index(int $cid, string $role): array
    {
        $s = $this->mustSee($cid, $role);

        return ['can' => $s['can'], 'reason' => $s['reason'], 'limit' => ['used' => $this->used($cid), 'max' => self::MAX, 'window_days' => self::WINDOW_DAYS],
            'excludes' => Excludes::now(),
            'items' => DB::table('rel_exports')->where('company_id', $cid)->orderByDesc('id')->limit(10)->get()->map(fn (object $e): array => $this->present($e, false))->all()];
    }

    /** @return array{array<string, mixed>, bool} [记录, 是不是新发起的] */
    public function start(int $cid, int $uid, string $role, string $idem, ?string $ip): array
    {
        $this->mustSee($cid, $role);
        $old = fn (): ?object => DB::table('rel_exports')->where('company_id', $cid)->where('requested_by', $uid)->where('idem_key', $idem)->first();
        if (($e = $old()) !== null) {
            return [$this->present($e, false), false];
        }
        try {
            $id = DB::transaction(function () use ($cid, $uid, $role, $idem, $ip): int {
                // 同一家两人同时点：锁住这家的订阅行，后到的重新数一遍
                DB::table('subscriptions')->where('company_id', $cid)->lockForUpdate()->first();
                $s = $this->state($cid, $role);
                if (! $s['can']) {
                    throw self::refuse($s['reason'] ?? 'EXPORT_FORBIDDEN');
                }

                return (int) DB::table('rel_exports')->insertGetId([
                    'company_id' => $cid, 'active_key' => $cid, 'requested_by' => $uid, 'idem_key' => $idem, 'ip' => $ip === null ? null : mb_substr($ip, 0, 64),
                    'dir' => 'e'.$cid.'-'.Str::lower(Str::random(24)), 'status' => 'QUEUED', 'excludes' => json_encode(Excludes::now(), JSON_UNESCAPED_UNICODE), 'created_at' => now(), 'updated_at' => now(),
                ]);
            });
        } catch (UniqueConstraintViolationException) {
            return ($e = $old()) !== null ? [$this->present($e, false), false] : throw self::refuse('EXPORT_RUNNING');
        }
        $e = $this->row($id);
        $this->log($e, 'EXPORT_START', null, 'QUEUED', ['ip' => $ip], 'user:'.$uid);
        Jdy2Notify::send($cid, [], true, '有人发起了整包导出', '企业的全部数据正在打包，发起人是超级管理员（用户编号 '.$uid.'），时间 '.Day::now()->format('Y-m-d H:i').($ip ? '，IP '.$ip : '').'。如果不是你们自己操作的，请马上到费用中心取消，并修改密码。',
            '/plan-center', 'release-export:'.$id.':start', '整包导出', 'important');

        return [$this->present($e, false), true];
    }

    /** @return array<string, mixed> */
    public function show(int $cid, string $role, int $id): array
    {
        $this->mustSee($cid, $role);

        return $this->present($this->own($cid, $id), true);
    }

    /** @return array<string, mixed> */
    public function cancel(int $cid, int $uid, string $role, int $id, ?string $ip): array
    {
        $this->mustSee($cid, $role);
        $e = $this->own($cid, $id);
        $done = DB::table('rel_exports')->where('id', $id)->whereIn('status', self::LIVE)->update(['status' => 'CANCELLED', 'active_key' => null, 'finished_at' => now(), 'updated_at' => now()]);
        if ($done === 0) {
            $e = $this->row($id);
            if ($e->status !== 'CANCELLED') {
                throw BillingException::conflict('EXPORT_NOT_READY', '已经做完了，不能取消');
            }

            return $this->present($e, false);
        }
        $this->log($e, 'EXPORT_CANCEL', $e->status, 'CANCELLED', ['ip' => $ip], 'user:'.$uid);
        $this->wipe($e);

        return $this->present($this->row($id), false);
    }

    /** 下载前的核对 @return array{object, object, string} [导出, 分卷, 文件] */
    public function part(int $cid, string $role, int $id, int $no): array
    {
        $this->mustSee($cid, $role);
        $e = $this->own($cid, $id);
        if ($this->stage($cid) === 'GONE') {
            throw self::refuse('COMPANY_RELEASED');
        }
        if ($e->status === 'EXPIRED' || ($e->status === 'READY' && Day::at($e->expires_at)->lte(Day::now()))) {
            throw self::refuse('EXPORT_EXPIRED');
        }
        if ($e->status !== 'READY') {
            throw self::refuse('EXPORT_NOT_READY');
        }
        $p = DB::table('rel_export_parts')->where('export_id', $id)->where('no', $no)->first() ?? throw BillingException::notFound('没有这一卷');
        $file = self::root().'/'.$e->dir.'/'.$p->path;
        if (! is_file($file) || filesize($file) !== (int) $p->bytes) {
            throw new BillingException('EXPORT_NOT_READY', '这一卷暂时取不到，请稍后再试', 503);
        }

        return [$e, $p, $file];
    }

    /** 分段取的，同一个人同一卷 1 小时内算一次，后面的只累加字节数；换了 IP 另记一次 */
    public function downloaded(object $e, object $p, int $uid, ?string $ip, int $bytes): void
    {
        $new = DB::transaction(static function () use ($e, $p, $uid, $ip, $bytes): bool {
            DB::table('rel_export_parts')->where('id', $p->id)->lockForUpdate()->first();
            $d = DB::table('rel_export_downloads')->where('export_id', $e->id)->where('no', $p->no)->where('user_id', $uid)
                ->when($ip === null, static fn ($q) => $q->whereNull('ip'), static fn ($q) => $q->where('ip', $ip))->where('started_at', '>', now()->subHour())->orderByDesc('id')->first();
            if ($d !== null) {
                DB::table('rel_export_downloads')->where('id', $d->id)->update(['bytes' => $d->bytes + $bytes, 'requests' => $d->requests + 1, 'last_at' => now()]);

                return false;
            }
            DB::table('rel_export_downloads')->insert(['export_id' => $e->id, 'no' => $p->no, 'user_id' => $uid, 'ip' => $ip, 'bytes' => $bytes, 'requests' => 1, 'started_at' => now(), 'last_at' => now()]);
            DB::table('rel_export_parts')->where('id', $p->id)->update(['downloads' => DB::raw('downloads + 1'), 'last_download_at' => now()]);

            return true;
        });
        if ($new) {
            $this->log($e, 'EXPORT_DOWNLOAD', null, null, ['no' => (int) $p->no, 'ip' => $ip], 'user:'.$uid);
        }
    }

    /** 正在做，或做好了还没到期的 */
    public static function open(int $cid): int
    {
        return DB::table('rel_exports')->where('company_id', $cid)->where(static fn ($w) => $w->whereIn('status', self::LIVE)
            ->orWhere(static fn ($x) => $x->where('status', 'READY')->where('expires_at', '>', now())))->count();
    }

    /** 平台看的 @return list<array<string, mixed>> */
    public function platformList(?int $cid): array
    {
        return DB::table('rel_exports')->when($cid, static fn ($q) => $q->where('company_id', $cid))->orderByDesc('id')->limit(100)->get()
            ->map(fn (object $e): array => ['company_id' => (int) $e->company_id, 'requested_by' => (int) $e->requested_by, 'ip' => $e->ip, 'tries' => (int) $e->tries, 'error_code' => $e->error,
                'downloads' => DB::table('rel_export_downloads')->where('export_id', $e->id)->orderByDesc('id')->limit(50)->get()->map(static fn (object $d): array => ['no' => (int) $d->no, 'user_id' => (int) $d->user_id, 'ip' => $d->ip, 'bytes' => (int) $d->bytes, 'at' => Day::iso($d->started_at)])->all()]
                + $this->present($e, false))->all();
    }

    /** @param array<string, mixed> $detail */
    public function log(object $e, string $action, ?string $from, ?string $to, array $detail = [], string $actor = 'system'): void
    {
        $c = $this->cases->current((int) $e->company_id);
        Events::add($c === null ? 0 : (int) $c->id, $action, $from, $to, ['company_id' => (int) $e->company_id, 'export_id' => (int) $e->id] + array_filter($detail, static fn (mixed $v): bool => $v !== null), $actor);
    }

    /** 立即删掉已写的文件。程序正在写的话先立个「停」，它停下来自己删 */
    public function wipe(object $e): void
    {
        $dir = self::root().'/'.$e->dir;
        if (self::root() === '' || preg_match('/^e\d+-[a-z0-9]{24}$/', (string) $e->dir) !== 1 || ! is_dir($dir)) {
            return;
        }
        @touch($dir.'/stop');
        $h = @fopen(self::root().'/.runner.lock', 'c');
        if ($h !== false && flock($h, LOCK_EX | LOCK_NB)) {
            Fs::remove($dir);
            flock($h, LOCK_UN);
        }
        if ($h !== false) {
            fclose($h);
        }
    }

    public static function root(): string
    {
        return rtrim((string) config('release.export.dir'), '/');
    }

    public function row(int $id): object
    {
        return DB::table('rel_exports')->where('id', $id)->first() ?? throw BillingException::notFound('没有这次导出');
    }

    public static function refuse(string $code): BillingException
    {
        [$status, $text] = match ($code) {
            'EXPORT_FORBIDDEN' => [403, '只有企业超级管理员本人能导出整包数据'],
            'EXPORT_RUNNING' => [409, '已经有一次导出在做了，请等它做完或先取消'],
            'EXPORT_LIMIT' => [429, self::WINDOW_DAYS.' 天内最多导出 '.self::MAX.' 次，请过几天再来'],
            'EXPORT_NOT_READY' => [409, '还没有做好，请稍后再下载'],
            'EXPORT_EXPIRED' => [410, '这次导出已过期，请重新发起'],
            'EXPORT_NOT_NEEDED' => [409, '企业现在正常使用中，不需要整包导出；之前做好的仍可下载'],
            'COMPANY_RELEASED' => [410, self::GONE],
            default => [428, '请先用短信验证码确认是你本人'],
        };

        return new BillingException($code, $text, $status);
    }

    /** 失败的不算；取消的算（不然可以反复发起再取消，让机器一直白干） */
    private function used(int $cid): int
    {
        $all = static fn () => DB::table('rel_exports')->where('company_id', $cid)->where('status', '!=', 'FAILED');
        $n = $all()->where('created_at', '>', now()->subDays(self::WINDOW_DAYS))->count();
        // 导出内容补齐之前导过的，补齐之后第一次重新导出不算次数（契约 67 §18.11）
        $full = DB::table('rel_runtime')->where('id', 1)->value('export_full_at');
        if ($n > 0 && $full !== null && $all()->where('created_at', '<', $full)->whereIn('status', ['READY', 'EXPIRED'])->exists()) {
            $first = $all()->where('created_at', '>=', $full)->orderBy('id')->value('created_at');
            $n -= $first !== null && Day::at($first)->gt(Day::now()->subDays(self::WINDOW_DAYS)) ? 1 : 0;
        }

        return $n;
    }

    /** 别家的编号当不存在，不说「没有权限」 */
    private function own(int $cid, int $id): object
    {
        return DB::table('rel_exports')->where('id', $id)->where('company_id', $cid)->first() ?? throw BillingException::notFound('没有这次导出');
    }

    /** @return array<string, mixed> */
    private function present(object $e, bool $chunks): array
    {
        $counts = (array) json_decode((string) $e->counts, true);
        $expired = $e->status === 'READY' && Day::at($e->expires_at)->lte(Day::now());
        $status = $expired ? 'EXPIRED' : $e->status;

        return [
            'id' => (int) $e->id, 'status' => $status,
            'progress' => ['done' => (int) $e->progress, 'total' => 100, 'step' => $e->step === '' ? null : $e->step],
            'cutoff_at' => Day::iso($e->cutoff_at), 'created_at' => Day::iso($e->created_at), 'finished_at' => Day::iso($e->finished_at), 'expires_at' => Day::iso($e->expires_at),
            'total_bytes' => (int) $e->total_bytes,
            'counts' => ['forms' => (int) ($counts['forms'] ?? 0), 'records' => (int) ($counts['records'] ?? 0), 'files' => (int) ($counts['files'] ?? 0), 'missing' => (int) ($counts['missing'] ?? 0)],
            'excludes' => Excludes::of($e),
            'chunk_bytes' => self::CHUNK,
            'parts' => $status !== 'READY' ? [] : DB::table('rel_export_parts')->where('export_id', $e->id)->orderBy('no')->get()
                ->map(static fn (object $p): array => ['no' => (int) $p->no, 'bytes' => (int) $p->bytes, 'sha256' => $p->sha256] + ($chunks ? ['chunks' => json_decode($p->chunks, true)] : []) + ['downloads' => (int) $p->downloads])->all(),
            'error' => match (true) {
                $e->status === 'FAILED' => '这次没有做成，不算次数，请重新发起；一直不成请联系客服',
                $e->status === 'QUEUED' && $e->error === 'SPACE' => '正在排队，平台处理后会自动开始',
                default => null,
            },
        ];
    }
}
