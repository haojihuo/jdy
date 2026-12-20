<?php

namespace App\SitePartnerKit\Http\Controllers;

use App\Site\Support\SiteActor;
use App\Site\Support\SiteException;
use App\SitePartnerKit\KitService;
use App\SitePartnerKit\Models\KitPackage;
use App\SitePartnerKit\Models\KitVersion;
use App\SitePartnerKit\Package\ImageSniffer;
use App\SitePartnerKit\Package\KitIssues;
use App\SitePartnerKit\Package\PackageReader;
use App\SitePartnerKit\Support\KitJson;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 伙伴中心「官网素材」工作台：/api/v1/website/kit/*（site.tenant + kit.enabled + kit.partner）。
 * 所有查询都按 kit_partner_id 过滤：别家服务商的包一律 404。
 */
class KitWorkbenchController
{
    public function __construct(private readonly KitService $kit) {}

    private function partner(Request $r): int
    {
        return (int) $r->attributes->get('kit_partner_id');
    }

    private function actor(Request $r): SiteActor
    {
        $base = SiteActor::fromRequest($r);

        return new SiteActor('tenant', $base->userId, $base->companyId, null, $this->partner($r), $base->ip, $base->requestId);
    }

    public function me(Request $r): JsonResponse
    {
        return KitJson::ok([
            'partner_id' => $this->partner($r),
            'partner_name' => (string) $r->attributes->get('kit_partner_name', ''),
            'enabled' => true,
            'limits' => ['zip_mb' => 5, 'files' => (int) config('site_kit.max_files', 64), 'images' => (int) config('site_kit.max_images', 40)],
            'official_themes' => ['steady-blue', 'tech-dark', 'clean-white'],
            'behaviors' => ['carousel', 'tabs', 'accordion', 'lightbox'],
        ]);
    }

    public function index(Request $r): JsonResponse
    {
        $list = KitPackage::query()->where('partner_id', $this->partner($r))->orderByDesc('updated_at')->limit(200)->get();

        return KitJson::ok(['items' => $list->map(fn (KitPackage $p): array => $p->summary())->all()]);
    }

    public function store(Request $r): JsonResponse
    {
        $b = $r->validate(['kind' => 'required|string', 'key' => 'required|string|max:32', 'name' => 'required|string|max:40', 'from' => 'nullable|string|in:blank,example']);
        $base = SiteActor::fromRequest($r);
        $p = $this->kit->createPackage($this->partner($r), $base->companyId, $base->userId, $b['kind'], $b['key'], $b['name'], $b['from'] ?? 'blank');

        return KitJson::ok($this->detail($p));
    }

    public function show(Request $r, int $id): JsonResponse
    {
        return KitJson::ok($this->detail($this->kit->find($this->partner($r), $id)));
    }

    public function putFiles(Request $r, int $id): JsonResponse
    {
        $b = $r->validate(['files' => 'required|array|max:64', 'revision' => 'nullable|integer|min:1']);
        $p = $this->kit->find($this->partner($r), $id);
        $p = $this->kit->putFiles($p, $b['files'], isset($b['revision']) ? (int) $b['revision'] : null, SiteActor::fromRequest($r)->userId);

        return KitJson::ok(['revision' => $p->revision, 'package' => $p->summary()]);
    }

    /** 上传图片：multipart file + name（不带扩展名）+ dir（images / screenshots） */
    public function upload(Request $r, int $id): JsonResponse
    {
        $b = $r->validate([
            'file' => 'required|file|max:1024',
            'name' => ['required', 'string', 'regex:/^[a-z0-9][a-z0-9_-]{0,59}$/'],
            'dir' => 'nullable|string|in:images,screenshots',
            'revision' => 'nullable|integer|min:1',
        ]);
        $bytes = (string) file_get_contents($r->file('file')->getRealPath());
        $type = ImageSniffer::type($bytes);
        if ($type === null) {
            throw SiteException::invalid([['path' => 'file', 'code' => 'KIT_IMAGE_INVALID', 'message' => '只收 png / jpg / webp / gif（按文件内容判断，不收 SVG）']]);
        }
        $dir = $b['dir'] ?? 'images';
        if ($dir === 'screenshots' && ! in_array($b['name'], ['desktop', 'mobile'], true)) {
            throw SiteException::invalid([['path' => 'name', 'code' => 'invalid', 'message' => '截图只能叫 desktop / mobile']]);
        }
        if ($dir === 'screenshots' && $type === 'gif') {
            throw SiteException::invalid([['path' => 'file', 'code' => 'KIT_IMAGE_INVALID', 'message' => '截图只收 png / jpg / webp']]);
        }
        $ext = $type === 'jpeg' ? 'jpg' : $type;
        $path = $dir.'/'.$b['name'].'.'.$ext;
        $p = $this->kit->find($this->partner($r), $id);
        $changes = [$path => 'base64:'.base64_encode($bytes)];
        // 同名不同扩展名的旧文件一起替换掉
        foreach (array_keys((array) $p->files) as $old) {
            if ($old !== $path && str_starts_with($old, $dir.'/'.$b['name'].'.')) {
                $changes[$old] = null;
            }
        }
        $p = $this->kit->putFiles($p, $changes, isset($b['revision']) ? (int) $b['revision'] : null, SiteActor::fromRequest($r)->userId);

        return KitJson::ok(['path' => $path, 'revision' => $p->revision]);
    }

