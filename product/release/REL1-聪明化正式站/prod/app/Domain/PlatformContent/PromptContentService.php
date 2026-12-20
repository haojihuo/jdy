<?php

namespace App\Domain\PlatformContent;

use App\Models\AiPromptChange;
use App\Models\AiPromptTemplate;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * 平台后台 X4：提示词库（A4 §2.5 C3）。
 *
 * 生命周期：草稿（is_active=false、从没生效过）可改可删 → 「设为生效」提交双审单 → 另一位平台管理员复核通过才生效
 * → 生效过的版本不可改（要改就复制成新草稿）→ 一键回滚 = 把这个槽位的库版本全部停用，回到代码内置版（立即生效，写原因）。
 * 灰度：生效版本带 company_ids（企业名单）只对名单内企业生效；同一槽位同时最多一个全量版本 + 一个灰度版本。
 * 读取侧只有 PromptLibrary::applyOverride 一处（AiPromptTemplate::effectiveFor）。
 */
final class PromptContentService
{
    public const MAX_GRAY_COMPANIES = 200;

    public const MAX_TEXT = 60000;

    // ---------- 读 ----------

    /** @return list<array<string, mixed>> */
    public function overview(int $viewer): array
    {
        $rows = AiPromptTemplate::query()->orderByDesc('version')->get()->groupBy(fn (AiPromptTemplate $t): string => $this->slotOf($t) ?? '');
        $pending = AiPromptChange::query()->where('status', AiPromptChange::PENDING)->get()->keyBy('slot');

        $out = [];
        foreach (PromptSlots::keys() as $slot) {
            /** @var Collection<int, AiPromptTemplate> $versions */
            $versions = $rows->get($slot, collect());
            [$full, $gray] = $this->stateFrom($versions);
            $change = $pending->get($slot);
            $out[] = PromptSlots::meta($slot) + [
                'effective' => ['full' => $full ? $this->brief($full) : null, 'gray' => $gray ? $this->brief($gray) : null],
                'versions_count' => $versions->count(),
                'pending_change' => $change ? ['id' => $change->id, 'requested_by_me' => (int) $change->requested_by === $viewer, 'template_id' => $change->template_id] : null,
            ];
        }

        return $out;
    }

    /** @return array<string, mixed> */
    public function detail(string $slot, int $viewer): array
    {
        $versions = $this->versionsOf($slot);
        [$full, $gray] = $this->stateFrom($versions);
        $pending = AiPromptChange::query()->where('slot', $slot)->where('status', AiPromptChange::PENDING)->first();
        $locked = $pending?->template_id;
        $changeRefs = AiPromptChange::query()->where('slot', $slot)->pluck('template_id')->unique()->all();

        return PromptSlots::meta($slot) + [
            'builtin' => PromptSlots::builtin($slot),
            'effective' => ['full' => $full ? $this->brief($full) : null, 'gray' => $gray ? $this->brief($gray) : null],
            'versions' => $versions->map(fn (AiPromptTemplate $t): array => $this->versionRow($t, $locked, $changeRefs))->values()->all(),
            'pending_change' => $pending ? $this->present($pending, $viewer) : null,
        ];
    }

    /** @return array{source: string, version: ?int, template_id: ?int, gray_hit: bool} */
    public function effectiveFor(string $slot, int $companyId): array
    {
        $t = AiPromptTemplate::effectiveFor(PromptSlots::stage($slot), PromptSlots::variant($slot), $companyId);

        return [
            'source' => $t ? 'library' : 'builtin',
            'version' => $t?->version,
            'template_id' => $t?->id,
            'gray_hit' => $t !== null && $t->isGray(),
        ];
    }

    public function findVersion(string $slot, int $id): AiPromptTemplate
    {
        $t = AiPromptTemplate::query()->whereKey($id)->first();
        if ($t === null || $this->slotOf($t) !== $slot) {
            throw new ContentException(404, 'VERSION_NOT_FOUND', '没有这个提示词版本。');
        }

        return $t;
    }

    // ---------- 草稿 ----------

