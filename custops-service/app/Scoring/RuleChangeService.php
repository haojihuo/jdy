<?php

namespace App\Scoring;

use App\Support\CustopsException;
use App\Support\StaffReview;
use App\Support\Times;
use Illuminate\Support\Facades\DB;

/**
 * 评分规则变更待审单（契约 23 E2；接口与返回形状按 product/admin-handoff/X4-双审组件.md §1 定稿）。
 *   提交（submit）：校验 + 补全规则、算逐项 diff 与试算分布，存 pending；同一时刻只允许一张 pending（409 CHANGE_PENDING）。
 *   复核（approve）：必须是另一位平台管理员（403 TWO_PERSON_REQUIRED）；提交时的基准版本必须仍是生效版本（409 STALE_VERSION，单子保持 pending）；
 *                   通过即在同一事务里生成新版本并生效（旧版本 retired），随后按新规则重算快照评分。
 *   拒绝（reject）：另一位平台管理员，必须写原因（422 REASON_REQUIRED）。撤回（withdraw）：只有提交人自己（403 NOT_REQUESTER）。
 * 回滚 = 以历史版本的规则为内容提交一张 kind=rollback 的单，同样要复核。
 */
final class RuleChangeService
{
    public function __construct(private readonly RuleRepository $rules, private readonly Rescorer $rescorer)
    {
    }

    /**
     * @param array<string, mixed>|null $config 要改的项（可只给改动项）；回滚时为 null
     * @return array<string, mixed> 待审单（present 形状）
     */
    public function submit(int $userId, ?array $config, ?int $rollbackTo, int $baseVersion, string $title, string $reason): array
    {
        $active = $this->rules->active();
        if ($baseVersion !== $active['version']) {
            throw new CustopsException('STALE_VERSION', '生效规则已经变了（现在是 v'.$active['version'].'），请刷新后重新编辑', 409);
        }
        if ($rollbackTo !== null) {
            $target = $this->rules->find($rollbackTo);
            if ($target === null) {
                throw new CustopsException('NOT_FOUND', '没有这个规则版本', 404);
            }
            if ($rollbackTo === $active['version']) {
                throw new CustopsException('VALIDATION_FAILED', '这个版本就是当前生效的版本', 422, ['errors' => ['rollback_to' => ['已是生效版本']]]);
            }
            $normalized = RuleSet::normalize((array) $target['config']);
            $kind = 'rollback';
            $title = $title !== '' ? $title : '回滚到 v'.$rollbackTo;
        } else {
            $normalized = RuleSet::normalize((array) $config, $active['config']);
            $kind = 'update';
        }
        $diff = RuleSet::diff($active['config'], $normalized);
        if ($diff === []) {
            throw new CustopsException('NO_CHANGE', '和当前生效的规则完全一样，不用提交', 422);
        }
        $preview = $this->rescorer->count() <= (int) config('custops.score.rescore_limit', 5000)
            ? $this->summary($this->rescorer->preview($normalized, $active['version'] + 1)) : null;
        StaffReview::assertRequester($userId);
        $now = Times::db(Times::now());

        $id = DB::transaction(function () use ($kind, $active, $rollbackTo, $title, $normalized, $diff, $preview, $reason, $userId, $now): int {
            if (DB::table('cs_score_rule_changes')->where('status', 'pending')->lockForUpdate()->exists()) {
                throw new CustopsException('CHANGE_PENDING', '已有一张待复核的规则变更，请先处理它（复核、拒绝或撤回）', 409);
            }

            return (int) DB::table('cs_score_rule_changes')->insertGetId([
                'kind' => $kind, 'base_version' => $active['version'], 'rollback_to' => $rollbackTo,
                'title' => mb_substr($title !== '' ? $title : '调整评分规则', 0, 100),
                'config' => json_encode($normalized), 'diff' => json_encode($diff, JSON_UNESCAPED_UNICODE),
                'preview' => $preview === null ? null : json_encode($preview, JSON_UNESCAPED_UNICODE),
                'reason' => mb_substr($reason, 0, 500), 'status' => 'pending', 'submitted_by' => $userId, 'submitted_at' => $now,
                'created_at' => $now, 'updated_at' => $now,
            ]);
        });

        return $this->find($id, $userId);
    }

