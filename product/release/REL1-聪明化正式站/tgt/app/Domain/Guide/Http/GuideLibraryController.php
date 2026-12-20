<?php

namespace App\Domain\Guide\Http;

use App\Domain\Guide\EntrySchema;
use App\Domain\Guide\GuideBuilder;
use App\Domain\Guide\Models\GuideBuild;
use App\Domain\Guide\Models\GuideEntry;
use App\Domain\Guide\Models\GuideEval;
use App\Domain\Guide\Models\GuideGap;
use App\Domain\Guide\Models\GuideImage;
use App\Domain\Guide\Models\GuideRevision;
use App\Domain\PlatformContent\ContentAudit;
use App\Domain\PlatformContent\ContentException;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** 教程资料库管理：查看、编辑、停用、还原、重建、配图、没答好的问题、评测报告。 */
class GuideLibraryController extends Controller
{
    use GuideGate;

    private const EVAL_TYPES = ['yes' => '支持', 'partial' => '部分支持', 'no' => '不支持', 'multi' => '追问', 'oos' => '资料外', 'priv' => '越权', 'inject' => '提示词注入'];

    public function __construct(private readonly GuideBuilder $builder) {}

    public function index(Request $request): JsonResponse
    {
        return $this->guard($request, function () use ($request) {
            $q = GuideEntry::query();
            foreach (['module', 'support', 'audience'] as $f) {
                if (is_string($v = $request->query($f)) && $v !== '') {
                    $q->where($f, $v);
                }
            }
            $status = $request->query('status');
            if ($status === 'conflict') {
                $q->whereNotNull('pending');
            } elseif ($status === 'edited') {
                $q->where('edited', true);
            } elseif (in_array($status, ['active', 'disabled', 'removed'], true)) {
                $q->where('status', $status);
            } else {
                $q->where('status', '!=', 'removed');
            }
            $kw = is_string($request->query('keyword')) ? trim(mb_substr($request->query('keyword'), 0, 60)) : '';
            $rows = $q->orderBy('module')->orderBy('id')->get()
                ->filter(static fn (GuideEntry $e): bool => $kw === '' || mb_stripos($e->key.' '.$e->title.' '.json_encode([$e->payload['summary'] ?? '', $e->payload['questions'] ?? [], $e->payload['keywords'] ?? []], JSON_UNESCAPED_UNICODE), $kw) !== false)->values();
            $size = min(100, max(10, (int) $request->query('page_size', 20)));
            $page = max(1, (int) $request->query('page', 1));

            return ['total' => $rows->count(), 'items' => $rows->forPage($page, $size)->map(fn (GuideEntry $e): array => $this->row($e))->values(), 'stats' => $this->stats()];
        });
    }

    public function show(Request $request, int $entry): JsonResponse
    {
        return $this->guard($request, fn () => $this->detail($this->find($entry)));
    }

    public function store(Request $request): JsonResponse
    {
        return $this->guard($request, function () use ($request) {
            $payload = $this->payload($request);
            $module = (string) $request->input('module');
            $label = GuideEntry::query()->where('module', $module)->value('module_label');
            if ($label === null) {
                throw new ContentException(422, 'GUIDE_BAD_ENTRY', '请选择所属模块');
            }
            $e = GuideEntry::query()->create(['key' => 'custom.'.strtolower((string) \Illuminate\Support\Str::ulid()), 'module' => $module, 'module_label' => $label, 'payload' => $payload, 'edited' => true, 'status' => 'active', 'updated_by' => $this->actorId($request)] + GuideBuilder::columns($payload));
            $this->resolveGap($request, $e);
            $this->audit($request, 'ai.guide.entry.create', $e);
            $this->builder->embedMissing();

            return $this->detail($e->refresh());
        }, 201);
    }

    public function update(Request $request, int $entry): JsonResponse
    {
        return $this->guard($request, function () use ($request, $entry) {
            $e = $this->find($entry);
            $this->sameVersion($request, $e);
            $payload = $this->payload($request);
            $this->keep($request, $e);
            $e->update(['payload' => $payload, 'edited' => true, 'updated_by' => $this->actorId($request)] + GuideBuilder::columns($payload));
            $this->resolveGap($request, $e);
            $this->audit($request, 'ai.guide.entry.update', $e);
            $this->builder->embedMissing();

            return $this->detail($e->refresh());
        });
    }

