<?php

namespace App\SiteSafety\Http;

use App\Site\Support\SiteAudit;
use App\Site\Support\SiteException;
use App\SiteAdmin\Http\SiteAdminController;
use App\SiteAdmin\Support\AdminJson;
use App\SiteSafety\SafetyReviews;
use App\SiteSafety\SafetyScanner;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * 平台后台 · 内容安全（/api/v1/website-admin/safety/*）：审核单、敏感词库、外链规则、试一试。
 * 写操作权限点 ops:content:website-safety:edit（L2，网关判）；审核通过 / 驳回、词库改动都记审计。
 */
final class SafetyAdminController
{
    public function __construct(private readonly SafetyReviews $reviews) {}

    public function reviews(Request $request): JsonResponse
    {
        $status = in_array($request->query('status'), ['pending', 'history', 'all'], true) ? (string) $request->query('status') : 'pending';

        return AdminJson::ok($this->reviews->list($status, (int) $request->query('limit', 50)));
    }

    public function review(int $review): JsonResponse
    {
        return AdminJson::ok($this->reviews->get($review));
    }

    public function approve(Request $request, int $review): JsonResponse
    {
        return AdminJson::ok($this->reviews->approve($review, SiteAdminController::actor($request), AdminJson::userName($request), (string) $request->input('note', '')));
    }

    public function reject(Request $request, int $review): JsonResponse
    {
        return AdminJson::ok($this->reviews->reject($review, SiteAdminController::actor($request), AdminJson::userName($request), (string) $request->input('reason', '')));
    }

    // ---- 敏感词 ----