    /** @param array<string, mixed> $input */
    public function createDraft(string $slot, array $input, int $userId): AiPromptTemplate
    {
        $this->assertTemplateInput($slot, $input, true);

        return DB::transaction(function () use ($slot, $input, $userId): AiPromptTemplate {
            $next = (int) AiPromptTemplate::query()->where('code', $slot)->lockForUpdate()->max('version') + 1;

            return AiPromptTemplate::query()->create([
                'code' => $slot,
                'stage' => PromptSlots::stage($slot),
                'variant' => PromptSlots::variant($slot),
                'version' => $next,
                'name' => (string) $input['name'],
                'system_prompt' => (string) ($input['system_prompt'] ?? ''),
                'user_prompt_tpl' => self::nullIfBlank($input['user_prompt_tpl'] ?? null),
                'json_schema' => $input['json_schema'] ?? null,
                'model' => self::nullIfBlank($input['model'] ?? null),
                'use_reasoner' => (bool) ($input['use_reasoner'] ?? false),
                'is_active' => false,
                'company_ids' => null,
                'note' => self::nullIfBlank($input['note'] ?? null),
                'created_by' => $userId ?: null,
                'updated_by' => $userId ?: null,
            ]);
        });
    }

    /** @param array<string, mixed> $input */
    public function updateDraft(string $slot, AiPromptTemplate $t, array $input, int $userId): AiPromptTemplate
    {
        $this->assertEditable($t);
        $merged = array_replace([
            'name' => $t->name, 'system_prompt' => $t->system_prompt, 'user_prompt_tpl' => $t->user_prompt_tpl,
        ], $input);
        $this->assertTemplateInput($slot, $merged, false);

        $patch = [];
        foreach (['name', 'system_prompt'] as $k) {
            if (array_key_exists($k, $input)) {
                $patch[$k] = (string) $input[$k];
            }
        }
        foreach (['user_prompt_tpl', 'model', 'note'] as $k) {
            if (array_key_exists($k, $input)) {
                $patch[$k] = self::nullIfBlank($input[$k]);
            }
        }
        if (array_key_exists('json_schema', $input)) {
            $patch['json_schema'] = $input['json_schema'];
        }
        if (array_key_exists('use_reasoner', $input)) {
            $patch['use_reasoner'] = (bool) $input['use_reasoner'];
        }
        $patch['updated_by'] = $userId ?: null;
        $t->fill($patch)->save();

        return $t->refresh();
    }

    public function deleteDraft(AiPromptTemplate $t): void
    {
        if ($t->is_active || $t->activated_at !== null) {
            throw new ContentException(409, 'VERSION_LOCKED', '生效过的版本留作历史，不能删除。');
        }
        if (AiPromptChange::query()->where('template_id', $t->id)->exists()) {
            throw new ContentException(409, 'VERSION_LOCKED', '这个版本提交过复核，留作历史，不能删除。');
        }
        $t->delete();
    }

    // ---------- 双审 ----------

    /** @param list<int>|null $companyIds */
    public function submit(string $slot, AiPromptTemplate $t, ?array $companyIds, string $note, int $userId, ?string $userName): AiPromptChange
    {
        $companyIds = $this->normalizeCompanyIds($companyIds);
        if (trim($t->system_prompt ?? '') === '' && trim((string) $t->user_prompt_tpl) === '') {
            throw new ContentException(422, 'EMPTY_TEMPLATE', '这个版本的系统提示词和 user 模板都是空的，不能设为生效。');
        }
        if ($t->is_active && $this->sameIds($t->company_ids, $companyIds)) {
            throw new ContentException(422, 'NO_CHANGE', '这个版本已经按同样的范围生效了。');
        }

        return DB::transaction(function () use ($slot, $t, $companyIds, $note, $userId, $userName): AiPromptChange {
            $exists = AiPromptChange::query()->where('slot', $slot)->where('status', AiPromptChange::PENDING)->lockForUpdate()->exists();
            if ($exists) {
                throw new ContentException(409, 'CHANGE_PENDING', '这个提示词已有一份待复核的生效申请，处理后才能再提交。');
            }

            return AiPromptChange::query()->create([
                'slot' => $slot,
                'action' => 'activate',
                'template_id' => $t->id,
                'company_ids' => $companyIds,
                'base_state' => $this->stateFingerprint($slot),
                'note' => mb_substr(trim($note), 0, 500),
                'status' => AiPromptChange::PENDING,
                'requested_by' => $userId,
                'requested_by_name' => self::name($userName),
            ]);
        });
    }

