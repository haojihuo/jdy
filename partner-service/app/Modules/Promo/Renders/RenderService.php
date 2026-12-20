<?php

namespace App\Modules\Promo\Renders;

use App\Modules\Promo\Ports\PartnerSource;
use App\Modules\Promo\Storage\PromoStorage;
use App\Modules\Promo\Support\Vars;
use App\Modules\Promo\Templates\TemplateService;
use App\Modules\Promo\Zhenyin\ZhenyinClient;
use App\Support\PartnerException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * 服务商生成（方案 §2.1「服务商生成」）。
 *
 *   generate  拼变量 → input_hash（模板版本 + 变量值，不含短号）→ 同一服务商同一输入：
 *               已有成片 → 直接复用（不计限额）；在途 → 返回在途那条；失败 / 过期 → 同一行重新提交（attempt+1，计限额）。
 *             帧印出片 Idempotency-Key = input_hash（重新提交时加 -r<attempt>，否则帧印会把上次失败的任务原样回放）。
 *   onRender  回调（验签后）/ 轮询拿到帧印任务状态：成功 → fetching，随后拉回成片存 jdy2 存储 → ready（保留 90 天）。
 *   poll      兜底：超过 PROMO_POLL_AFTER 秒还在途的主动查；fetching 的重试拉取；卡太久的判失败。
 *   cleanup   过期删文件 → expired（可一键重新生成）。
 *   batch     上架时选了预生成的模板：夜间给全部有效会员逐个生成（复用的跳过，不计限额，受在途上限约束）。
 */
final class RenderService
{
    public const INFLIGHT = ['queued', 'rendering', 'fetching'];

    public function __construct(
        private readonly ZhenyinClient $zy,
        private readonly VariableBuilder $vars,
        private readonly PartnerSource $partners,
        private readonly PromoStorage $storage,
    ) {}

    /** 某服务商能用的上架模板（按适用角色过滤） */
    public function templatesFor(int $subjectId, array $filter = []): array
    {
        $roles = $this->partners->workingRoles($subjectId);
        $rows = DB::table('pv_templates')->where('status', 'LISTED')
            ->when(! empty($filter['category']), fn ($q) => $q->where('category', (string) $filter['category']))
            ->when(! empty($filter['aspect']), fn ($q) => $q->where('aspect', (string) $filter['aspect']))
            ->orderByDesc('listed_at')->get();

        return $rows->filter(fn ($t) => $this->roleOk($t, $roles))->values()->all();
    }

    /**
     * @return array{render: object, reused: bool}
     */
    public function generate(int $subjectId, int $companyId, int $userId, int $templateId, string $source = 'manual'): array
    {
        $roles = $this->partners->workingRoles($subjectId);
        if ($roles === []) {
            throw new PartnerException('PROMO_NOT_ELIGIBLE', '只有有效会员（正常或宽限期）的服务商才能生成推广视频', 403);
        }
        $t = DB::table('pv_templates')->where('id', $templateId)->first();
        if (! $t || $t->status !== 'LISTED' || ! $this->roleOk($t, $roles)) {
            throw new PartnerException('NOT_FOUND', '模板不存在或已下架', 404);
        }
        [$schema, $map] = $this->listed($t);
        $built = $this->vars->build($schema, $map, $subjectId, 'hash');
        if ($built['missing']) {
            throw new PartnerException('PROMO_VARS_MISSING', '资料还不全，补齐后才能生成：'.implode('；', array_map(fn ($m) => $m['label'].'（'.$m['reason'].'）', $built['missing'])), 422,
                ['missing' => $built['missing']]);
        }
        $hash = $this->inputHash($t, $built['hash_values']);
        $ver = (int) $t->listed_version;

        $existing = $this->find($subjectId, $templateId, $ver, $hash);
        if ($existing) {
            if ($existing->status === 'ready' && $existing->storage_key && $this->storage->exists($existing->storage_key)) {
                return ['render' => $existing, 'reused' => true];
            }
            if (in_array($existing->status, self::INFLIGHT, true)) {
                return ['render' => $existing, 'reused' => true];
            }
        }
        $this->assertCapacity($source);
        $counted = $source === 'manual';
        if ($counted) {
            $this->takeQuota($subjectId);
        }
        try {
            $row = $existing ? $this->restart($existing, $userId, $source) : $this->insert($subjectId, $companyId, $userId, $t, $hash, $built['profile_version_id'], $source);
            if (! $row) {
                // 并发：另一请求刚插入了同一输入
                if ($counted) {
                    $this->refundQuota($subjectId);
                }

                return ['render' => $this->find($subjectId, $templateId, $ver, $hash), 'reused' => true];
            }
            $this->submit($row, $t, $schema, $map);
        } catch (\Throwable $e) {
            if ($counted) {
                $this->refundQuota($subjectId);   // 没提交成功不算次数
            }
            throw $e;
        }

        return ['render' => DB::table('pv_renders')->where('id', $row->id)->first(), 'reused' => false];
    }

