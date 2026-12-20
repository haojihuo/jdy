<?php

namespace App\Modules\Promo\Templates;

use App\Modules\Promo\Renders\SignedLinks;
use App\Modules\Promo\Renders\VariableBuilder;
use App\Modules\Promo\Storage\PromoStorage;
use App\Modules\Promo\Support\Vars;
use App\Modules\Promo\Zhenyin\ZhenyinClient;
use App\Support\AuditLogger;
use App\Support\PartnerException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * 平台端模板中心（方案 §2.1 第 1–4 步）：
 *   新建（传底片 → 帧印建模板 → 编辑链接，新标签页打开）→ 运营在编辑器里排版并发布 →
 *   同步版本（读回变量，约定 key 自动映射）→ 补映射 → 样例服务商预览 → 上架（锁定版本与映射）/ 下架。
 * 状态：DRAFT → PREVIEWED（当前版本 + 映射预览成功）→ LISTED ⇄ UNLISTED。改映射或同步到新版本 → 回到 DRAFT（已上架的仍按锁定版本出片）。
 */
final class TemplateService
{
    public const ASPECTS = ['9:16', '16:9', '1:1'];

    public const VIDEO_MIMES = ['video/mp4', 'application/mp4', 'video/quicktime', 'video/webm'];

    public function __construct(
        private readonly ZhenyinClient $zy,
        private readonly VariableBuilder $vars,
        private readonly PromoStorage $storage,
    ) {}

    /** @param array<string, mixed> $d */
    public function create(array $d, ?UploadedFile $video, int $userId): array
    {
        $errors = [];
        $title = trim((string) ($d['title'] ?? ''));
        if ($title === '' || mb_strlen($title) > 80) {
            $errors['title'][] = '标题 1–80 字';
        }
        $aspect = (string) ($d['aspect'] ?? '');
        if (! in_array($aspect, self::ASPECTS, true)) {
            $errors['aspect'][] = '比例只能选 9:16、16:9、1:1';
        }
        $videoUrl = trim((string) ($d['video_url'] ?? ''));
        if (! $video && $videoUrl === '') {
            $errors['video'][] = '请上传底片，或填写底片的 https 地址';
        }
        if ($videoUrl !== '' && (! preg_match('#^https://\S{1,1000}$#', $videoUrl) || ! filter_var($videoUrl, FILTER_VALIDATE_URL))) {
            $errors['video_url'][] = '底片地址必须是 https 链接';
        }
        if ($video && ! in_array(strtolower((string) $video->getMimeType()), self::VIDEO_MIMES, true)) {
            $errors['video'][] = '底片只支持 MP4 / MOV / WebM，AVI、MKV 等格式请先转成 MP4 再上传';
        }
        $maxMb = (int) config('promo.upload_mb', 20);
        if ($video && (int) $video->getSize() > $maxMb * 1024 * 1024) {
            $errors['video'][] = '底片不能超过 '.$maxMb.'MB，请压缩后再传，或改填底片的 https 地址';
        }
        if ($errors) {
            throw PartnerException::validation($errors);
        }
        $meta = $this->meta($d);

        $assetId = null;
        $duration = null;
        if ($video) {
            $a = $this->zy->uploadAsset((string) file_get_contents($video->getRealPath()), 'base-'.date('YmdHis').'.'.($video->getClientOriginalExtension() ?: 'mp4'),
                (string) $video->getMimeType());
            if (($a['kind'] ?? '') !== 'video' || ! preg_match('/^[A-Za-z0-9_-]{1,64}$/', (string) ($a['id'] ?? ''))) {
                throw new PartnerException('ZHENYIN_BAD_RESPONSE', '底片上传后视频服务返回的不是视频素材', 502);
            }
            $assetId = (string) $a['id'];
            $duration = isset($a['duration']) ? round((float) $a['duration'], 2) : null;
        }
        $t = $this->zy->createTemplate($title, $aspect, $assetId, $this->returnUrl());
        $zyId = (string) ($t['id'] ?? '');
        if (! preg_match('/^[A-Za-z0-9_-]{1,64}$/', $zyId)) {
            throw new PartnerException('ZHENYIN_BAD_RESPONSE', '视频服务返回的模板编号不对', 502);
        }
        $id = DB::table('pv_templates')->insertGetId([
            'zy_template_id' => $zyId, 'title' => $title, 'aspect' => $aspect, 'duration' => $duration,
            'base_asset_id' => $assetId, 'base_video_url' => $assetId ? null : $videoUrl,
            'status' => 'DRAFT', 'created_by' => $userId, 'created_at' => now(), 'updated_at' => now(),
        ] + $meta);
        $this->audit('promo.template.create', $id, ['zy_template_id' => $zyId], $userId);

        return ['template' => $this->show($id), 'editor_url' => (string) ($t['editor_url'] ?? ''), 'editor_url_expires_at' => $t['editor_url_expires_at'] ?? null];
    }