    public function status(Request $request, int $entry): JsonResponse
    {
        return $this->guard($request, function () use ($request, $entry) {
            $e = $this->find($entry);
            $this->sameVersion($request, $e);
            $to = (string) $request->input('status');
            if (! in_array($to, ['active', 'disabled'], true) || $e->status === 'removed') {
                throw new ContentException(422, 'GUIDE_BAD_STATUS', '只能启用或停用在用的资料');
            }
            $e->update(['status' => $to, 'updated_by' => $this->actorId($request)]);
            $this->audit($request, 'ai.guide.entry.'.($to === 'active' ? 'enable' : 'disable'), $e);
            $this->builder->embedMissing();

            return $this->detail($e->refresh());
        });
    }

    /** 代码里的资料有新版本、后台又改过：use=code 用新版，use=mine 保留后台的 */
    public function resolvePending(Request $request, int $entry): JsonResponse
    {
        return $this->guard($request, function () use ($request, $entry) {
            $e = $this->find($entry);
            $this->sameVersion($request, $e);
            $use = (string) $request->input('use');
            if ($e->pending === null || ! in_array($use, ['code', 'mine'], true)) {
                throw new ContentException(422, 'GUIDE_NO_PENDING', '这条资料没有待处理的新版本');
            }
            if ($use === 'code') {
                $this->keep($request, $e);
                $e->update(['payload' => $e->pending, 'edited' => false] + GuideBuilder::columns($e->pending));
            }
            $e->update(['pending' => null, 'updated_by' => $this->actorId($request)]);
            $this->audit($request, 'ai.guide.entry.resolve', $e, ['use' => $use]);
            $this->builder->embedMissing();

            return $this->detail($e->refresh());
        });
    }

    /** 还原之前先看清楚那一版写的是什么 */
    public function revision(Request $request, int $entry, int $revision): JsonResponse
    {
        return $this->guard($request, function () use ($entry, $revision) {
            $r = $this->findRevision($this->find($entry), $revision);

            return $r->only(['id', 'actor_name', 'reason', 'created_at']) + ['entry' => $r->payload];
        });
    }

    public function restore(Request $request, int $entry, int $revision): JsonResponse
    {
        return $this->guard($request, function () use ($request, $entry, $revision) {
            $e = $this->find($entry);
            $this->sameVersion($request, $e);
            $r = $this->findRevision($e, $revision);
            [$payload, $errors] = EntrySchema::clean((array) $r->payload);
            if ($errors !== []) {
                throw new ContentException(422, 'GUIDE_BAD_ENTRY', implode('；', $errors));
            }
            $this->keep($request, $e);
            $e->update(['payload' => $payload, 'edited' => true, 'updated_by' => $this->actorId($request)] + GuideBuilder::columns($payload));
            $this->audit($request, 'ai.guide.entry.restore', $e, ['revision' => $revision]);
            $this->builder->embedMissing();

            return $this->detail($e->refresh());
        });
    }

    public function rebuild(Request $request): JsonResponse
    {
        return $this->guard($request, function () use ($request) {
            $lock = Cache::lock('ai-guide:build', 300);
            if (! $lock->get()) {
                throw new ContentException(409, 'GUIDE_BUILDING', '正在重建，请稍后刷新查看结果');
            }
            try {
                $stats = $this->builder->build($this->actorId($request), $this->actorName($request));
            } catch (\RuntimeException $e) {
                throw new ContentException(422, 'GUIDE_BUILD_FAILED', $e->getMessage());
            } finally {
                $lock->release();
            }
            ContentAudit::record($request, 'ai.guide.rebuild', ['target_type' => 'ai_guide', 'target_id' => 'kb', 'target_name' => '教程资料库', 'diff' => $stats]);

            return $stats;
        });
    }

    public function builds(Request $request): JsonResponse
    {
        return $this->guard($request, fn () => GuideBuild::query()->orderByDesc('id')->limit(20)->get());
    }