    /** 帧印任务状态（回调 data 或 GET /v1/renders/:id 的结果） */
    public function onRender(array $r): void
    {
        $zyId = (string) ($r['id'] ?? '');
        if ($zyId === '') {
            return;
        }
        $meta = (array) ($r['metadata'] ?? []);
        if (($meta['pv_kind'] ?? '') === 'preview' && isset($meta['pv_template_id'])) {
            app(TemplateService::class)->onPreviewResult((int) $meta['pv_template_id'], $r);

            return;
        }
        $row = DB::table('pv_renders')->where('zy_render_id', $zyId)->first();
        if (! $row) {
            // 也可能是预览（metadata 丢了的老任务）
            $tid = DB::table('pv_templates')->where('preview_render_id', $zyId)->value('id');
            if ($tid) {
                app(TemplateService::class)->onPreviewResult((int) $tid, $r);
            }

            return;
        }
        if (! in_array($row->status, ['queued', 'rendering', 'fetching'], true)) {
            return;  // 已完成 / 已过期的不再回退
        }
        $st = (string) ($r['status'] ?? '');
        if ($st === 'succeeded') {
            DB::table('pv_renders')->where('id', $row->id)->whereIn('status', ['queued', 'rendering'])->update(['status' => 'fetching', 'progress' => 1, 'updated_at' => now()]);
        } elseif ($st === 'running' || $st === 'queued') {
            DB::table('pv_renders')->where('id', $row->id)->whereIn('status', ['queued', 'rendering'])
                ->update(['status' => $st === 'running' ? 'rendering' : 'queued', 'progress' => min(0.99, (float) ($r['progress'] ?? 0)), 'updated_at' => now()]);
        } elseif (in_array($st, ['failed', 'canceled'], true)) {
            DB::table('pv_renders')->where('id', $row->id)->update(['status' => 'failed', 'error_code' => mb_substr((string) ($r['error']['code'] ?? $st), 0, 64),
                'error_message' => mb_substr((string) ($r['error']['message'] ?? '视频生成失败'), 0, 255), 'finished_at' => now(), 'updated_at' => now()]);
        }
    }

    /** 拉回成片：重新查一次帧印拿新鲜的签名链接，下载到临时文件，存进 jdy2 存储 */
    public function fetch(int $renderId): bool
    {
        $row = DB::table('pv_renders')->where('id', $renderId)->first();
        if (! $row || $row->status !== 'fetching' || ! $row->zy_render_id) {
            return false;
        }
        $r = $this->zy->render($row->zy_render_id);
        if (($r['status'] ?? '') !== 'succeeded' || empty($r['output']['url'])) {
            if (! empty($r['output_expired'])) {
                DB::table('pv_renders')->where('id', $row->id)->update(['status' => 'failed', 'error_code' => 'zy_output_expired', 'error_message' => '成片在视频服务已过期，请重新生成', 'updated_at' => now()]);
            }

            return false;
        }
        $tmp = tempnam(sys_get_temp_dir(), 'pvr');
        try {
            $size = $this->zy->download((string) $r['output']['url'], $tmp);
            // RP R-07：每次拉回用自己的键。回调后的拉回与每分钟轮询可能同时在拉同一条，输的一方只删自己的文件，不删赢家刚存好的
            $key = 'renders/'.date('Y/m').'/'.$row->id.'-'.$row->s.'-'.bin2hex(random_bytes(4)).'.mp4';
            $this->storage->put($key, $tmp, 'video/mp4');
            @unlink($tmp);
        } catch (\Throwable $e) {
            @unlink($tmp);
            Log::warning('promo.fetch_failed', ['render_id' => $row->id, 'error' => $e->getMessage()]);
            // RP R-09：成片地址不对 / 超过大小上限是永久错误；拉了超过 stuck_hours 还没拉回也判失败，免得一直占着「生成中」、伙伴没法重新生成
            $permanent = $e instanceof PartnerException && in_array($e->errorCode, ['ZHENYIN_BAD_OUTPUT', 'ZHENYIN_OUTPUT_TOO_LARGE'], true);
            $stuck = $row->submitted_at && now()->diffInHours($row->submitted_at, true) >= (int) config('promo.stuck_hours');
            DB::table('pv_renders')->where('id', $row->id)->where('status', 'fetching')->update($permanent || $stuck
                ? ['status' => 'failed', 'error_code' => 'fetch_failed', 'error_message' => '成片拉回失败，请重新生成', 'last_polled_at' => now(), 'updated_at' => now()]
                : ['last_polled_at' => now(), 'updated_at' => now()]);

            return false;
        }
        $ok = DB::table('pv_renders')->where('id', $row->id)->where('status', 'fetching')->update([
            'status' => 'ready', 'progress' => 1, 'storage_key' => $key, 'size_bytes' => $size,
            'duration' => isset($r['output']['duration']) ? round((float) $r['output']['duration'], 2) : null,
            'error_code' => null, 'error_message' => null, 'finished_at' => now(),
            'expires_at' => now()->addDays((int) config('promo.retention_days')), 'updated_at' => now(),
        ]);
        if (! $ok) {
            $this->storage->delete($key);
        }

        return (bool) $ok;
    }

