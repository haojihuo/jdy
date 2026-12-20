<?php

namespace App\Http\Controllers;

use App\Audit\AuditLogger;
use App\Support\Api;
use App\Support\CustopsException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * 手工标签（custops 自己的数据，C0 §4.2）。本波唯一的写接口（另有「刷新快照」），每次写审计（L1）。
 */
class TagController extends Controller
{
    private const COLORS = ['default', 'primary', 'success', 'warning', 'error', 'info'];

    public function __construct(private readonly AuditLogger $audit)
    {
    }

    public function index(): JsonResponse
    {
        $counts = DB::table('cs_customer_tags')->select('tag_id', DB::raw('COUNT(*) as n'))->groupBy('tag_id')->pluck('n', 'tag_id');
        $rows = DB::table('cs_tags')->orderBy('id')->get(['id', 'name', 'color'])
            ->map(fn ($r) => ['id' => (int) $r->id, 'name' => $r->name, 'color' => $r->color, 'customers' => (int) ($counts[$r->id] ?? 0)])->all();

        return Api::ok($rows);
    }

    public function store(Request $request): JsonResponse
    {
        $v = Validator::make($request->all(), [
            'name' => 'required|string|min:1|max:20',
            'color' => 'nullable|in:'.implode(',', self::COLORS),
        ])->validate();
        $name = trim((string) $v['name']);
        if ($name === '' || preg_match('/[\x00-\x1f\x7f<>]/u', $name) === 1) {
            throw new CustopsException('VALIDATION_FAILED', '请求参数不完整或格式不对：name', 422, ['errors' => ['name' => ['名称不合法']]]);
        }
        if (DB::table('cs_tags')->where('name', $name)->exists()) {
            throw new CustopsException('TAG_EXISTS', '已有同名标签', 409);
        }
        $now = now()->format('Y-m-d H:i:s');
        $id = (int) DB::table('cs_tags')->insertGetId([
            'name' => $name, 'color' => $v['color'] ?? 'default', 'created_by' => (int) $request->attributes->get('user_id'),
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->audit->record($request, 'tag.create', 'L1', null, 'tag', (string) $id, 'success', null, ['name' => $name]);

        return Api::ok(['id' => $id, 'name' => $name, 'color' => $v['color'] ?? 'default', 'customers' => 0], 'ok', 201);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $tag = DB::table('cs_tags')->where('id', $id)->first();
        if ($tag === null) {
            throw new CustopsException('NOT_FOUND', '标签不存在', 404);
        }
        $n = 0;
        DB::transaction(function () use ($id, &$n): void {
            $n = DB::table('cs_customer_tags')->where('tag_id', $id)->delete();
            DB::table('cs_tags')->where('id', $id)->delete();
        });
        $this->audit->record($request, 'tag.delete', 'L1', null, 'tag', (string) $id, 'success', null, ['name' => $tag->name, 'customers' => $n]);

        return Api::ok(['id' => $id, 'customers_untagged' => $n]);
    }

    public function setCustomerTags(Request $request, int $id): JsonResponse
    {
        $v = Validator::make($request->all(), [
            'tag_ids' => 'present|array|max:20',
            'tag_ids.*' => 'integer|min:1',
        ])->validate();
        if (! DB::table('cs_customer_snapshot')->where('company_id', $id)->exists()) {
            throw new CustopsException('CUSTOMER_NOT_FOUND', '没有这家企业', 404);
        }
        $want = array_values(array_unique(array_map('intval', $v['tag_ids'])));
        $known = DB::table('cs_tags')->whereIn('id', $want ?: [0])->pluck('id')->map(fn ($x) => (int) $x)->all();
        if (count($known) !== count($want)) {
            throw new CustopsException('VALIDATION_FAILED', '请求参数不完整或格式不对：tag_ids', 422, ['errors' => ['tag_ids' => ['有不存在的标签']]]);
        }
        $before = DB::table('cs_customer_tags')->where('company_id', $id)->orderBy('tag_id')->pluck('tag_id')->map(fn ($x) => (int) $x)->all();
        $now = now()->format('Y-m-d H:i:s');
        DB::transaction(function () use ($id, $want, $request, $now): void {
            DB::table('cs_customer_tags')->where('company_id', $id)->whereNotIn('tag_id', $want ?: [0])->delete();
            foreach ($want as $t) {
                if (! DB::table('cs_customer_tags')->where('company_id', $id)->where('tag_id', $t)->exists()) {
                    DB::table('cs_customer_tags')->insert(['company_id' => $id, 'tag_id' => $t, 'created_by' => (int) $request->attributes->get('user_id'),
                        'created_at' => $now, 'updated_at' => $now]);
                }
            }
        });
        sort($want);
        $this->audit->record($request, 'customer.tags.update', 'L1', $id, 'customer', (string) $id, 'success', null, ['before' => $before, 'after' => $want]);
        $tags = DB::table('cs_tags')->whereIn('id', $want ?: [0])->orderBy('id')->get(['id', 'name', 'color'])
            ->map(fn ($r) => ['id' => (int) $r->id, 'name' => $r->name, 'color' => $r->color])->all();

        return Api::ok(['company_id' => $id, 'tags' => $tags]);
    }
}