    public function approve(int $changeId, int $userId, ?string $userName, ?string $note): AiPromptChange
    {
        return DB::transaction(function () use ($changeId, $userId, $userName, $note): AiPromptChange {
            $c = $this->lockPending($changeId);
            if ((int) $c->requested_by === $userId || (class_exists(\Jdy2\OpsClient\SameStaff::class) && \Jdy2\OpsClient\SameStaff::same((int) $c->requested_by, $userId))) { // Y1：按员工判（packages/jdy-ops-client）
                throw new ContentException(403, 'TWO_PERSON_REQUIRED', '不能复核自己提交的申请，请另一位平台管理员复核。');
            }
            $t = AiPromptTemplate::query()->whereKey($c->template_id)->lockForUpdate()->first();
            if ($t === null || $this->slotOf($t) !== $c->slot) {
                throw new ContentException(409, 'STALE_VERSION', '申请里的版本已不存在，请拒绝后重新提交。');
            }
            if ($this->stateFingerprint($c->slot) != ($c->base_state ?? [])) {
                throw new ContentException(409, 'STALE_VERSION', '提交之后这个提示词的生效状态已经变了（有人回滚或另一份申请已生效），请拒绝后由提交人重新提交。');
            }

            $ids = $c->company_ids;
            $others = AiPromptTemplate::query()
                ->where('stage', PromptSlots::stage($c->slot)->value)
                ->where('variant', PromptSlots::variant($c->slot))
                ->where('is_active', true)
                ->whereKeyNot($t->id)
                ->get();
            foreach ($others as $o) {
                // 全量上线：其余版本（含灰度）一律停用；灰度上线：只顶掉旧的灰度版本，全量版本照常
                if ($ids === null || $o->isGray()) {
                    $o->forceFill(['is_active' => false])->save();
                }
            }
            $t->forceFill([
                'is_active' => true,
                'company_ids' => $ids,
                'activated_at' => now(),
                'activated_by' => $userId,
            ])->save();

            $c->forceFill([
                'status' => AiPromptChange::APPROVED,
                'reviewed_by' => $userId,
                'reviewed_by_name' => self::name($userName),
                'reviewed_at' => now(),
                'review_note' => self::nullIfBlank($note !== null ? mb_substr($note, 0, 500) : null),
            ])->save();

            return $c;
        });
    }

    public function reject(int $changeId, int $userId, ?string $userName, ?string $reason): AiPromptChange
    {
        return DB::transaction(function () use ($changeId, $userId, $userName, $reason): AiPromptChange {
            $c = $this->lockPending($changeId);
            if ((int) $c->requested_by === $userId) {
                throw new ContentException(403, 'USE_WITHDRAW', '自己提交的申请请用「撤回」。');
            }
            $reason = trim((string) $reason);
            if ($reason === '') {
                throw new ContentException(422, 'REASON_REQUIRED', '拒绝必须写明原因。');
            }
            $c->forceFill([
                'status' => AiPromptChange::REJECTED,
                'reviewed_by' => $userId,
                'reviewed_by_name' => self::name($userName),
                'reviewed_at' => now(),
                'review_note' => mb_substr($reason, 0, 500),
            ])->save();

            return $c;
        });
    }