    /** 轮询兜底（每分钟） */
    public function poll(): array
    {
        $n = ['polled' => 0, 'fetched' => 0, 'stuck' => 0];
        $after = now()->subSeconds((int) config('promo.poll_after_seconds'));
        $rows = DB::table('pv_renders')->whereIn('status', ['queued', 'rendering'])->whereNotNull('zy_render_id')
            ->where('submitted_at', '<=', $after)
            ->where(fn ($q) => $q->whereNull('last_polled_at')->orWhere('last_polled_at', '<=', now()->subSeconds(55)))
            ->orderBy('last_polled_at')->limit(50)->get();
        foreach ($rows as $row) {
            if ($row->submitted_at && now()->diffInHours($row->submitted_at, true) >= (int) config('promo.stuck_hours')) {
                DB::table('pv_renders')->where('id', $row->id)->update(['status' => 'failed', 'error_code' => 'timeout', 'error_message' => '生成超时，请重新生成', 'updated_at' => now()]);
                $n['stuck']++;

                continue;
            }
            DB::table('pv_renders')->where('id', $row->id)->update(['last_polled_at' => now()]);
            try {
                $this->onRender($this->zy->render($row->zy_render_id));
                $n['polled']++;
            } catch (PartnerException $e) {
                if ($e->errorCode === 'ZHENYIN_REJECTED' && $e->status === 404) {
                    DB::table('pv_renders')->where('id', $row->id)->update(['status' => 'failed', 'error_code' => 'zy_not_found', 'error_message' => '视频服务里找不到这个任务，请重新生成', 'updated_at' => now()]);
                }
            }
        }
        foreach (DB::table('pv_renders')->where('status', 'fetching')->orderBy('updated_at')->limit(10)->pluck('id') as $id) {
            try {
                if ($this->fetch((int) $id)) {
                    $n['fetched']++;
                }
            } catch (\Throwable $e) {
                Log::warning('promo.fetch_error', ['render_id' => $id, 'error' => $e->getMessage()]);
            }
        }
        // 预览也兜底
        foreach (DB::table('pv_templates')->whereIn('preview_status', ['queued', 'running'])->where('updated_at', '<=', $after)->limit(10)->get() as $t) {
            try {
                app(TemplateService::class)->onPreviewResult((int) $t->id, $this->zy->render((string) $t->preview_render_id));
            } catch (\Throwable $e) {
                Log::info('promo.preview_poll_failed', ['template_id' => $t->id, 'error' => $e->getMessage()]);
            }
        }

        return $n;
    }

    /** 每日清理：过期成片删文件；回调去重记录、计数表保留 60 天 */
    public function cleanup(): array
    {
        $n = 0;
        foreach (DB::table('pv_renders')->where('status', 'ready')->where('expires_at', '<', now())->limit(1000)->get(['id', 'storage_key']) as $row) {
            if ($row->storage_key) {
                $this->storage->delete($row->storage_key);
            }
            DB::table('pv_renders')->where('id', $row->id)->update(['status' => 'expired', 'storage_key' => null, 'updated_at' => now()]);
            $n++;
        }
        DB::table('pv_webhook_events')->where('received_at', '<', now()->subDays(60))->delete();
        DB::table('pv_daily_usage')->where('day', '<', now()->subDays(60)->toDateString())->delete();

        return ['expired' => $n];
    }