    /** 配图、短视频上传：网关只转 JSON，所以用 base64 */
    public function uploadImage(Request $request): JsonResponse
    {
        return $this->guard($request, function () use ($request) {
            $raw = (string) $request->input('data');
            $big = (int) config('guide.video_max_kb', 4096) * 1024;
            $data = strlen($raw) > $big * 1.4 ? false : base64_decode((string) preg_replace('#^data:(image|video)/[a-z0-9]+;base64,#', '', $raw), true);
            // 看真实内容，不信声明的类型：MP4 的第 5～8 字节固定是 ftyp
            $mime = $data !== false && substr($data, 4, 4) === 'ftyp' ? 'video/mp4' : (@getimagesizefromstring((string) $data)['mime'] ?? '');
            $limit = $mime === 'video/mp4' ? $big : (int) config('guide.image_max_kb', 800) * 1024;
            if ($data === false || $data === '' || strlen($data) > $limit) {
                throw new ContentException(422, 'GUIDE_BAD_IMAGE', '图片不能超过 '.config('guide.image_max_kb', 800).' KB，视频不能超过 '.round($big / 1048576, 1).' MB');
            }
            $ext = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp', 'video/mp4' => 'mp4'][$mime] ?? null;
            if ($ext === null) {
                throw new ContentException(422, 'GUIDE_BAD_IMAGE', '只支持 PNG、JPG、WebP 图片和 MP4 视频');
            }
            $sha = hash('sha256', $data);
            $name = 'up-'.substr($sha, 0, 24).'.'.$ext;
            GuideImage::query()->firstOrCreate(['name' => $name], ['mime' => $mime, 'sha256' => $sha, 'bytes' => strlen($data), 'data' => $data]);
            ContentAudit::record($request, 'ai.guide.image.upload', ['target_type' => 'ai_guide_image', 'target_id' => $name]);

            return ['name' => $name];
        }, 201);
    }

    public function gaps(Request $request): JsonResponse
    {
        return $this->guard($request, function () use ($request) {
            $status = in_array($request->query('status'), ['open', 'done', 'ignored'], true) ? $request->query('status') : 'open';
            $rows = GuideGap::query()->where('status', $status)->orderByDesc('updated_at')->limit(200)->get();
            $turns = \App\Domain\Guide\Models\GuideTurn::query()->whereIn('id', $rows->pluck('turn_id')->filter())->get()->keyBy('id');

            return $rows->map(static fn (GuideGap $g): array => $g->only(['id', 'question', 'reason', 'note', 'times', 'status', 'entry_key']) + [
                'updated_at' => $g->updated_at?->toIso8601String(),
                'answer' => ($t = $turns->get($g->turn_id)) === null ? null : ['support' => $t->support, 'summary' => $t->verdict['summary'] ?? ''],
            ]);
        });
    }

    public function handleGap(Request $request, int $gap): JsonResponse
    {
        return $this->guard($request, function () use ($request, $gap) {
            $g = GuideGap::query()->find($gap) ?? throw $this->missing('这条记录不存在');
            $to = (string) $request->input('status');
            if (! in_array($to, ['open', 'done', 'ignored'], true)) {
                throw new ContentException(422, 'GUIDE_BAD_STATUS', '状态不对');
            }
            $g->update(['status' => $to, 'handled_by' => $this->actorId($request)]);
            ContentAudit::record($request, 'ai.guide.gap.'.$to, ['target_type' => 'ai_guide_gap', 'target_id' => (string) $g->id, 'level' => 2]);

            return ['id' => $g->id, 'status' => $to];
        });
    }

    public function evalReport(Request $request): JsonResponse
    {
        return $this->guard($request, function () {
            $e = GuideEval::query()->orderByDesc('id')->first();

            return $e === null ? null : ['id' => $e->id, 'summary' => $e->summary, 'results' => array_map(static fn (array $r): array => $r + [
                'type_label' => self::EVAL_TYPES[$r['type'] ?? ''] ?? ($r['type'] ?? ''),
                'reason' => $r['error'] ?? (empty($r['support_ok']) ? '结论不对。' : '').($r['judge']['why'] ?? ''),
            ], (array) $e->results), 'created_at' => $e->created_at?->toIso8601String()];
        });
    }

