<?php

namespace App\Http\Controllers\Biz;

use App\Hs\Hs;
use App\Hs\HsException;
use App\Models\Hazard;
use App\Models\HazardLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;

/**
 * 隐患：上报 → 整改 → 复查。
 * 列表 / 详情按 hazard.view 的数据范围；整改要 hazard.rectify 且是整改责任人（或范围内管理员）；复查要 hazard.review。
 */
class HazardsController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $q = Hs::scopeQuery(Hazard::query(), 'hazard.view');
        $this->applyFilters($q, $request);
        $page = $q->orderByDesc('id')->paginate(min(100, (int) $request->query('page_size', 20)));

        return response()->json(['items' => $page->items(), 'total' => $page->total(), 'page' => $page->currentPage(), 'page_size' => $page->perPage()]);
    }

    /** 我的整改：责任人是我，或在 hazard.rectify 范围内 */
    public function mine(Request $request): JsonResponse
    {
        Hs::authorize('hazard.rectify');
        $me = Hs::user();
        $q = Hazard::query()->whereIn('status', ['reported', 'rectifying', 'rejected']);
        if (Hs::scope('hazard.rectify') !== 'all') {
            $q->where(function ($w) use ($me) {
                $w->where('rectifier_id', $me->userId);
                if (Hs::scope('hazard.rectify') === 'dept' && $me->deptIds !== []) {
                    $w->orWhereIn('dept_id', $me->deptIds);
                }
            });
        }
        $this->applyFilters($q, $request);
        $page = $q->orderByRaw('rectify_deadline is null, rectify_deadline asc')->orderByDesc('id')->paginate(min(100, (int) $request->query('page_size', 20)));

        return response()->json(['items' => $page->items(), 'total' => $page->total(), 'page' => $page->currentPage(), 'page_size' => $page->perPage()]);
    }

    /** 待复查 */
    public function pending(Request $request): JsonResponse
    {
        Hs::authorize('hazard.review');
        $q = Hs::scopeQuery(Hazard::query(), 'hazard.review')->where('status', 'rectified');
        $this->applyFilters($q, $request);
        $page = $q->orderBy('rectified_at')->paginate(min(100, (int) $request->query('page_size', 20)));

        return response()->json(['items' => $page->items(), 'total' => $page->total(), 'page' => $page->currentPage(), 'page_size' => $page->perPage()]);
    }

    public function show(int $id): JsonResponse
    {
        $h = Hazard::query()->with('logs')->findOrFail($id);
        if (! Hs::canAccess($h, 'hazard.view') && ! $this->isRectifier($h) && ! Hs::can('hazard.review')) {
            throw HsException::forbidden('这条隐患不在你的查看范围内');
        }

        return response()->json($h);
    }

    public function store(Request $request): JsonResponse
    {
        Hs::authorize('hazard.report');
        $data = $request->validate([
            'title' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:2000'],
            'location' => ['nullable', 'string', 'max:120'],
            'level' => ['required', 'in:low,medium,high'],
            'dept_id' => ['nullable', 'integer'],
            'rectifier_id' => ['nullable', 'integer'],
            'rectifier_name' => ['nullable', 'string', 'max:64'],
            'rectify_deadline' => ['nullable', 'date'],
        ]);
        $me = Hs::user();

        $h = DB::transaction(function () use ($data, $me) {
            $h = Hazard::query()->create($data + [
                'no' => Hs::nextNo('YH'),
                'status' => 'reported',
                'dept_id' => $data['dept_id'] ?? $me->primaryDeptId,
                'created_by' => $me->userId,
                'reporter_name' => $me->name,
            ]);
            $this->log($h, 'report', $data['rectifier_id'] ?? null ? '指派整改人：'.($data['rectifier_name'] ?? $data['rectifier_id']) : null);
            Hs::audit('hazard.report', 'hazard:'.$h->id, ['no' => $h->no, 'level' => $h->level]);

            return $h;
        });

        return response()->json($h->load('logs'), 201);
    }

    /** 修改基本信息 / 改派整改人（上报人或管理员） */
    public function update(Request $request, int $id): JsonResponse
    {
        $h = Hazard::query()->findOrFail($id);
        if (! Hs::canAccess($h, 'hazard.report')) {
            throw HsException::forbidden('只能修改自己上报（或范围内）的隐患');
        }
        if (! $h->isOpenForRectify()) {
            throw HsException::invalid('已进入复查 / 已闭环的隐患不能修改');
        }
        $data = $request->validate([
            'version' => ['required', 'integer'],
            'title' => ['sometimes', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:2000'],
            'location' => ['nullable', 'string', 'max:120'],
            'level' => ['sometimes', 'in:low,medium,high'],
            'rectifier_id' => ['nullable', 'integer'],
            'rectifier_name' => ['nullable', 'string', 'max:64'],
            'rectify_deadline' => ['nullable', 'date'],
        ]);
        $version = (int) $data['version'];
        unset($data['version']);
        $reassigned = array_key_exists('rectifier_id', $data) && (int) $data['rectifier_id'] !== (int) $h->rectifier_id;

        DB::transaction(function () use ($h, $data, $version, $reassigned) {
            $h->saveIfVersion($version, $data);
            if ($reassigned) {
                $this->log($h, 'assign', '改派整改人：'.($h->rectifier_name ?? $h->rectifier_id));
            }
            Hs::audit('hazard.update', 'hazard:'.$h->id, array_keys($data));
        });

        return response()->json($h->refresh()->load('logs'));
    }

    /** 整改责任人提交整改 */
    public function rectify(Request $request, int $id): JsonResponse
    {
        Hs::authorize('hazard.rectify');
        $h = Hazard::query()->findOrFail($id);
        if (! $this->isRectifier($h) && ! Hs::canAccess($h, 'hazard.rectify')) {
            throw HsException::forbidden('你不是这条隐患的整改责任人');
        }
        if (! $h->isOpenForRectify()) {
            throw HsException::invalid('当前状态不能提交整改：'.$h->status_text);
        }
        $data = $request->validate([
            'version' => ['required', 'integer'],
            'rectify_measure' => ['required', 'string', 'max:2000'],
        ]);
        $me = Hs::user();

        DB::transaction(function () use ($h, $data, $me) {
            $h->saveIfVersion((int) $data['version'], [
                'status' => 'rectified',
                'rectify_measure' => $data['rectify_measure'],
                'rectified_at' => now(),
                'rectifier_id' => $h->rectifier_id ?? $me->userId,
                'rectifier_name' => $h->rectifier_name ?? $me->name,
                'review_result' => null,
                'review_comment' => null,
                'reviewed_at' => null,
            ]);
            $this->log($h, 'rectify', $data['rectify_measure']);
            Hs::audit('hazard.rectify', 'hazard:'.$h->id, ['no' => $h->no]);
        });

        return response()->json($h->refresh()->load('logs'));
    }

    /** 复查：通过 → 闭环；不通过 → 退回整改 */
    public function review(Request $request, int $id): JsonResponse
    {
        Hs::authorize('hazard.review');
        $h = Hazard::query()->findOrFail($id);
        if (! Hs::canAccess($h, 'hazard.review')) {
            throw HsException::forbidden('这条隐患不在你的复查范围内');
        }
        if ($h->status !== 'rectified') {
            throw HsException::invalid('只有「待复查」的隐患可以复查');
        }
        $data = $request->validate([
            'version' => ['required', 'integer'],
            'result' => ['required', 'in:pass,reject'],
            'comment' => ['nullable', 'string', 'max:2000'],
        ]);
        $me = Hs::user();

        DB::transaction(function () use ($h, $data, $me) {
            $pass = $data['result'] === 'pass';
            $h->saveIfVersion((int) $data['version'], [
                'status' => $pass ? 'reviewed' : 'rejected',
                'review_result' => $data['result'],
                'review_comment' => $data['comment'] ?? null,
                'reviewed_at' => now(),
                'reviewer_id' => $me->userId,
                'reviewer_name' => $me->name,
            ]);
            $this->log($h, $pass ? 'review_pass' : 'review_reject', $data['comment'] ?? null);
            Hs::audit('hazard.review', 'hazard:'.$h->id, ['no' => $h->no, 'result' => $data['result']]);
        });

        return response()->json($h->refresh()->load('logs'));
    }

    private function isRectifier(Hazard $h): bool
    {
        return $h->rectifier_id !== null && (int) $h->rectifier_id === Hs::user()->userId;
    }

    private function log(Hazard $h, string $action, ?string $comment): void
    {
        $me = Hs::user();
        HazardLog::query()->create(['hazard_id' => $h->id, 'action' => $action, 'user_id' => $me->userId, 'user_name' => $me->name, 'comment' => $comment]);
    }

    private function applyFilters($q, Request $request): void
    {
        if ($kw = trim((string) $request->query('keyword', ''))) {
            $q->where(fn ($w) => $w->where('title', 'like', "%{$kw}%")->orWhere('no', 'like', "%{$kw}%")->orWhere('location', 'like', "%{$kw}%"));
        }
        if ($st = $request->query('status')) {
            $q->whereIn('status', array_intersect(explode(',', (string) $st), array_keys(Hazard::STATUSES)));
        }
        if ($lv = $request->query('level')) {
            $q->whereIn('level', array_intersect(explode(',', (string) $lv), array_keys(Hazard::LEVELS)));
        }
        if ($d = $request->query('dept_id')) {
            $q->where('dept_id', (int) $d);
        }
        if ($request->boolean('overdue')) {
            $q->whereIn('status', ['reported', 'rectifying', 'rejected'])->whereDate('rectify_deadline', '<', now()->toDateString());
        }
    }
}