    /** @return array<string, mixed> ReviewChange（meta.result_version、meta.rescored） */
    public function approve(int $id, int $userId, string $note): array
    {
        $now = Times::db(Times::now());
        $version = DB::transaction(function () use ($id, $userId, $note, $now): int {
            $c = $this->lockPending($id);
            if ((int) $c->submitted_by === $userId || (class_exists(\Jdy2\OpsClient\SameStaff::class) && \Jdy2\OpsClient\SameStaff::same((int) $c->submitted_by, $userId))) { // Y1：按员工判（packages/jdy-ops-client）
                throw new CustopsException('TWO_PERSON_REQUIRED', '不能复核自己提交的，请另一位平台管理员复核', 403);
            }
            StaffReview::assertPair((int) $c->submitted_by, $userId);
            $active = $this->rules->active();
            if ((int) $c->base_version !== $active['version']) {
                throw new CustopsException('STALE_VERSION', '提交后生效规则已经变了（现在是 v'.$active['version'].'），这张单只能拒绝或撤回后重新提交', 409);
            }
            $config = RuleSet::normalize((array) json_decode((string) $c->config, true));
            $version = (int) DB::table('cs_score_rules')->max('version') + 1;
            DB::table('cs_score_rules')->where('status', 'active')->update(['status' => 'retired', 'retired_at' => $now, 'updated_at' => $now]);
            DB::table('cs_score_rules')->insert([
                'version' => $version, 'name' => mb_substr((string) $c->title, 0, 64), 'note' => mb_substr((string) $c->reason, 0, 500),
                'config' => json_encode($config), 'status' => 'active', 'source' => $c->kind === 'rollback' ? 'rollback' : 'change',
                'change_id' => (int) $c->id, 'created_by' => (int) $c->submitted_by, 'approved_by' => $userId,
                'activated_at' => $now, 'created_at' => $now, 'updated_at' => $now,
            ]);
            DB::table('cs_score_rule_changes')->where('id', $id)->update([
                'status' => 'approved', 'reviewed_by' => $userId, 'reviewed_at' => $now, 'review_note' => $note === '' ? null : mb_substr($note, 0, 500),
                'result_version' => $version, 'updated_at' => $now,
            ]);

            return $version;
        });
        $active = $this->rules->active();
        $rescored = $this->rescorer->apply($active['config'], $active['version']);

        $out = $this->find($id, $userId);
        $out['meta']['rescored'] = $rescored;

        return $out;
    }

    /** @return array<string, mixed> */
    public function reject(int $id, int $userId, string $note): array
    {
        if (trim($note) === '') {
            throw new CustopsException('REASON_REQUIRED', '请写明拒绝原因', 422, ['errors' => ['reason' => ['请写明拒绝原因']]]);
        }
        $now = Times::db(Times::now());
        DB::transaction(function () use ($id, $userId, $note, $now): void {
            $c = $this->lockPending($id);
            if ((int) $c->submitted_by === $userId || (class_exists(\Jdy2\OpsClient\SameStaff::class) && \Jdy2\OpsClient\SameStaff::same((int) $c->submitted_by, $userId))) { // Y1：按员工判
                throw new CustopsException('TWO_PERSON_REQUIRED', '不能复核自己提交的；不想要了请撤回', 403);
            }
            DB::table('cs_score_rule_changes')->where('id', $id)->update([
                'status' => 'rejected', 'reviewed_by' => $userId, 'reviewed_at' => $now, 'review_note' => mb_substr(trim($note), 0, 500), 'updated_at' => $now,
            ]);
        });

        return $this->find($id, $userId);
    }

    /** @return array<string, mixed> */
    public function withdraw(int $id, int $userId, string $reason = ''): array
    {
        $now = Times::db(Times::now());
        DB::transaction(function () use ($id, $userId, $reason, $now): void {
            $c = $this->lockPending($id);
            if ((int) $c->submitted_by !== $userId) {
                throw new CustopsException('NOT_REQUESTER', '只有提交人可以撤回', 403);
            }
            DB::table('cs_score_rule_changes')->where('id', $id)->update(['status' => 'withdrawn', 'reviewed_at' => $now,
                'review_note' => trim($reason) === '' ? null : mb_substr(trim($reason), 0, 500), 'updated_at' => $now]);
        });

        return $this->find($id, $userId);
    }

