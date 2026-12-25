<?php

namespace App\Release;

use App\Ops\OpsDownstream;
use App\Ops\OpsIdentity;
use App\Support\CustopsException;
use App\Support\Times;
use Illuminate\Support\Facades\DB;

/**
 * 到期与数据释放的双人审批（契约 67 §7）。规则、名单、运行状态都在计费服务里，这里只管「谁提的、谁批的」。
 *
 *  - 发起人和批准人必须是两名员工；认不出是谁就不让批。「双人复核临时放开」对这里不起作用。
 *  - 同一类同时只能有一张待批。
 *  - 批准时调计费，用单号去重；没收到结果的单子停在 executing，可以再点一次批准，不会重复执行。
 */
final class ReleaseChangeService
{
    public const KINDS = ['rule', 'batch', 'resume'];

    private const TITLES = ['rule' => '修改到期与数据释放规则', 'batch' => '放行一批数据清除', 'resume' => '恢复自动处理'];

    private const EFFECTS = [
        'rule' => '通过后立即对今后新到期的企业生效；正在缓冲或已停用的，截止日只会变晚，不会变早。',
        'batch' => '通过后 48 小时内会彻底清除名单里企业的数据，清除后找不回来。请逐家核对。',
        'resume' => '通过后恢复每天的自动处理：提醒、到日停用、出待清除名单。',
    ];

    public function __construct(private readonly OpsDownstream $down)
    {
    }

    /** @param array<string, mixed> $in @param array{user_id: int, staff_id: int|null} $who @return array<string, mixed> */
    public function submit(array $in, array $who): array
    {
        self::known($who);
        $kind = (string) $in['kind'];
        $row = ['kind' => $kind, 'base_version' => 0, 'batch_id' => null, 'config' => null, 'preview' => null];
        if ($kind === 'rule') {
            $config = $in['config'] ?? null;
            if (! is_array($config) || $config === []) {
                throw new CustopsException('RELEASE_RULE_RANGE', '没有要改的设置', 422);
            }
            $active = (int) ($this->ask('GET', '/rules')['active']['version'] ?? 0);
            if ((int) ($in['base_version'] ?? -1) !== $active) {
                throw new CustopsException('STALE_VERSION', '规则在这期间改过了，请刷新后重新编辑', 409);
            }
            $p = $this->ask('POST', '/rules/preview', ['config' => $config]);
            $diff = (array) ($p['diff'] ?? []);
            if ($diff === []) {
                throw new CustopsException('RELEASE_NO_CHANGE', '和现在的规则一样，没有要改的', 422);
            }
            $row = ['base_version' => $active, 'config' => json_encode($config, JSON_UNESCAPED_UNICODE), 'preview' => json_encode($p, JSON_UNESCAPED_UNICODE)] + $row;
        } elseif ($kind === 'batch') {
            $id = (int) ($in['batch_id'] ?? 0);
            $b = collect((array) ($this->ask('GET', '/batches', ['kind' => 'PURGE', 'status' => 'DRAFT', 'per_page' => 100])['items'] ?? []))->firstWhere('id', $id);
            if (! is_array($b)) {
                throw new CustopsException('RELEASE_STATE', '这个批次不在待批准状态', 409);
            }
            $diff = array_map(static fn (array $i): array => ['key' => 'company:'.$i['company_id'], 'label' => (string) $i['company_name'], 'kind' => 'value', 'before' => '数据保留中', 'after' => '彻底清除'], (array) $b['items']);
            $row = ['batch_id' => $id, 'preview' => json_encode(['batch_no' => $b['batch_no'], 'items' => $b['items']], JSON_UNESCAPED_UNICODE)] + $row;
        } else {
            $r = $this->ask('GET', '/runtime');
            if (! ($r['paused'] ?? false) && ($r['clock_alert'] ?? null) === null) {
                throw new CustopsException('RELEASE_STATE', '现在没有暂停，不用恢复', 409);
            }
            $diff = [['key' => 'paused', 'label' => '自动处理', 'kind' => 'value', 'before' => ($r['paused'] ?? false) ? '已暂停' : (string) $r['clock_alert'], 'after' => '运行']];
        }

        $id = DB::transaction(static function () use ($row, $diff, $in, $who): int {
            if (DB::table('cs_release_requests')->where('kind', $row['kind'])->whereIn('status', ['pending', 'executing'])->lockForUpdate()->exists()) {
                throw new CustopsException('CHANGE_PENDING', '已经有一张同类的单子在等批准，请先处理它', 409);
            }
            $now = Times::db(Times::now());

            return (int) DB::table('cs_release_requests')->insertGetId($row + [
                'diff' => json_encode($diff, JSON_UNESCAPED_UNICODE), 'reason' => mb_substr((string) $in['reason'], 0, 500), 'status' => 'pending',
                'submitted_by' => $who['user_id'], 'submitted_by_staff' => $who['staff_id'], 'submitted_at' => $now, 'created_at' => $now, 'updated_at' => $now,
            ]);
        });

        return $this->find($id, $who);
    }