    /** 重新签发编辑链接（edit / view），在新标签页打开 */
    public function editorLink(int $id, string $mode): array
    {
        $t = $this->row($id);
        $r = $this->zy->editorSession($t->zy_template_id, $mode === 'view' ? 'view' : 'edit', $this->returnUrl());

        return ['url' => (string) ($r['url'] ?? ''), 'expires_at' => $r['expires_at'] ?? null, 'mode' => $r['mode'] ?? $mode];
    }

    /** 同步版本：读回帧印最新发布版本的变量清单，保留已有映射，新增的约定 key 自动映射 */
    public function sync(int $id, int $userId): array
    {
        $t = $this->row($id);
        $info = $this->zy->template($t->zy_template_id);
        $ver = (int) ($info['latest_version'] ?? 0);
        if ($ver <= 0) {
            throw PartnerException::stateConflict('unpublished', ['published'], '模板还没在编辑器里发布过，先去编辑器点「发布」');
        }
        $snap = $this->zy->version($t->zy_template_id, $ver);
        $schema = Vars::normalizeSchema((array) ($snap['variables'] ?? $info['variables'] ?? []));
        $old = json_decode((string) $t->var_map_json, true) ?: [];
        $map = [];
        foreach ($schema as $v) {
            $prev = $old[$v['key']] ?? null;
            $map[$v['key']] = is_array($prev) && in_array($prev['source'] ?? '', Vars::sourcesFor($v['type']), true) ? $prev : Vars::auto($v['key'], $v['type']);
        }
        $upd = ['synced_version' => $ver, 'var_schema_json' => json_encode($schema, JSON_UNESCAPED_UNICODE), 'var_map_json' => json_encode($map, JSON_UNESCAPED_UNICODE),
            'updated_at' => now()];
        if (in_array($t->status, ['DRAFT', 'PREVIEWED', 'UNLISTED'], true) && ((int) $t->synced_version !== $ver)) {
            $upd['status'] = $t->status === 'UNLISTED' ? 'UNLISTED' : 'DRAFT';
        }
        $canvasSec = $snap['doc']['canvas']['ref_duration'] ?? null;
        if ($t->duration === null && is_numeric($canvasSec)) {
            $upd['duration'] = round((float) $canvasSec, 2);
        }
        DB::table('pv_templates')->where('id', $id)->update($upd);
        $this->audit('promo.template.sync', $id, ['version' => $ver], $userId);

        return $this->show($id);
    }

    /** 改标题 / 分类 / 适用角色 / 变量映射。改了映射：已有预览失效（上架中的模板仍按锁定映射出片） */
    public function update(int $id, array $d, int $userId): array
    {
        $t = $this->row($id);
        $upd = $this->meta($d, $t);
        if (array_key_exists('title', $d)) {
            $title = trim((string) $d['title']);
            if ($title === '' || mb_strlen($title) > 80) {
                throw PartnerException::validation(['title' => ['标题 1–80 字']]);
            }
            $upd['title'] = $title;
        }
        if (array_key_exists('var_map', $d)) {
            $schema = json_decode((string) $t->var_schema_json, true) ?: [];
            if ($schema === []) {
                throw PartnerException::stateConflict('not_synced', ['synced'], '先同步版本，再配变量映射');
            }
            $in = (array) $d['var_map'];
            $map = [];
            foreach ($schema as $v) {
                $m = (array) ($in[$v['key']] ?? ['source' => Vars::NONE]);
                $src = (string) ($m['source'] ?? Vars::NONE);
                if (! in_array($src, Vars::sourcesFor($v['type']), true)) {
                    throw PartnerException::validation(['var_map.'.$v['key'] => ['变量「'.$v['label'].'」不能用来源 '.$src]]);
                }
                $map[$v['key']] = $src === Vars::FIXED ? ['source' => $src, 'value' => mb_substr(trim((string) ($m['value'] ?? '')), 0, 2000)] : ['source' => $src];
            }
            $upd['var_map_json'] = json_encode($map, JSON_UNESCAPED_UNICODE);
            if ($t->status === 'PREVIEWED' && $this->mapHash((int) $t->synced_version, $map) !== $t->preview_hash) {
                $upd['status'] = 'DRAFT';
            }
        }
        $upd['updated_at'] = now();
        DB::table('pv_templates')->where('id', $id)->update($upd);
        $this->audit('promo.template.update', $id, array_keys($d), $userId);

        return $this->show($id);
    }