    /** 夜间批量预生成（上架时勾选了的模板） */
    public function batch(): array
    {
        $out = ['submitted' => 0, 'reused' => 0, 'skipped' => 0, 'templates_done' => 0];
        $budget = (int) config('promo.batch_per_run');
        $subjects = $this->partners->workingSubjectIds();
        foreach (DB::table('pv_templates')->where('status', 'LISTED')->where('precompute', true)->whereNull('precompute_done_at')->orderBy('id')->get() as $t) {
            $complete = true;
            foreach ($subjects as $sid) {
                if ($budget <= 0 || $this->inflight() >= (int) config('promo.max_inflight')) {
                    $complete = false;
                    break 2;
                }
                $sub = $this->partners->subject($sid);
                try {
                    $r = $this->generate($sid, (int) ($sub['company_id'] ?? 0), 0, (int) $t->id, 'batch');
                    if ($r['reused']) {
                        $out['reused']++;
                    } else {
                        $out['submitted']++;
                        $budget--;
                    }
                } catch (PartnerException $e) {
                    // 资料不全 / 角色不适用 / 没有邀请码：跳过，服务商自己补齐后手动生成
                    $out['skipped']++;
                    if (in_array($e->errorCode, ['UPSTREAM_UNAVAILABLE', 'ZHENYIN_NOT_CONFIGURED', 'PROMO_BUSY'], true)) {
                        $complete = false;
                        break 2;
                    }
                }
            }
            if ($complete) {
                DB::table('pv_templates')->where('id', $t->id)->update(['precompute_done_at' => now(), 'updated_at' => now()]);
                $out['templates_done']++;
            }
        }

        return $out;
    }

    /**
     * 服务商「我的视频」：附带是否可重新生成（资料 / 模板版本变了 → stale；过期 / 失败 → 可重生成）。
     *
     * @return list<array<string, mixed>>
     */
    public function listFor(int $subjectId, int $limit = 100): array
    {
        $rows = DB::table('pv_renders as r')->join('pv_templates as t', 't.id', '=', 'r.template_id')
            ->where('r.subject_id', $subjectId)->orderByDesc('r.id')->limit($limit)
            ->get(['r.*', 't.title', 't.aspect', 't.status as t_status', 't.listed_version', 't.listed_map_json', 't.listed_schema_json', 't.zy_template_id', 't.base_asset_id', 't.base_video_url']);
        $current = [];
        $out = [];
        foreach ($rows as $r) {
            if (! array_key_exists($r->template_id, $current)) {
                $current[$r->template_id] = null;
                if ($r->t_status === 'LISTED') {
                    try {
                        [$schema, $map] = $this->listed($r);
                        $b = $this->vars->build($schema, $map, $subjectId, 'hash');
                        $current[$r->template_id] = $b['missing'] ? 'missing' : $this->inputHash((object) ['zy_template_id' => $r->zy_template_id, 'listed_version' => $r->listed_version,
                            'base_asset_id' => $r->base_asset_id, 'base_video_url' => $r->base_video_url], $b['hash_values']);
                    } catch (\Throwable $e) {
                        $current[$r->template_id] = null;
                    }
                }
            }
            $cur = $current[$r->template_id];
            $stale = $r->t_status === 'LISTED' && $cur !== null && $cur !== 'missing'
                && ((int) $r->template_version !== (int) $r->listed_version || $cur !== $r->input_hash);
            $out[] = $this->shape($r) + [
                'title' => $r->title, 'aspect' => $r->aspect, 'template_listed' => $r->t_status === 'LISTED',
                'stale' => $stale,
                'stale_reason' => $stale ? ((int) $r->template_version !== (int) $r->listed_version ? '模板已更新，可重新生成' : '资料已更新，可重新生成') : null,
                'can_regenerate' => $r->t_status === 'LISTED' && ($stale || in_array($r->status, ['failed', 'expired'], true)),
            ];
        }

        return $out;
    }

