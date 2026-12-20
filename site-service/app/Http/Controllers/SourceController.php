<?php

namespace App\Http\Controllers;

use App\Site\Catalog\SectionRegistry;
use App\Site\Config\ConfigValidator;
use App\Site\Content\ContentReader;
use App\Site\SiteService;
use App\Site\Support\SiteException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** 企业端：内容源（本站用到的表单 + 试读） */
class SourceController extends Controller
{
    public function index(Request $request, SiteService $sites, SectionRegistry $sections): JsonResponse
    {
        $site = $this->site($request);
        $state = DB::table('site_source_state')->where('site_id', $site->id)->get()->keyBy(fn ($r) => $r->page_key.'|'.$r->section_id);
        $out = [];
        foreach ($sites->config($site)['pages'] as $p) {
            foreach ($p['sections'] as $s) {
                if (! isset($s['source'])) {
                    continue;
                }
                $st = $state[$p['key'].'|'.$s['id']] ?? null;
                $out[] = [
                    'page' => $p['key'], 'page_title' => $p['title'], 'section' => $s['id'], 'type' => $s['type'],
                    'title' => $sections->get($s['type'])['title'] ?? $s['type'],
                    'source' => $s['source'],
                    'checked_at' => $st->checked_at ?? null, 'changed_at' => $st->changed_at ?? null, 'error' => $st->error ?? null,
                ];
            }
        }

        return $this->ok(['items' => $out, 'refresh_minutes' => (int) config('site.refresh_minutes', 5)]);
    }

    public function preview(Request $request, ContentReader $reader, SectionRegistry $sections): JsonResponse
    {
        $request->validate(['source' => 'required|array', 'type' => 'sometimes|string|max:41', 'slots' => 'sometimes|array']);
        $source = (array) $request->input('source');
        $source['limit'] = min(5, max(1, (int) ($source['limit'] ?? 5)));
        $slots = [];
        if ($request->filled('type')) {
            $slots = (array) ($sections->get((string) $request->input('type'))['slots'] ?? []);
        }
        foreach ((array) $request->input('slots', []) as $k => $t) {
            if (is_string($k) && preg_match('/^[a-z][a-z0-9_]{0,31}$/', $k) === 1) {
                $slots[$k] = ['type' => in_array($t, SectionRegistry::SLOT_TYPES, true) ? $t : 'text'];
            }
        }
        if ($slots === []) {
            throw SiteException::invalid([['path' => 'type', 'code' => 'required', 'message' => '要指定区块类型或槽位']]);
        }
        foreach (['system_id', 'column_id'] as $k) {
            if (! is_int($source[$k] ?? null) || $source[$k] <= 0) {
                throw SiteException::invalid([['path' => "source.$k", 'code' => 'required', 'message' => '请选择表单']]);
            }
        }
        foreach ((array) ($source['filter'] ?? []) as $i => $f) {
            if (! is_array($f) || ! in_array($f['op'] ?? '', ConfigValidator::FILTER_OPS, true) || ! is_string($f['field'] ?? null) || preg_match(\App\Site\Config\Formats::FIELD_ID, $f['field']) !== 1) {
                throw SiteException::invalid([['path' => "source.filter[$i].op", 'code' => 'bad_op', 'message' => '不支持的筛选条件']]);
            }
        }
        $source['map'] = array_filter((array) ($source['map'] ?? []), fn ($v) => is_string($v) && preg_match(\App\Site\Config\Formats::FIELD_ID, $v) === 1);
        if (isset($source['sort']) && (! is_array($source['sort']) || ! is_string($source['sort']['field'] ?? null) || preg_match(\App\Site\Config\Formats::FIELD_ID, $source['sort']['field']) !== 1)) {
            unset($source['sort']);
        }
        unset($source['viewer'], $source['drafts']);
        $actor = $this->actor($request);
        if (! $actor->isTenant()) {
            throw new SiteException(403, 'SITE_SOURCE_FORBIDDEN', '表单数据只有企业自己的管理员能试读');
        }
        // 试读的人只看得到自己在这张表单里有权限的记录和字段（XK）
        $r = $reader->readAs($actor->userId, $this->site($request), $source, $slots, 1, 5);

        return $this->ok($r);
    }
}