    /** 样例预览：用样例服务商（或指定的真实服务商主体）出一条完整成片，完成后可在线看 */
    public function preview(int $id, ?int $subjectId, int $userId): array
    {
        $t = $this->row($id);
        $schema = json_decode((string) $t->var_schema_json, true) ?: [];
        $map = json_decode((string) $t->var_map_json, true) ?: [];
        if (! $t->synced_version) {
            throw PartnerException::stateConflict('not_synced', ['synced'], '先同步版本');
        }
        if ($issues = Vars::issues($schema, $map)) {
            throw new PartnerException('PROMO_MAP_INCOMPLETE', '变量映射还不完整', 422, ['issues' => $issues]);
        }
        $s = 'p'.substr(bin2hex(random_bytes(3)), 0, 5);
        $built = $this->vars->build($schema, $map, $subjectId, 'submit', $s);
        if ($built['missing']) {
            throw new PartnerException('PROMO_VARS_MISSING', $subjectId ? '这个服务商的资料不全，换一个或用样例服务商' : '样例数据不全', 422, ['missing' => $built['missing']]);
        }
        $body = array_filter([
            'template_id' => $t->zy_template_id,
            'version' => (int) $t->synced_version,
            'source' => $t->base_asset_id ? ['asset_id' => $t->base_asset_id] : ['video_url' => $t->base_video_url],
            'variables' => (object) $built['values'],
            'output' => ['quality' => 'medium'],
            'callback_url' => self::callbackUrl(),
            'metadata' => ['pv_kind' => 'preview', 'pv_template_id' => (string) $id],
        ], static fn ($v) => $v !== null);
        $r = $this->zy->createRender($body, 'pv-preview-'.$id.'-'.bin2hex(random_bytes(6)));
        DB::table('pv_templates')->where('id', $id)->update([
            'preview_render_id' => (string) ($r['id'] ?? ''), 'preview_version' => (int) $t->synced_version, 'preview_status' => 'queued',
            // RP R-08：用真实服务商预览的成片带着它的电话 / 二维码，不能拿来当所有伙伴看到的封面——指纹里混入主体，上架时对不上，必须用样例服务商预览
            'preview_error' => null, 'preview_hash' => $subjectId ? hash('sha256', $this->mapHash((int) $t->synced_version, $map).'|subject|'.$subjectId) : $this->mapHash((int) $t->synced_version, $map), 'updated_at' => now(),
        ]);
        if (($r['status'] ?? '') === 'succeeded') {
            $this->onPreviewResult($id, $r);
        }
        $this->audit('promo.template.preview', $id, ['subject_id' => $subjectId], $userId);

        return $this->show($id);
    }

    /** 帧印回调或轮询拿到预览结果 */
    public function onPreviewResult(int $id, array $render): void
    {
        $t = DB::table('pv_templates')->where('id', $id)->first();
        if (! $t || $t->preview_render_id !== ($render['id'] ?? null)) {
            return;
        }
        $st = (string) ($render['status'] ?? '');
        if (in_array($st, ['queued', 'running'], true)) {
            DB::table('pv_templates')->where('id', $id)->update(['preview_status' => $st, 'updated_at' => now()]);

            return;
        }
        if ($st !== 'succeeded') {
            DB::table('pv_templates')->where('id', $id)->update(['preview_status' => 'failed', 'preview_error' => mb_substr((string) ($render['error']['message'] ?? $st), 0, 255), 'updated_at' => now()]);

            return;
        }
        $url = (string) ($render['output']['url'] ?? '');
        $tmp = tempnam(sys_get_temp_dir(), 'pvp');
        try {
            $this->zy->download($url, $tmp);
            // 每次预览独立的键：再预览不会覆盖已上架模板正在当封面用的那一份（RP R-08）
            $key = 'previews/'.$id.'-v'.(int) $t->preview_version.'-'.bin2hex(random_bytes(4)).'.mp4';
            $this->storage->put($key, $tmp, 'video/mp4');
        } catch (\Throwable $e) {
            @unlink($tmp);
            Log::warning('promo.preview_fetch_failed', ['template_id' => $id, 'error' => $e->getMessage()]);
            DB::table('pv_templates')->where('id', $id)->update(['preview_status' => 'failed', 'preview_error' => '预览成片拉取失败', 'updated_at' => now()]);

            return;
        }
        $map = json_decode((string) $t->var_map_json, true) ?: [];
        $current = $this->mapHash((int) $t->synced_version, $map) === $t->preview_hash;
        DB::table('pv_templates')->where('id', $id)->update(['preview_status' => 'succeeded', 'preview_key' => $key, 'preview_error' => null,
            'status' => $current && $t->status === 'DRAFT' ? 'PREVIEWED' : $t->status, 'updated_at' => now()]);
    }