    /** @param array{user_id: int, staff_id: int|null} $who @return array<string, mixed> */
    public function approve(int $id, string $note, array $who): array
    {
        self::known($who);
        $now = Times::db(Times::now());
        $r = DB::transaction(static function () use ($id, $note, $who, $now): object {
            $r = self::lock($id);
            if (! in_array($r->status, ['pending', 'executing'], true)) {
                throw new CustopsException('CHANGE_NOT_PENDING', '这张单子已经处理过了', 409);
            }
            self::notSelf($r, $who, '不能批准自己发起的，请另一位员工处理');
            DB::table('cs_release_requests')->where('id', $id)->update(['status' => 'executing', 'reviewed_by' => $who['user_id'], 'reviewed_by_staff' => $who['staff_id'],
                'reviewed_at' => $now, 'review_note' => $note === '' ? null : mb_substr($note, 0, 500), 'updated_at' => $now]);

            return $r;
        });

        $body = ['request_id' => $id, 'submitted_by' => (int) $r->submitted_by, 'approved_by' => $who['user_id'], 'reason' => (string) $r->reason];
        $res = match ($r->kind) {
            'rule' => $this->down->call('billing_release', 'POST', '/rules/apply', $body + ['base_version' => (int) $r->base_version, 'config' => json_decode((string) $r->config, true)]),
            'batch' => $this->down->call('billing_release', 'POST', '/batches/'.(int) $r->batch_id.'/approve', $body),
            default => $this->down->call('billing_release', 'POST', '/resume', $body),
        };
        $upd = match (true) {
            $res['ok'] => ['status' => 'approved', 'last_error' => null],
            // 不知道成没成：停在这里，再点一次批准会用同一个单号重试
            $res['unknown'] => ['last_error' => '没收到结果，请再批准一次'],
            // 明确没成：放回待批准
            default => ['status' => 'pending', 'reviewed_by' => null, 'reviewed_by_staff' => null, 'reviewed_at' => null, 'review_note' => null, 'last_error' => mb_substr($res['message'], 0, 300)],
        };
        DB::table('cs_release_requests')->where('id', $id)->where('status', 'executing')->update($upd + ['updated_at' => Times::db(Times::now())]);
        if (! $res['ok']) {
            throw self::fail($res);
        }

        return $this->find($id, $who);
    }

    /** @param array{user_id: int, staff_id: int|null} $who @return array<string, mixed> */
    public function reject(int $id, string $reason, array $who): array
    {
        self::known($who);

        return $this->close($id, 'rejected', $reason, $who, static fn (object $r) => self::notSelf($r, $who, '不能拒绝自己发起的；不想要了请撤回'));
    }

    /** @param array{user_id: int, staff_id: int|null} $who @return array<string, mixed> */
    public function withdraw(int $id, string $reason, array $who): array
    {
        return $this->close($id, 'withdrawn', $reason, $who, static function (object $r) use ($who): void {
            if (! self::same($r, $who)) {
                throw new CustopsException('NOT_REQUESTER', '只有发起人可以撤回', 403);
            }
        });
    }

    /** @return array{items: list<array<string, mixed>>, pending_count: int} */
    public function list(string $status, int $limit, array $who): array
    {
        $open = ['pending', 'executing'];
        $q = DB::table('cs_release_requests');
        if ($status === 'pending') {
            $q->whereIn('status', $open);
        } elseif ($status === 'history') {
            $q->whereNotIn('status', $open);
        }

        return ['items' => $q->orderByDesc('id')->limit($limit)->get()->map(fn (object $r): array => $this->present($r, $who))->all(),
            'pending_count' => DB::table('cs_release_requests')->whereIn('status', $open)->count()];
    }

    /** 等批准的规则单（设置页顶部提示用） @return array<string, mixed>|null */
    public function pendingRule(array $who): ?array
    {
        $r = DB::table('cs_release_requests')->where('kind', 'rule')->whereIn('status', ['pending', 'executing'])->first();

        return $r === null ? null : $this->present($r, $who);
    }