    public function withdraw(int $changeId, int $userId, ?string $userName, ?string $reason): AiPromptChange
    {
        return DB::transaction(function () use ($changeId, $userId, $userName, $reason): AiPromptChange {
            $c = $this->lockPending($changeId);
            if ((int) $c->requested_by !== $userId) {
                throw new ContentException(403, 'NOT_REQUESTER', '只有提交人可以撤回。');
            }
            $c->forceFill([
                'status' => AiPromptChange::WITHDRAWN,
                'reviewed_by' => $userId,
                'reviewed_by_name' => self::name($userName),
                'reviewed_at' => now(),
                'review_note' => self::nullIfBlank($reason !== null ? mb_substr(trim($reason), 0, 500) : null),
            ])->save();

            return $c;
        });
    }

    /**
     * 一键回滚：scope=all 停用这个槽位的全部库版本（回到内置版）；scope=gray 只停灰度版本。立即生效，不走双审（止损动作）。
     *
     * @return list<int> 被停用的版本号
     */
    public function rollback(string $slot, string $scope): array
    {
        return DB::transaction(function () use ($slot, $scope): array {
            $rows = AiPromptTemplate::query()
                ->where('stage', PromptSlots::stage($slot)->value)
                ->where('variant', PromptSlots::variant($slot))
                ->where('is_active', true)
                ->lockForUpdate()
                ->get()
                ->filter(fn (AiPromptTemplate $t): bool => $scope === 'all' || $t->isGray());
            if ($rows->isEmpty()) {
                throw new ContentException(422, 'NOTHING_TO_ROLLBACK', $scope === 'gray' ? '这个提示词没有灰度中的版本。' : '这个提示词已经在用内置版了。');
            }
            foreach ($rows as $t) {
                $t->forceFill(['is_active' => false])->save();
            }

            return $rows->pluck('version')->map(fn ($v): int => (int) $v)->values()->all();
        });
    }

    /** @return array{items: list<array<string, mixed>>, pending_count: int} */
    public function changes(string $status, int $limit, int $viewer, ?string $slot = null): array
    {
        $q = AiPromptChange::query()->orderByDesc('id');
        if ($status === 'pending') {
            $q->where('status', AiPromptChange::PENDING);
        } elseif ($status === 'history') {
            $q->where('status', '!=', AiPromptChange::PENDING);
        }
        if ($slot !== null) {
            $q->where('slot', $slot);
        }
        $items = $q->limit(max(1, min(200, $limit)))->get()
            ->map(fn (AiPromptChange $c): array => $this->present($c, $viewer, $c->status === AiPromptChange::PENDING))
            ->values()->all();

        return ['items' => $items, 'pending_count' => AiPromptChange::query()->where('status', AiPromptChange::PENDING)->count()];
    }

    public function findChange(int $id): AiPromptChange
    {
        $c = AiPromptChange::query()->whereKey($id)->first();
        if ($c === null) {
            throw new ContentException(404, 'CHANGE_NOT_FOUND', '没有这张申请单。');
        }

        return $c;
    }

    /**
     * 通用双审组件的 ReviewChange 形状（product/admin-handoff/X4-双审组件.md §1.1）。
     *
     * @return array<string, mixed>
     */
    public function present(AiPromptChange $c, int $viewer, bool $withDiff = true): array
    {
        $meta = PromptSlots::exists($c->slot) ? PromptSlots::meta($c->slot) : ['label' => $c->slot];
        $t = AiPromptTemplate::query()->whereKey($c->template_id)->first();
        $ids = $c->company_ids;
        $mine = (int) $c->requested_by === $viewer;
        $pending = $c->status === AiPromptChange::PENDING;
        $scope = $ids === null ? '全量（所有企业）' : '灰度：'.count($ids).' 家企业（'.implode('、', array_slice($ids, 0, 10)).(count($ids) > 10 ? '…' : '').'）';

        return [
            'id' => $c->id,
            'status' => $c->status,
            'title' => '提示词「'.$meta['label'].'」设为生效：库版本 v'.($t?->version ?? '?'),
            'summary' => $scope,
            'effect' => $ids === null
                ? '通过后立即对所有企业生效（下一次生成起），原全量版本与灰度版本停用。'
                : '通过后立即对名单内企业生效，其余企业仍用原全量版本或内置版；原灰度版本停用。',
            'subject' => ['type' => 'ai_prompt', 'id' => $c->slot, 'label' => $meta['label']],
            'note' => $c->note,
            'requested_by' => (int) $c->requested_by,
            'requested_by_name' => $c->requested_by_name,
            'requested_at' => $c->created_at?->toIso8601String(),
            'requested_by_me' => $mine,
            'reviewed_by' => $c->reviewed_by,
            'reviewed_by_name' => $c->reviewed_by_name,
            'reviewed_at' => $c->reviewed_at?->toIso8601String(),
            'review_note' => $c->review_note,
            'diff' => $withDiff && $t !== null && PromptSlots::exists($c->slot) ? $this->diffFor($c, $t) : [],
            'actions' => ['approve' => $pending && ! $mine, 'reject' => $pending && ! $mine, 'withdraw' => $pending && $mine],
            'meta' => ['slot' => $c->slot, 'template_id' => $c->template_id, 'version' => $t?->version, 'company_ids' => $ids],
        ];
    }