    /** 管理员手动刷新预览状态（回调没到时） */
    public function refreshPreview(int $id): array
    {
        $t = $this->row($id);
        if ($t->preview_render_id && in_array($t->preview_status, ['queued', 'running'], true)) {
            $this->onPreviewResult($id, $this->zy->render($t->preview_render_id));
        }

        return $this->show($id);
    }

    /** 上架：锁定当前同步版本与映射；必须预览通过 */
    public function list(int $id, bool $precompute, int $userId): array
    {
        return DB::transaction(function () use ($id, $precompute, $userId) {
            $t = DB::table('pv_templates')->where('id', $id)->lockForUpdate()->first();
            if (! $t) {
                throw new PartnerException('NOT_FOUND', '模板不存在', 404);
            }
            $schema = json_decode((string) $t->var_schema_json, true) ?: [];
            $map = json_decode((string) $t->var_map_json, true) ?: [];
            if (! $t->synced_version) {
                throw PartnerException::stateConflict('not_synced', ['synced'], '先同步版本');
            }
            if ($issues = Vars::issues($schema, $map)) {
                throw new PartnerException('PROMO_MAP_INCOMPLETE', '必填变量还没有数据来源，不能上架', 422, ['issues' => $issues]);
            }
            $hash = $this->mapHash((int) $t->synced_version, $map);
            if ($t->preview_status !== 'succeeded' || $t->preview_hash !== $hash || (int) $t->preview_version !== (int) $t->synced_version) {
                throw PartnerException::stateConflict((string) $t->status, ['PREVIEWED'], '当前版本和映射还没有用样例服务商预览通过，先预览');
            }
            DB::table('pv_templates')->where('id', $id)->update([
                'status' => 'LISTED', 'listed_version' => (int) $t->synced_version, 'listed_map_json' => $t->var_map_json, 'listed_schema_json' => $t->var_schema_json,
                'precompute' => $precompute, 'precompute_done_at' => null,
                'listed_by' => $userId, 'listed_at' => now(), 'updated_at' => now(),
                'cover_key' => $t->cover_key ?: $t->preview_key,
            ]);
            $this->audit('promo.template.list', $id, ['version' => (int) $t->synced_version, 'precompute' => $precompute], $userId);

            return $this->show($id);
        });
    }

    public function unlist(int $id, int $userId): array
    {
        $t = $this->row($id);
        if ($t->status !== 'LISTED') {
            throw PartnerException::stateConflict((string) $t->status, ['LISTED'], '模板不在上架状态');
        }
        DB::table('pv_templates')->where('id', $id)->update(['status' => 'UNLISTED', 'precompute' => false, 'updated_at' => now()]);
        $this->audit('promo.template.unlist', $id, [], $userId);

        return $this->show($id);
    }

    public function setCover(int $id, UploadedFile $file, int $userId): array
    {
        $this->row($id);
        $mime = strtolower((string) $file->getMimeType());
        if (! in_array($mime, ['image/png', 'image/jpeg', 'image/webp'], true) || $file->getSize() > 2 * 1024 * 1024) {
            throw PartnerException::validation(['cover' => ['封面只支持 PNG / JPG / WebP，不超过 2MB']]);
        }
        $key = 'covers/'.$id.'-'.bin2hex(random_bytes(4)).'.'.['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp'][$mime];
        $tmp = tempnam(sys_get_temp_dir(), 'pvc');
        copy($file->getRealPath(), $tmp);
        $this->storage->put($key, $tmp, $mime);
        DB::table('pv_templates')->where('id', $id)->update(['cover_key' => $key, 'updated_at' => now()]);
        $this->audit('promo.template.cover', $id, [], $userId);

        return $this->show($id);
    }

    /** @return list<array<string, mixed>> */
    public function index(array $q): array
    {
        $rows = DB::table('pv_templates')
            ->when(! empty($q['status']), fn ($x) => $x->where('status', (string) $q['status']))
            ->when(! empty($q['zy_template']), fn ($x) => $x->where('zy_template_id', (string) $q['zy_template']))
            ->orderByDesc('id')->limit(200)->get();

        return $rows->map(fn ($t) => $this->shape($t, false))->all();
    }