    public function validateDraft(Request $r, int $id): JsonResponse
    {
        $p = $this->kit->find($this->partner($r), $id);
        $issues = new KitIssues;
        $files = $this->kit->decodedFiles($p, $issues);
        $report = $this->kit->report($files, $issues, $this->partner($r), true);
        $p->last_check = ['ok' => $report['ok'], 'errors' => count($report['errors']), 'warnings' => count($report['warnings']), 'at' => now()->toIso8601String()];
        $p->save();

        return KitJson::ok($report);
    }

    /** 预览：{theme?, files?}（files 给了就预览没保存的改动，不落库） → {html: {主题: HTML}, errors} */
    public function preview(Request $r, int $id): JsonResponse
    {
        $b = $r->validate(['theme' => 'nullable|string|in:steady-blue,tech-dark,clean-white', 'files' => 'nullable|array|max:64']);
        $p = $this->kit->find($this->partner($r), $id);
        $map = (array) $p->files;
        foreach ((array) ($b['files'] ?? []) as $path => $content) {
            if ($content === null) {
                unset($map[$path]);
            } elseif (is_string($content)) {
                $map[$path] = $content;
            }
        }
        $issues = new KitIssues;
        $files = PackageReader::fromFileMap($map, $issues) ?? [];
        $html = $this->kit->previewHtml($files, $this->partner($r), $b['theme'] ?? null, $issues);

        return KitJson::ok(['html' => $html, 'errors' => $issues->errors, 'warnings' => $issues->warnings]);
    }

    public function submit(Request $r, int $id): JsonResponse
    {
        $b = $r->validate(['note' => 'nullable|string|max:500']);
        $p = $this->kit->find($this->partner($r), $id);
        $v = $this->kit->submit($p, $this->actor($r), $this->partner($r), (string) ($b['note'] ?? ''));

        return KitJson::ok($v->summary());
    }

    public function versions(Request $r, int $id): JsonResponse
    {
        $p = $this->kit->find($this->partner($r), $id);
        $list = KitVersion::query()->where('package_id', $p->id)->where('partner_id', $this->partner($r))->orderByDesc('seq')->get();
        // 在途版本向 Q1 兜底查一次市场侧状态（只展示，不改本地状态；本地状态以 Q1 回写为准）
        $live = $this->kit->marketStatus($list->whereIn('status', ['submitted', 'review'])->pluck('id')->all());

        return KitJson::ok(['items' => $list->map(fn (KitVersion $v): array => $v->summary() + ['market_live' => $live[$v->id] ?? null])->all()]);
    }

    /** 重新把停在 submitted、还没送达 Q1 的版本发给 Q1（Q1 当时不通时用） */
    public function resend(Request $r, int $id, int $vid): JsonResponse
    {
        $p = $this->kit->find($this->partner($r), $id);
        $v = KitVersion::query()->where(['id' => $vid, 'package_id' => $p->id, 'partner_id' => $this->partner($r)])->first();
        if ($v === null) {
            throw new SiteException(404, 'KIT_NOT_FOUND', '版本不存在');
        }

        return KitJson::ok($this->kit->resend($p, $v, $this->actor($r))->summary());
    }

    public function export(Request $r, int $id): Response
    {
        $p = $this->kit->find($this->partner($r), $id);
        $issues = new KitIssues;
        $zip = PackageReader::toZip($this->kit->decodedFiles($p, $issues));

        return response($zip, 200, [
            'Content-Type' => 'application/zip',
            'Content-Disposition' => 'attachment; filename="'.$p->kind.'-'.$p->key.'.zip"',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** 导入 zip（multipart file）：manifest 的 kind+key 已有草稿 → 覆盖文件；没有 → 新建 */
    public function import(Request $r): JsonResponse
    {
        $r->validate(['file' => 'required|file|max:5120']);
        $issues = new KitIssues;
        $files = PackageReader::fromZip((string) file_get_contents($r->file('file')->getRealPath()), $issues);
        if ($files === null) {
            throw new SiteException(422, 'SITE_INVALID', $issues->errors[0]['message'] ?? 'zip 不合法', ['errors' => $issues->errors]);
        }
        $m = json_decode($files['manifest.json'] ?? '', true);
        $kind = is_array($m) ? (string) ($m['kind'] ?? '') : '';
        $key = is_array($m) ? (string) ($m['key'] ?? '') : '';
        $name = is_array($m) && is_string($m['name'] ?? null) ? $m['name'] : $key;
        $base = SiteActor::fromRequest($r);
        $p = KitPackage::query()->where(['partner_id' => $this->partner($r), 'kind' => $kind, 'key' => $key])->first();
        if ($p === null) {
            $p = $this->kit->createPackage($this->partner($r), $base->companyId, $base->userId, $kind, $key, mb_substr($name, 0, 20) ?: $key, 'blank');
        }
        $changes = array_fill_keys(array_keys((array) $p->files), null);
        $p = $this->kit->putFiles($p, array_merge($changes, PackageReader::toFileMap($files)), null, $base->userId);

        return KitJson::ok($this->detail($p) + ['warnings' => $issues->warnings]);
    }

    public function destroy(Request $r, int $id): JsonResponse
    {
        $p = $this->kit->find($this->partner($r), $id);
        if (KitVersion::query()->where('package_id', $p->id)->whereIn('status', ['submitted', 'review', 'listed'])->exists()) {
            throw new SiteException(409, 'KIT_IN_USE', '有审核中或已上架的版本，不能删除（先在市场下架）');
        }
        $p->delete();

        return KitJson::ok(['deleted' => true]);
    }

    private function detail(KitPackage $p): array
    {
        return $p->summary() + ['files' => (array) $p->files];
    }
}