    /** 调计费；不成功就把它的错误原样抛出去 @param array<string, mixed> $body @return array<string, mixed> */
    public function ask(string $method, string $path, array $body = []): array
    {
        $r = $this->down->call('billing_release', $method, $path, $body);

        return $r['ok'] ? (array) $r['data'] : throw self::fail($r);
    }

    /** @param array<string, mixed> $r */
    private static function fail(array $r): CustopsException
    {
        return new CustopsException((string) $r['code'], $r['message'] !== '' ? (string) $r['message'] : '计费服务没有办成', $r['unknown'] || $r['http'] < 400 ? 503 : (int) $r['http'], $r['data']);
    }

    private function close(int $id, string $status, string $reason, array $who, \Closure $check): array
    {
        DB::transaction(static function () use ($id, $status, $reason, $who, $check): void {
            $r = self::lock($id);
            // executing 的可能已经生效，不能再拒绝或撤回
            if ($r->status !== 'pending') {
                throw new CustopsException('CHANGE_NOT_PENDING', '这张单子已经处理过了', 409);
            }
            $check($r);
            $now = Times::db(Times::now());
            DB::table('cs_release_requests')->where('id', $id)->update(['status' => $status, 'reviewed_by' => $status === 'rejected' ? $who['user_id'] : null,
                'reviewed_by_staff' => $status === 'rejected' ? $who['staff_id'] : null, 'reviewed_at' => $now, 'review_note' => $reason === '' ? null : mb_substr($reason, 0, 500), 'updated_at' => $now]);
        });

        return $this->find($id, $who);
    }

    private function find(int $id, array $who): array
    {
        return $this->present(DB::table('cs_release_requests')->where('id', $id)->first(), $who);
    }

    private static function lock(int $id): object
    {
        return DB::table('cs_release_requests')->where('id', $id)->lockForUpdate()->first() ?? throw new CustopsException('CHANGE_NOT_FOUND', '没有这张单子', 404);
    }

    private static function same(object $r, array $who): bool
    {
        return OpsIdentity::samePerson($r->submitted_by_staff === null ? null : (int) $r->submitted_by_staff, (int) $r->submitted_by, $who['staff_id'], $who['user_id']);
    }

    private static function notSelf(object $r, array $who, string $message): void
    {
        if (self::same($r, $who)) {
            throw new CustopsException('TWO_PERSON_REQUIRED', $message, 403);
        }
    }

    /** 要靠员工号判断是不是两个人，认不出就不让做 */
    private static function known(array $who): void
    {
        if (($who['staff_id'] ?? null) === null) {
            throw new CustopsException('OPS_UNAVAILABLE', '认不出你的员工身份，暂时不能做这个操作', 503);
        }
    }

    /** 和「规则变更」同一种返回形状（X4 ReviewChange） @return array<string, mixed> */
    private function present(object $r, array $who): array
    {
        $diff = (array) json_decode((string) $r->diff, true);
        $open = in_array($r->status, ['pending', 'executing'], true);
        $mine = self::same($r, $who);
        $preview = json_decode((string) $r->preview, true);

        return [
            'id' => (int) $r->id, 'status' => $open ? 'pending' : $r->status, 'title' => self::TITLES[$r->kind],
            'summary' => match ($r->kind) {
                'rule' => '改 '.count($diff).' 项（基准 v'.$r->base_version.'）',
                'batch' => ($preview['batch_no'] ?? '').'，共 '.count($diff).' 家',
                default => '',
            }.($open && $r->last_error !== null ? '。上次批准没有成功：'.$r->last_error : ''),
            'effect' => self::EFFECTS[$r->kind], 'subject' => ['type' => 'data_release_'.$r->kind, 'id' => $r->kind === 'batch' ? (string) $r->batch_id : $r->kind, 'label' => '到期与数据释放'],
            'note' => $r->reason,
            'requested_by' => (int) $r->submitted_by, 'requested_by_name' => null, 'requested_at' => Times::iso($r->submitted_at), 'requested_by_me' => $mine,
            'reviewed_by' => $r->reviewed_by === null ? null : (int) $r->reviewed_by, 'reviewed_by_name' => null, 'reviewed_at' => Times::iso($r->reviewed_at), 'review_note' => $r->review_note,
            'diff' => $diff,
            'actions' => ['approve' => $open && ! $mine, 'reject' => $r->status === 'pending' && ! $mine, 'withdraw' => $r->status === 'pending' && $mine],
            'meta' => ['kind' => $r->kind, 'base_version' => (int) $r->base_version, 'batch_id' => $r->batch_id === null ? null : (int) $r->batch_id, 'raw_status' => $r->status, 'preview' => $preview],
        ];
    }
}