    public function shape(object $r): array
    {
        return [
            'id' => (int) $r->id, 'template_id' => (int) $r->template_id, 'template_version' => (int) $r->template_version, 's' => $r->s,
            'status' => $r->status, 'progress' => (float) $r->progress, 'error' => $r->error_code ? ['code' => $r->error_code, 'message' => $r->error_message] : null,
            'size_bytes' => $r->size_bytes !== null ? (int) $r->size_bytes : null, 'duration' => $r->duration !== null ? (float) $r->duration : null,
            'source' => $r->source, 'created_at' => $r->created_at, 'finished_at' => $r->finished_at, 'expires_at' => $r->expires_at,
        ];
    }

    /** 下载签名链接：只有这条视频所属的服务商能拿到（越权返回 404，不暴露存在与否） */
    public function downloadLink(int $subjectId, int $renderId): array
    {
        $row = DB::table('pv_renders')->where('id', $renderId)->where('subject_id', $subjectId)->first();
        if (! $row) {
            throw new PartnerException('NOT_FOUND', '视频不存在', 404);
        }
        if ($row->status !== 'ready' || ! $row->storage_key) {
            throw PartnerException::stateConflict((string) $row->status, ['ready'], $row->status === 'expired' ? '视频已过期清理，请重新生成' : '视频还没生成好');
        }

        return SignedLinks::make('render', (int) $row->id, $subjectId);
    }

    public function usedToday(int $subjectId): int
    {
        return (int) (DB::table('pv_daily_usage')->where('subject_id', $subjectId)->where('day', now()->toDateString())->value('renders') ?? 0);
    }

    // ------------------------------------------------------------------------------------------

    private function submit(object $row, object $t, array $schema, array $map): void
    {
        try {
            $built = $this->vars->build($schema, $map, (int) $row->subject_id, 'submit', (string) $row->s);
            if ($built['missing']) {
                throw new PartnerException('PROMO_VARS_MISSING', '资料还不全', 422, ['missing' => $built['missing']]);
            }
            DB::table('pv_renders')->where('id', $row->id)->update(['variables_json' => json_encode($built['values'], JSON_UNESCAPED_UNICODE), 'updated_at' => now()]);
            $body = array_filter([
                'template_id' => $t->zy_template_id,
                'version' => (int) $t->listed_version,
                'source' => $t->base_asset_id ? ['asset_id' => $t->base_asset_id] : ['video_url' => $t->base_video_url],
                'variables' => (object) $built['values'],
                'output' => ['quality' => (string) config('promo.zhenyin.quality')],
                'callback_url' => TemplateService::callbackUrl(),
                'metadata' => ['pv_kind' => 'render', 'pv_render_id' => (string) $row->id, 'subject_id' => (string) $row->subject_id],
            ], static fn ($v) => $v !== null);
            $r = $this->zy->createRender($body, (string) $row->idempotency_key);
        } catch (PartnerException $e) {
            DB::table('pv_renders')->where('id', $row->id)->update(['status' => 'failed', 'error_code' => mb_substr(strtolower($e->errorCode), 0, 64),
                'error_message' => mb_substr($e->getMessage(), 0, 255), 'updated_at' => now()]);
            throw $e;
        }
        $st = (string) ($r['status'] ?? 'queued');
        DB::table('pv_renders')->where('id', $row->id)->update([
            'zy_render_id' => (string) ($r['id'] ?? ''), 'status' => $st === 'succeeded' ? 'fetching' : ($st === 'running' ? 'rendering' : 'queued'),
            'submitted_at' => now(), 'updated_at' => now(),
        ]);
        if ($st === 'succeeded') {
            // 帧印命中它自己的结果缓存，直接拉回
            try {
                $this->fetch((int) $row->id);
            } catch (\Throwable $e) {
                Log::info('promo.fetch_deferred', ['render_id' => $row->id, 'error' => $e->getMessage()]);
            }
        } elseif (in_array($st, ['failed', 'canceled'], true)) {
            $this->onRender($r);
        }
    }

    private function insert(int $subjectId, int $companyId, int $userId, object $t, string $hash, ?int $profileVersion, string $source): ?object
    {
        for ($i = 0; $i < 5; $i++) {
            $s = Vars::shortCode();
            try {
                $id = DB::table('pv_renders')->insertGetId([
                    'subject_id' => $subjectId, 'company_id' => $companyId ?: null, 'template_id' => (int) $t->id, 'template_version' => (int) $t->listed_version,
                    'input_hash' => $hash, 's' => $s, 'profile_version_id' => $profileVersion, 'idempotency_key' => $hash, 'attempt' => 1,
                    'status' => 'queued', 'source' => $source, 'created_by' => $userId ?: null, 'created_at' => now(), 'updated_at' => now(),
                ]);

                return DB::table('pv_renders')->where('id', $id)->first();
            } catch (QueryException $e) {
                if ($this->find($subjectId, (int) $t->id, (int) $t->listed_version, $hash)) {
                    return null;     // 同一输入并发插入
                }
                // 否则是短号撞了，换一个再试
            }
        }
        throw new PartnerException('PROMO_SHORTCODE_EXHAUSTED', '素材短号生成失败，请重试', 500);
    }