    // ---------- 内部 ----------

    /** @return list<array<string, mixed>> */
    private function diffFor(AiPromptChange $c, AiPromptTemplate $after): array
    {
        $base = $c->base_state ?? [];
        $baseFull = isset($base['full']) ? AiPromptTemplate::query()->whereKey($base['full'])->first() : null;
        $baseGray = isset($base['gray']) ? AiPromptTemplate::query()->whereKey($base['gray'])->first() : null;
        $before = $c->company_ids === null ? $baseFull : ($baseGray ?? $baseFull);
        $builtin = PromptSlots::builtin($c->slot);

        $sys = static fn (?AiPromptTemplate $t): string => $t !== null && trim((string) $t->system_prompt) !== '' ? (string) $t->system_prompt : $builtin['system'];
        $usr = static fn (?AiPromptTemplate $t): string => $t !== null && trim((string) $t->user_prompt_tpl) !== '' ? (string) $t->user_prompt_tpl : $builtin['user'];
        $label = static fn (?AiPromptTemplate $t): string => $t === null ? '内置版' : 'v'.$t->version.'（'.$t->name.'）';
        $scope = static function (?AiPromptTemplate $t, ?array $ids): string {
            if ($t === null) {
                return '内置版';
            }

            return $ids === null ? '全量' : '灰度 '.count($ids).' 家';
        };

        $items = [
            ['key' => 'version', 'label' => '生效版本', 'kind' => 'value', 'before' => $label($before), 'after' => $label($after)],
            ['key' => 'scope', 'label' => '生效范围', 'kind' => 'value', 'before' => $scope($before, $before?->company_ids), 'after' => $scope($after, $c->company_ids)],
            ['key' => 'system_prompt', 'label' => '系统提示词', 'kind' => 'text', 'before' => $sys($before), 'after' => $sys($after)],
            ['key' => 'user_prompt_tpl', 'label' => 'user 模板', 'kind' => 'text', 'before' => $usr($before), 'after' => $usr($after)],
            ['key' => 'model', 'label' => '模型', 'kind' => 'value', 'before' => $before?->model ?: '默认', 'after' => $after->model ?: '默认'],
            ['key' => 'use_reasoner', 'label' => '推理档', 'kind' => 'value', 'before' => $before?->use_reasoner ? '开' : '关', 'after' => $after->use_reasoner ? '开' : '关'],
            ['key' => 'json_schema', 'label' => '输出契约（json_schema）', 'kind' => 'json', 'before' => $before?->json_schema, 'after' => $after->json_schema],
        ];
        if ($c->company_ids !== null || ($before !== null && $before->isGray())) {
            $items[] = ['key' => 'company_ids', 'label' => '灰度企业', 'kind' => 'list', 'before' => $before?->grayCompanyIds() ?? [], 'after' => $c->company_ids ?? []];
        }

        return array_values(array_filter($items, static fn (array $i): bool => $i['before'] != $i['after']));
    }