    /** @return array<string, mixed> */
    public function find(int $id, int $viewer): array
    {
        $c = DB::table('cs_score_rule_changes')->where('id', $id)->first();
        if ($c === null) {
            throw new CustopsException('CHANGE_NOT_FOUND', '待审单不存在', 404);
        }

        return $this->present((array) $c, $viewer);
    }

    /**
     * X4 §1：status = pending | history（非 pending）| all，按 id 倒序，最多 limit 张。
     *
     * @return array{items: list<array<string, mixed>>, pending_count: int}
     */
    public function list(int $viewer, string $status, int $limit): array
    {
        $q = DB::table('cs_score_rule_changes');
        if ($status === 'pending') {
            $q->where('status', 'pending');
        } elseif ($status === 'history') {
            $q->where('status', '!=', 'pending');
        }
        $items = $q->orderByDesc('id')->limit($limit)->get()->map(fn ($c) => $this->present((array) $c, $viewer))->all();

        return ['items' => $items, 'pending_count' => DB::table('cs_score_rule_changes')->where('status', 'pending')->count()];
    }

    /**
     * 待审单统一形状 ReviewChange（X4 §1.1，通用双审组件按它渲染）。规则参数都是数字：diff 一律 kind=value；
     * 业务自己要用的（kind、基准 / 回滚 / 结果版本、试算分布）放 meta。
     */
    public function present(array $c, int $viewer): array
    {
        $pending = $c['status'] === 'pending';
        $mine = (int) $c['submitted_by'] === $viewer;
        $diff = json_decode((string) $c['diff'], true);
        $preview = is_string($c['preview'] ?? null) ? json_decode($c['preview'], true) : null;
        $items = [];
        foreach (is_array($diff) ? $diff : [] as $d) {
            $items[] = ['key' => (string) $d['key'], 'label' => ($d['group'] ?? '') !== '' ? $d['group'].' · '.$d['label'] : (string) $d['label'],
                'kind' => 'value', 'before' => $d['before'] ?? null, 'after' => $d['after'] ?? null];
        }
        $base = (int) $c['base_version'];
        $rollback = $c['rollback_to'] === null ? null : (int) $c['rollback_to'];
        $result = $c['result_version'] === null ? null : (int) $c['result_version'];

        return [
            'id' => (int) $c['id'],
            'status' => (string) $c['status'],
            'title' => (string) $c['title'],
            'summary' => ($c['kind'] === 'rollback' ? '回滚到 v'.$rollback : '改 '.count($items).' 项参数').'（基准 v'.$base.'）'
                .($result !== null ? '，已生效为 v'.$result : ''),
            'effect' => '通过后立即生效为新版本，并按新规则重算全部客户的健康度 / 活跃度 / 风险 / 潜力（当天趋势点一并更新）；复核前旧规则照常生效。',
            'subject' => ['type' => 'customer_score_rules', 'id' => 'score_rules', 'label' => '客户画像评分规则'],
            'note' => (string) $c['reason'],
            'requested_by' => (int) $c['submitted_by'],
            'requested_by_name' => null,
            'requested_at' => Times::iso($c['submitted_at']),
            'requested_by_me' => $mine,
            'reviewed_by' => $c['reviewed_by'] === null ? null : (int) $c['reviewed_by'],
            'reviewed_by_name' => null,
            'reviewed_at' => Times::iso($c['reviewed_at']),
            'review_note' => $c['review_note'],
            'diff' => $items,
            'actions' => ['approve' => $pending && ! $mine, 'reject' => $pending && ! $mine, 'withdraw' => $pending && $mine],
            'meta' => [
                'kind' => (string) $c['kind'],
                'base_version' => $base,
                'rollback_to' => $rollback,
                'result_version' => $result,
                'preview' => is_array($preview) ? $preview : null,
            ],
        ];
    }

    /** 试算结果里只留分布与少量样本（存进待审单） */
    private function summary(array $p): array
    {
        $p['samples'] = array_slice((array) ($p['samples'] ?? []), 0, 10);

        return $p;
    }

    private function lockPending(int $id): object
    {
        $c = DB::table('cs_score_rule_changes')->where('id', $id)->lockForUpdate()->first();
        if ($c === null) {
            throw new CustopsException('CHANGE_NOT_FOUND', '待审单不存在', 404);
        }
        if ($c->status !== 'pending') {
            throw new CustopsException('CHANGE_NOT_PENDING', '这张单已经处理过了（'.$c->status.'）', 409);
        }

        return $c;
    }
}
