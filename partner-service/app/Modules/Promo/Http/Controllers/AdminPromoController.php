<?php

namespace App\Modules\Promo\Http\Controllers;

use App\Modules\Promo\Support\PromoGate;
use App\Modules\Promo\Templates\TemplateService;
use App\Support\Api;
use App\Support\PartnerException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;

/** 平台端「推广模板」页（platform-manage_partner-promo-templates）：/api/v1/partner/admin/promo/**（partner.admin） */
final class AdminPromoController extends Controller
{
    public function __construct(private readonly TemplateService $templates) {}

    public function index(Request $r): JsonResponse
    {
        PromoGate::assertEnabled();

        return Api::ok(['items' => $this->templates->index($r->only(['status', 'zy_template'])), 'roles' => $this->roleOptions(),
            'zhenyin_configured' => app(\App\Modules\Promo\Zhenyin\ZhenyinClient::class)->configured(),
            // F3：底片直传上限（MB）与可收的格式，前端先校验
            'upload_mb' => (int) config('promo.upload_mb', 20), 'video_formats' => ['mp4', 'mov', 'webm']]);
    }

    public function show(int $id): JsonResponse
    {
        PromoGate::assertEnabled();

        return Api::ok($this->templates->show($id));
    }

    public function create(Request $r): JsonResponse
    {
        PromoGate::assertEnabled();
        $file = $r->file('video');
        if ($file !== null && ! $file->isValid()) {
            throw PartnerException::validation(['video' => ['底片上传失败：可能超过 '.(int) config('promo.upload_mb', 20).'MB 上传上限，请压缩后再传，或改填底片的 https 地址']]);
        }
        $roles = $r->input('roles', []);
        if (is_string($roles)) {
            $roles = array_filter(explode(',', $roles));
        }

        return Api::ok($this->templates->create(['title' => $r->input('title'), 'aspect' => $r->input('aspect'), 'category' => $r->input('category', 'general'),
            'roles' => $roles, 'video_url' => $r->input('video_url')], $file, $this->uid($r)), '模板已创建');
    }

    public function update(Request $r, int $id): JsonResponse
    {
        PromoGate::assertEnabled();

        return Api::ok($this->templates->update($id, $r->only(['title', 'category', 'roles', 'var_map']), $this->uid($r)));
    }

    public function editorLink(Request $r, int $id): JsonResponse
    {
        PromoGate::assertEnabled();

        return Api::ok($this->templates->editorLink($id, (string) $r->input('mode', 'edit')));
    }

    public function sync(Request $r, int $id): JsonResponse
    {
        PromoGate::assertEnabled();

        return Api::ok($this->templates->sync($id, $this->uid($r)), '已同步');
    }

    public function preview(Request $r, int $id): JsonResponse
    {
        PromoGate::assertEnabled();
        $sid = $r->input('subject_id');
        if ($sid !== null && $sid !== '' && (! ctype_digit((string) $sid) || ! DB::table('pt_subjects')->where('id', (int) $sid)->exists())) {
            throw PartnerException::validation(['subject_id' => ['服务商主体不存在']]);
        }

        return Api::ok($this->templates->preview($id, $sid ? (int) $sid : null, $this->uid($r)), '已提交预览');
    }

    public function refreshPreview(int $id): JsonResponse
    {
        PromoGate::assertEnabled();

        return Api::ok($this->templates->refreshPreview($id));
    }

    public function fileLink(Request $r, int $id): JsonResponse
    {
        PromoGate::assertEnabled();
        $kind = (string) $r->input('kind', 'preview');

        return Api::ok($this->templates->fileLink($id, $kind === 'cover' ? 'cover' : 'preview'));
    }

    public function cover(Request $r, int $id): JsonResponse
    {
        PromoGate::assertEnabled();
        $f = $r->file('cover');
        if (! $f || ! $f->isValid()) {
            throw PartnerException::validation(['cover' => ['请上传封面图片']]);
        }

        return Api::ok($this->templates->setCover($id, $f, $this->uid($r)));
    }

    public function list(Request $r, int $id): JsonResponse
    {
        PromoGate::assertEnabled();

        return Api::ok($this->templates->list($id, filter_var($r->input('precompute', false), FILTER_VALIDATE_BOOLEAN), $this->uid($r)), '已上架');
    }

    public function unlist(Request $r, int $id): JsonResponse
    {
        PromoGate::assertEnabled();

        return Api::ok($this->templates->unlist($id, $this->uid($r)), '已下架');
    }

    private function uid(Request $r): int
    {
        return (int) $r->attributes->get('user_id', 0);
    }

    /** @return list<array{code:string, name:string}> */
    private function roleOptions(): array
    {
        return DB::table('pt_role_types')->orderBy('id')->get(['code', 'name'])->map(fn ($x) => ['code' => (string) $x->code, 'name' => (string) $x->name])->all();
    }
}