    private function lockPending(int $id): AiPromptChange
    {
        $c = AiPromptChange::query()->whereKey($id)->lockForUpdate()->first();
        if ($c === null) {
            throw new ContentException(404, 'CHANGE_NOT_FOUND', '没有这张申请单。');
        }
        if ($c->status !== AiPromptChange::PENDING) {
            throw new ContentException(409, 'CHANGE_NOT_PENDING', '这张申请单已经处理过了。');
        }

        return $c;
    }

    /** @return array{full: ?int, gray: ?int, gray_ids: list<int>} */
    private function stateFingerprint(string $slot): array
    {
        [$full, $gray] = $this->stateFrom($this->versionsOf($slot));

        return ['full' => $full?->id, 'gray' => $gray?->id, 'gray_ids' => $gray?->grayCompanyIds() ?? []];
    }

    /**
     * @param  Collection<int, AiPromptTemplate>  $versions  版本号倒序
     * @return array{0: ?AiPromptTemplate, 1: ?AiPromptTemplate}
     */
    private function stateFrom(Collection $versions): array
    {
        $active = $versions->filter(fn (AiPromptTemplate $t): bool => $t->is_active);

        return [
            $active->first(fn (AiPromptTemplate $t): bool => ! $t->isGray()),
            $active->first(fn (AiPromptTemplate $t): bool => $t->isGray()),
        ];
    }

    /** @return Collection<int, AiPromptTemplate> */
    private function versionsOf(string $slot): Collection
    {
        return AiPromptTemplate::query()
            ->where('stage', PromptSlots::stage($slot)->value)
            ->where('variant', PromptSlots::variant($slot))
            ->orderByDesc('version')
            ->orderByDesc('id')
            ->get();
    }

    private function slotOf(AiPromptTemplate $t): ?string
    {
        $stage = $t->stage?->value ?? '';
        $variant = (string) ($t->variant ?? '');
        $slot = $stage.($variant !== '' ? '.'.$variant : '');

        return PromptSlots::exists($slot) ? $slot : null;
    }

    /** @return array<string, mixed> */
    private function brief(AiPromptTemplate $t): array
    {
        return ['id' => $t->id, 'version' => $t->version, 'name' => $t->name, 'company_ids' => $t->company_ids, 'activated_at' => $t->activated_at?->toIso8601String()];
    }

    /**
     * @param  list<mixed>  $changeRefs
     * @return array<string, mixed>
     */
    private function versionRow(AiPromptTemplate $t, ?int $locked, array $changeRefs): array
    {
        $status = $t->is_active ? ($t->isGray() ? 'gray' : 'active') : ($t->activated_at !== null ? 'retired' : 'draft');

        return [
            'id' => $t->id,
            'version' => $t->version,
            'name' => $t->name,
            'status' => $status,
            'system_prompt' => (string) $t->system_prompt,
            'user_prompt_tpl' => $t->user_prompt_tpl,
            'json_schema' => $t->json_schema,
            'model' => $t->model,
            'use_reasoner' => (bool) $t->use_reasoner,
            'company_ids' => $t->company_ids,
            'note' => $t->note,
            'created_by' => $t->created_by,
            'updated_by' => $t->updated_by,
            'created_at' => $t->created_at?->toIso8601String(),
            'updated_at' => $t->updated_at?->toIso8601String(),
            'activated_at' => $t->activated_at?->toIso8601String(),
            'activated_by' => $t->activated_by,
            'pending' => $locked === $t->id,
            'editable' => $status === 'draft' && $locked !== $t->id,
            'deletable' => $status === 'draft' && ! in_array($t->id, $changeRefs, false),
        ];
    }

    private function assertEditable(AiPromptTemplate $t): void
    {
        if ($t->is_active || $t->activated_at !== null) {
            throw new ContentException(409, 'VERSION_LOCKED', '生效过的版本不能再改，请「复制为新版本」后修改。');
        }
        if (AiPromptChange::query()->where('template_id', $t->id)->where('status', AiPromptChange::PENDING)->exists()) {
            throw new ContentException(409, 'VERSION_LOCKED', '这个版本正在等待复核，撤回或处理后才能修改。');
        }
    }