    public function words(Request $request): JsonResponse
    {
        $q = DB::table('site_safety_words');
        $kw = trim((string) $request->query('q', ''));
        if ($kw !== '') {
            $q->where('word', 'like', '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_substr($kw, 0, 50)).'%');
        }
        if (in_array($request->query('level'), ['block', 'review'], true)) {
            $q->where('level', $request->query('level'));
        }
        $total = (int) (clone $q)->count();
        $items = $q->orderByDesc('id')->limit(500)->get()->map(fn ($r) => self::word($r))->all();

        return AdminJson::ok(['items' => $items, 'total' => $total]);
    }

    public function addWords(Request $request): JsonResponse
    {
        $level = $request->input('level') === 'block' ? 'block' : 'review';
        $category = mb_substr(AdminJson::text($request->input('category', '')), 0, 32);
        $raw = $request->input('words');
        $list = is_array($raw) ? $raw : preg_split('/[\r\n,，、;；]+/u', (string) $raw);
        $words = [];
        foreach ((array) $list as $w) {
            $w = trim(AdminJson::text($w, 64));
            if ($w !== '' && mb_strlen($w) <= 32) {
                $words[mb_strtolower($w)] = $w;
            }
        }
        if ($words === []) {
            throw new SiteException(422, 'SITE_INVALID', '请输入至少一个词（每个不超过 32 字）', ['errors' => [['path' => 'words', 'code' => 'required', 'message' => '请输入词']]]);
        }
        if (count($words) > 500) {
            throw new SiteException(422, 'SITE_INVALID', '一次最多 500 个词', ['errors' => [['path' => 'words', 'code' => 'too_many', 'message' => '一次最多 500 个词']]]);
        }
        $actor = SiteAdminController::actor($request);
        $exists = DB::table('site_safety_words')->whereIn('word', array_values($words))->pluck('word')->map(fn ($w) => mb_strtolower((string) $w))->all();
        $added = 0;
        foreach ($words as $lower => $w) {
            if (in_array($lower, $exists, true)) {
                continue;
            }
            DB::table('site_safety_words')->insertOrIgnore([
                'word' => $w, 'level' => $level, 'category' => $category !== '' ? $category : null, 'enabled' => true,
                'created_by' => $actor->userId, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $added++;
        }
        SiteAudit::record($actor, 'safety.words_add', null, ['count' => $added, 'level' => $level], 'success', 2);

        return AdminJson::ok(['added' => $added, 'skipped' => count($words) - $added]);
    }

    public function updateWord(Request $request, int $word): JsonResponse
    {
        $row = DB::table('site_safety_words')->where('id', $word)->first();
        if ($row === null) {
            throw new SiteException(404, 'WORD_NOT_FOUND', '没有这个词');
        }
        $patch = [];
        if (in_array($request->input('level'), ['block', 'review'], true)) {
            $patch['level'] = $request->input('level');
        }
        if ($request->has('enabled')) {
            $patch['enabled'] = filter_var($request->input('enabled'), FILTER_VALIDATE_BOOL);
        }
        if ($request->has('category')) {
            $c = mb_substr(AdminJson::text($request->input('category')), 0, 32);
            $patch['category'] = $c !== '' ? $c : null;
        }
        if ($patch !== []) {
            DB::table('site_safety_words')->where('id', $word)->update($patch + ['updated_at' => now()]);
            SiteAudit::record(SiteAdminController::actor($request), 'safety.word_update', null, ['word' => (string) $row->word] + $patch, 'success', 2);
        }

        return AdminJson::ok(self::word(DB::table('site_safety_words')->where('id', $word)->first()));
    }

    public function deleteWord(Request $request, int $word): JsonResponse
    {
        $row = DB::table('site_safety_words')->where('id', $word)->first();
        if ($row === null) {
            throw new SiteException(404, 'WORD_NOT_FOUND', '没有这个词');
        }
        DB::table('site_safety_words')->where('id', $word)->delete();
        SiteAudit::record(SiteAdminController::actor($request), 'safety.word_delete', null, ['word' => (string) $row->word], 'success', 2);

        return AdminJson::ok(['deleted' => true]);
    }

    // ---- 外链规则 ----

    public function domains(): JsonResponse
    {
        return AdminJson::ok([
            'items' => DB::table('site_safety_domains')->orderBy('kind')->orderBy('domain')->limit(2000)->get()->map(fn ($r) => [
                'id' => (int) $r->id, 'domain' => (string) $r->domain, 'kind' => (string) $r->kind, 'note' => $r->note,
                'created_at' => AdminJson::iso($r->created_at),
            ])->all(),
            'mode' => (string) config('site_admin.safety_link_mode', 'review_unknown'),
        ]);
    }

    public function addDomain(Request $request): JsonResponse
    {
        $domain = self::normalizeDomain((string) $request->input('domain', ''));
        if ($domain === null) {
            throw new SiteException(422, 'SITE_INVALID', '域名格式不对（例：example.com，不带 http:// 与路径）', ['errors' => [['path' => 'domain', 'code' => 'format', 'message' => '域名格式不对']]]);
        }
        $kind = $request->input('kind') === 'deny' ? 'deny' : 'allow';
        $note = mb_substr(AdminJson::text($request->input('note', '')), 0, 100);
        if (DB::table('site_safety_domains')->where('domain', $domain)->exists()) {
            throw new SiteException(409, 'DOMAIN_EXISTS', '这个域名已经有规则了，先删掉再加');
        }
        $id = DB::table('site_safety_domains')->insertGetId([
            'domain' => $domain, 'kind' => $kind, 'note' => $note !== '' ? $note : null, 'created_at' => now(), 'updated_at' => now(),
        ]);
        SiteAudit::record(SiteAdminController::actor($request), 'safety.domain_add', null, ['domain' => $domain, 'kind' => $kind], 'success', 2);

        return AdminJson::ok(['id' => (int) $id, 'domain' => $domain, 'kind' => $kind, 'note' => $note !== '' ? $note : null], 201);
    }

    public function deleteDomain(Request $request, int $domain): JsonResponse
    {
        $row = DB::table('site_safety_domains')->where('id', $domain)->first();
        if ($row === null) {
            throw new SiteException(404, 'DOMAIN_NOT_FOUND', '没有这条规则');
        }
        DB::table('site_safety_domains')->where('id', $domain)->delete();
        SiteAudit::record(SiteAdminController::actor($request), 'safety.domain_delete', null, ['domain' => (string) $row->domain], 'success', 2);

        return AdminJson::ok(['deleted' => true]);
    }

    /** 试一试（不落库） */
    public function check(Request $request): JsonResponse
    {
        $text = (string) $request->input('text', '');
        if (trim($text) === '') {
            throw new SiteException(422, 'SITE_INVALID', '请输入要检查的文字', ['errors' => [['path' => 'text', 'code' => 'required', 'message' => '请输入文字']]]);
        }
        $r = app(SafetyScanner::class)->scanText($text);

        return AdminJson::ok(['hits' => $r['hits'], 'verdict' => $r['verdict']]);
    }

    public static function normalizeDomain(string $raw): ?string
    {
        $d = strtolower(trim($raw));
        $d = (string) preg_replace('#^[a-z]+://#', '', $d);
        $d = explode('/', $d)[0];
        $d = rtrim(explode(':', $d)[0], '.');
        if (str_starts_with($d, '*.')) {
            $d = substr($d, 2);
        }
        if (strlen($d) > 253 || preg_match('/^(?=.{1,253}$)([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{1,62}$/', $d) !== 1) {
            return null;
        }

        return $d;
    }

    /** @return array<string, mixed> */
    private static function word(object $r): array
    {
        return [
            'id' => (int) $r->id, 'word' => (string) $r->word, 'level' => (string) $r->level, 'category' => $r->category,
            'enabled' => (bool) $r->enabled, 'created_at' => AdminJson::iso($r->created_at),
        ];
    }
}