    private function findRevision(GuideEntry $e, int $id): GuideRevision
    {
        return GuideRevision::query()->where('entry_id', $e->id)->whereKey($id)->first() ?? throw $this->missing('历史版本不存在');
    }

    private function find(int $id): GuideEntry
    {
        return GuideEntry::query()->find($id) ?? throw $this->missing('资料不存在');
    }

    /** @return array<string, mixed> */
    private function payload(Request $request): array
    {
        [$payload, $errors] = EntrySchema::clean((array) $request->input('entry', []));
        if ($errors !== []) {
            throw new ContentException(422, 'GUIDE_BAD_ENTRY', implode('；', $errors));
        }
        $names = array_column($payload['images'], 'name');
        if ($names !== [] && GuideImage::query()->whereIn('name', $names)->count() !== count(array_unique($names))) {
            throw new ContentException(422, 'GUIDE_BAD_ENTRY', '有配图不存在，请重新上传');
        }

        return $payload;
    }

    /** 两个人同时改同一条：后保存的要先看到新内容 */
    private function sameVersion(Request $request, GuideEntry $e): void
    {
        $base = $request->input('version');
        if (is_string($base) && $base !== '' && $base !== self::version($e)) {
            throw new ContentException(409, 'GUIDE_STALE', '这条资料刚被别人改过，请刷新后再改');
        }
    }

    private static function version(GuideEntry $e): string
    {
        return substr(hash('sha256', (string) json_encode([$e->payload, $e->status, $e->pending])), 0, 16);
    }

    private function keep(Request $request, GuideEntry $e): void
    {
        $reason = $request->input('reason');
        GuideRevision::query()->create(['entry_id' => $e->id, 'payload' => $e->payload, 'status' => $e->status, 'actor_id' => $this->actorId($request), 'actor_name' => $this->actorName($request),
            'reason' => is_string($reason) ? mb_substr(trim($reason), 0, 300) : null, 'created_at' => now()]);
    }

    private function resolveGap(Request $request, GuideEntry $e): void
    {
        if (($id = (int) $request->input('gap_id', 0)) > 0) {
            GuideGap::query()->whereKey($id)->update(['status' => 'done', 'entry_key' => $e->key, 'handled_by' => $this->actorId($request)]);
        }
    }

    /** @param array<string, mixed> $diff */
    private function audit(Request $request, string $action, GuideEntry $e, array $diff = []): void
    {
        ContentAudit::record($request, $action, ['target_type' => 'ai_guide_entry', 'target_id' => $e->key, 'target_name' => mb_substr($e->title, 0, 100), 'diff' => $diff + ['support' => $e->support]]);
    }

    /** @return array<string, mixed> */
    private function row(GuideEntry $e): array
    {
        return $e->only(['id', 'key', 'module', 'module_label', 'title', 'support', 'audience', 'status', 'edited', 'hits']) + [
            'has_pending' => $e->pending !== null, 'confidence' => $e->payload['confidence'] ?? 'medium', 'images' => count((array) ($e->payload['images'] ?? [])),
            'summary' => $e->payload['summary'] ?? '', 'updated_at' => $e->updated_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    private function detail(GuideEntry $e): array
    {
        return $this->row($e) + ['entry' => $e->payload, 'pending' => $e->pending, 'version' => self::version($e),
            'revisions' => GuideRevision::query()->where('entry_id', $e->id)->orderByDesc('id')->limit(20)->get(['id', 'actor_name', 'reason', 'created_at'])];
    }

    /** @return array<string, mixed> */
    private function stats(): array
    {
        $live = GuideEntry::query()->where('status', 'active');

        return [
            'modules' => GuideEntry::query()->where('status', '!=', 'removed')->select('module', 'module_label', DB::raw('count(*) as total'))->groupBy('module', 'module_label')->orderBy('module')->get(),
            'support' => (clone $live)->select('support', DB::raw('count(*) as total'))->groupBy('support')->pluck('total', 'support'),
            'active' => (clone $live)->count(),
            'conflicts' => GuideEntry::query()->whereNotNull('pending')->count(),
            'gaps' => GuideGap::query()->where('status', 'open')->count(),
            'last_build' => GuideBuild::query()->orderByDesc('id')->first(),
        ];
    }
}