    /** @param array<string, mixed> $input */
    private function assertTemplateInput(string $slot, array $input, bool $creating): void
    {
        $system = (string) ($input['system_prompt'] ?? '');
        $user = (string) ($input['user_prompt_tpl'] ?? '');
        if (trim($system) === '' && trim($user) === '') {
            throw new ContentException(422, 'EMPTY_TEMPLATE', '系统提示词和 user 模板至少要写一个（留空的那个沿用内置版）。');
        }
        if (mb_strlen($system) > self::MAX_TEXT || mb_strlen($user) > self::MAX_TEXT) {
            throw new ContentException(422, 'TEMPLATE_TOO_LONG', '提示词太长（单项上限 '.self::MAX_TEXT.' 字）。');
        }
        $allowed = PromptSlots::meta($slot)['placeholders'];
        $unknown = array_values(array_diff(array_unique(array_merge(self::placeholders($system), self::placeholders($user))), $allowed));
        if ($unknown !== []) {
            throw new ContentException(422, 'UNKNOWN_PLACEHOLDER', '这些占位符本阶段没有：'.implode('、', array_map(static fn ($k): string => '{{'.$k.'}}', $unknown)).'。可用：'.implode('、', $allowed), ['unknown' => $unknown, 'allowed' => $allowed]);
        }
        if (array_key_exists('json_schema', $input) && $input['json_schema'] !== null) {
            if (! is_array($input['json_schema']) || array_is_list($input['json_schema']) && $input['json_schema'] !== []) {
                throw new ContentException(422, 'SCHEMA_INVALID', 'json_schema 必须是 JSON 对象。');
            }
            if (strlen((string) json_encode($input['json_schema'], JSON_UNESCAPED_UNICODE)) > 65535) {
                throw new ContentException(422, 'SCHEMA_INVALID', 'json_schema 太大（上限 64KB）。');
            }
        }
        if ($creating && trim((string) ($input['name'] ?? '')) === '') {
            throw new ContentException(422, 'NAME_REQUIRED', '请给这个版本起个名字。');
        }
    }

    /** @return list<string> */
    public static function placeholders(string $text): array
    {
        preg_match_all('/\{\{\s*([a-zA-Z0-9_.]+)\s*\}\}/', $text, $m);

        return array_values(array_unique($m[1] ?? []));
    }

    /**
     * @param  list<mixed>|null  $ids
     * @return list<int>|null
     */
    private function normalizeCompanyIds(?array $ids): ?array
    {
        if ($ids === null) {
            return null;
        }
        $out = [];
        foreach ($ids as $id) {
            if (! is_int($id) && ! (is_string($id) && ctype_digit($id))) {
                throw new ContentException(422, 'COMPANY_IDS_INVALID', '灰度名单只能是企业 ID（正整数）。');
            }
            $n = (int) $id;
            if ($n <= 0) {
                throw new ContentException(422, 'COMPANY_IDS_INVALID', '灰度名单只能是企业 ID（正整数）。');
            }
            $out[$n] = $n;
        }
        if ($out === []) {
            throw new ContentException(422, 'COMPANY_IDS_INVALID', '灰度名单至少要有一家企业；要对所有企业生效请选「全量」。');
        }
        if (count($out) > self::MAX_GRAY_COMPANIES) {
            throw new ContentException(422, 'COMPANY_IDS_INVALID', '灰度名单最多 '.self::MAX_GRAY_COMPANIES.' 家企业。');
        }
        sort($out);

        return array_values($out);
    }

    /**
     * @param  list<int>|null  $a
     * @param  list<int>|null  $b
     */
    private function sameIds(?array $a, ?array $b): bool
    {
        if ($a === null || $b === null) {
            return $a === $b;
        }
        $a = array_map('intval', $a);
        sort($a);

        return $a === $b;
    }

    private static function nullIfBlank(mixed $v): ?string
    {
        $s = is_string($v) ? $v : null;

        return $s === null || trim($s) === '' ? null : $s;
    }

    private static function name(?string $name): ?string
    {
        $name = trim((string) $name);

        return $name === '' ? null : mb_substr($name, 0, 64);
    }
}