    public function show(int $id): array
    {
        return $this->shape($this->row($id), true);
    }

    private function audit(string $action, int $id, mixed $after, int $userId): void
    {
        app(AuditLogger::class)->log(app()->runningInConsole() ? null : request(), $action, 'pv_template', $id, null, $after, $userId);
    }

    public static function callbackUrl(): ?string
    {
        $base = (string) config('promo.callback_base');

        return $base !== '' ? $base.'/api/v1/partner-public/promo/zhenyin/webhook' : null;
    }

    public function mapHash(int $version, array $map): string
    {
        return hash('sha256', $version.'|'.Vars::canonical($map));
    }

    private function returnUrl(): ?string
    {
        $u = (string) config('promo.editor_return_url');

        return $u !== '' ? $u : null;
    }

    private function meta(array $d, ?object $t = null): array
    {
        $out = [];
        if (array_key_exists('category', $d) || ! $t) {
            $cat = trim((string) ($d['category'] ?? 'general'));
            if (! preg_match('/^[\p{Han}A-Za-z0-9_-]{1,32}$/u', $cat)) {
                throw PartnerException::validation(['category' => ['分类 1–32 个字（中文、字母、数字）']]);
            }
            $out['category'] = $cat;
        }
        if (array_key_exists('roles', $d) || ! $t) {
            $roles = array_values(array_unique(array_filter(array_map('strval', (array) ($d['roles'] ?? [])), static fn ($r) => preg_match('/^[A-Z0-9_]{1,32}$/', $r))));
            $out['roles_json'] = json_encode($roles);
        }

        return $out;
    }

    private function row(int $id): object
    {
        $t = DB::table('pv_templates')->where('id', $id)->first();
        if (! $t) {
            throw new PartnerException('NOT_FOUND', '模板不存在', 404);
        }

        return $t;
    }

    private function shape(object $t, bool $detail): array
    {
        $schema = json_decode((string) $t->var_schema_json, true) ?: [];
        $map = json_decode((string) $t->var_map_json, true) ?: [];
        $out = [
            'id' => (int) $t->id, 'zy_template_id' => $t->zy_template_id, 'title' => $t->title, 'category' => $t->category, 'aspect' => $t->aspect,
            'duration' => $t->duration !== null ? (float) $t->duration : null, 'roles' => json_decode((string) $t->roles_json, true) ?: [],
            'status' => $t->status, 'synced_version' => $t->synced_version !== null ? (int) $t->synced_version : null,
            'listed_version' => $t->listed_version !== null ? (int) $t->listed_version : null,
            'has_new_version' => $t->status === 'LISTED' && (int) $t->synced_version !== (int) $t->listed_version,
            'preview_status' => $t->preview_status, 'preview_error' => $t->preview_error, 'precompute' => (bool) $t->precompute,
            'precompute_done_at' => $t->precompute_done_at, 'listed_at' => $t->listed_at, 'updated_at' => $t->updated_at,
            'has_cover' => (bool) $t->cover_key,
        ];
        if ($detail) {
            $out['variables'] = $schema;
            $out['var_map'] = (object) $map;
            $out['issues'] = $t->synced_version ? Vars::issues($schema, $map) : [['key' => '', 'message' => '还没有同步版本']];
            $out['preview_current'] = $t->preview_status === 'succeeded' && $t->preview_hash === $this->mapHash((int) $t->synced_version, $map);
            $out['sources'] = ['text' => Vars::sourcesFor('text'), 'image' => Vars::sourcesFor('image'), 'audio' => Vars::sourcesFor('audio')];
            $out['source_labels'] = array_map(static fn ($c) => $c[1], Vars::CONVENTION) + [Vars::FIXED => '固定值', Vars::NONE => '留空（仅可选变量）'];
            $out['base'] = $t->base_asset_id ? ['asset_id' => $t->base_asset_id] : ['video_url' => $t->base_video_url];
            $out['renders'] = (int) DB::table('pv_renders')->where('template_id', $t->id)->count();
        }

        return $out;
    }

    /** 管理端预览 / 封面的签名链接（owner=0） */
    public function fileLink(int $id, string $kind): array
    {
        $t = $this->row($id);
        $key = $kind === 'cover' ? ($t->cover_key ?: $t->preview_key) : $t->preview_key;
        if (! $key) {
            throw new PartnerException('NOT_FOUND', $kind === 'cover' ? '还没有封面' : '还没有预览成片', 404);
        }

        return SignedLinks::make($kind, $id, 0);
    }
}