    private function restart(object $row, int $userId, string $source): ?object
    {
        $attempt = (int) $row->attempt + 1;
        $n = DB::table('pv_renders')->where('id', $row->id)->where('attempt', $row->attempt)->whereIn('status', ['failed', 'expired', 'ready'])->update([
            'attempt' => $attempt, 'idempotency_key' => $row->input_hash.'-r'.$attempt, 'status' => 'queued', 'progress' => 0,
            'zy_render_id' => null, 'error_code' => null, 'error_message' => null, 'storage_key' => null, 'size_bytes' => null,
            'finished_at' => null, 'expires_at' => null, 'submitted_at' => null, 'last_polled_at' => null,
            'source' => $source, 'created_by' => $userId ?: $row->created_by, 'updated_at' => now(),
        ]);
        if (! $n) {
            return null;
        }
        if ($row->storage_key) {
            $this->storage->delete($row->storage_key);
        }

        return DB::table('pv_renders')->where('id', $row->id)->first();
    }

    private function find(int $subjectId, int $templateId, int $version, string $hash): ?object
    {
        return DB::table('pv_renders')->where('subject_id', $subjectId)->where('template_id', $templateId)
            ->where('template_version', $version)->where('input_hash', $hash)->first();
    }

    /** 每日限额（复用不计）：先占后退，提交失败退回 */
    private function takeQuota(int $subjectId): void
    {
        $limit = (int) config('promo.daily_limit');
        $day = now()->toDateString();
        DB::transaction(function () use ($subjectId, $limit, $day) {
            DB::table('pv_daily_usage')->insertOrIgnore(['subject_id' => $subjectId, 'day' => $day, 'renders' => 0, 'created_at' => now(), 'updated_at' => now()]);
            $u = DB::table('pv_daily_usage')->where('subject_id', $subjectId)->where('day', $day)->lockForUpdate()->first();
            if ((int) $u->renders >= $limit) {
                throw new PartnerException('PROMO_DAILY_LIMIT', '今天的生成次数已用完（每天 '.$limit.' 次，复用已有视频不计），明天再来', 429, ['limit' => $limit, 'used' => (int) $u->renders]);
            }
            DB::table('pv_daily_usage')->where('id', $u->id)->update(['renders' => (int) $u->renders + 1, 'updated_at' => now()]);
        });
    }

    private function refundQuota(int $subjectId): void
    {
        DB::table('pv_daily_usage')->where('subject_id', $subjectId)->where('day', now()->toDateString())->where('renders', '>', 0)->decrement('renders');
    }

    private function assertCapacity(string $source): void
    {
        if ($this->inflight() >= (int) config('promo.max_inflight')) {
            throw new PartnerException('PROMO_BUSY', '视频生成排队已满，请稍后再试', 429);
        }
    }

    private function inflight(): int
    {
        return (int) DB::table('pv_renders')->whereIn('status', ['queued', 'rendering'])->count();
    }

    /** @return array{0: list<array>, 1: array} 上架锁定的变量清单与映射 */
    private function listed(object $t): array
    {
        $schema = json_decode((string) ($t->listed_schema_json ?? 'null'), true) ?: [];
        $map = json_decode((string) ($t->listed_map_json ?? 'null'), true) ?: [];

        return [$schema, $map];
    }

    private function inputHash(object $t, array $hashValues): string
    {
        return hash('sha256', Vars::canonical([
            't' => (string) $t->zy_template_id, 'v' => (int) $t->listed_version,
            'src' => $t->base_asset_id ? 'asset:'.$t->base_asset_id : 'url:'.$t->base_video_url,
            'vars' => $hashValues,
        ]));
    }

    private function roleOk(object $t, array $roles): bool
    {
        $want = json_decode((string) $t->roles_json, true) ?: [];

        return $want === [] || array_intersect($want, $roles) !== [];
    }
}
