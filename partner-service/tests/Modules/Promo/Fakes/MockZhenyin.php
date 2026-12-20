<?php

namespace Tests\Modules\Promo\Fakes;

use App\Modules\Promo\Zhenyin\WebhookVerifier;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * 帧印 mock（契约 §5：服务器没有 docker / ffmpeg / postgres，用 mock HTTP 服务验证调用、回调签名与拉回成片）。
 * 按 jianji/apps/server/src/api/v1.ts 的接口形状应答：素材、模板、版本、出片（Idempotency-Key 语义同帧印：同键同内容回放、
 * 同键不同内容 409）、任务查询、/files 签名下载。complete() / fail() 模拟渲染结束，webhook() 生成带签名的回调。
 */
final class MockZhenyin
{
    public const BASE = 'https://zy.test';

    public const KEY = 'zy_live_test_only_not_a_real_key_000000';

    public const SECRET = 'whsec_test_only_not_a_real_secret';

    /** @var list<array{method:string, path:string, body:mixed, headers:array}> */
    public array $calls = [];

    public array $assets = [];

    /** id => ['latest_version'=>int, 'variables'=>array, 'body'=>array] */
    public array $templates = [];

    /** id => render view */
    public array $renders = [];

    /** idempotency key => [render id, request hash] */
    public array $idem = [];

    public int $seq = 0;

    public bool $down = false;

    public function handle(Request $r): PromiseInterface
    {
        $path = (string) parse_url($r->url(), PHP_URL_PATH);
        $m = $r->method();
        $this->calls[] = ['method' => $m, 'path' => $path, 'body' => $r->isMultipart() ? null : $r->data(), 'headers' => $r->headers()];
        if ($this->down) {
            return Http::response(['error' => ['code' => 'internal_error', 'message' => 'down']], 503);
        }
        if (str_starts_with($path, '/files/')) {
            return Http::response('FAKE-MP4-'.$path, 200, ['Content-Type' => 'video/mp4']);
        }
        if (($r->header('Authorization')[0] ?? '') !== 'Bearer '.self::KEY) {
            return Http::response(['error' => ['code' => 'unauthorized', 'message' => 'API Key 无效']], 401);
        }
        if ($m === 'POST' && $path === '/v1/assets') {
            $name = '';
            foreach ($r->data() as $part) {
                if (($part['name'] ?? '') === 'file') {
                    $name = (string) ($part['filename'] ?? '');
                }
            }
            $kind = preg_match('/\.(mp4|mov|webm)$/i', $name) ? 'video' : 'image';
            $id = 'ast_'.(++$this->seq);
            $this->assets[$id] = ['id' => $id, 'kind' => $kind, 'name' => $name];

            return Http::response(['id' => $id, 'kind' => $kind, 'mime' => $kind === 'video' ? 'video/mp4' : 'image/png', 'duration' => $kind === 'video' ? 15.0 : null,
                'ref' => 'asset:'.$id], 201);
        }
        if ($m === 'POST' && $path === '/v1/templates') {
            $id = 'tpl_'.(++$this->seq);
            $this->templates[$id] = ['latest_version' => null, 'variables' => [], 'body' => $r->data()];

            return Http::response(['id' => $id, 'name' => $r->data()['name'] ?? '', 'latest_version' => null, 'editor_url' => self::BASE.'/e/tok'.$this->seq,
                'editor_url_expires_at' => now()->addHours(6)->toIso8601String(), 'return_url' => $r->data()['return_url'] ?? null], 201);
        }
        if (preg_match('#^/v1/templates/([^/]+)(/.*)?$#', $path, $mm)) {
            $t = $this->templates[$mm[1]] ?? null;
            if (! $t) {
                return Http::response(['error' => ['code' => 'template_not_found', 'message' => '模板不存在']], 404);
            }
            $rest = $mm[2] ?? '';
            if ($m === 'POST' && $rest === '/editor-sessions') {
                return Http::response(['url' => self::BASE.'/e/sess'.(++$this->seq), 'expires_at' => now()->addHours(6)->toIso8601String(), 'mode' => $r->data()['mode'] ?? 'edit'], 201);
            }
            if ($m === 'GET' && $rest === '') {
                return Http::response(['id' => $mm[1], 'latest_version' => $t['latest_version'], 'variables' => $t['variables']]);
            }
            if ($m === 'GET' && preg_match('#^/versions/(\d+)$#', $rest, $vv)) {
                return Http::response(['version' => (int) $vv[1], 'variables' => $t['variables'], 'doc' => ['canvas' => ['ref_duration' => 15]]]);
            }
        }
        if ($m === 'POST' && $path === '/v1/renders') {
            $key = (string) ($r->header('Idempotency-Key')[0] ?? '');
            $body = json_decode(json_encode($r->data()), true);   // data() 是调用方原始数组（含 stdClass），统一转成数组
            $hash = md5(json_encode($body));
            if ($key !== '' && isset($this->idem[$key])) {
                [$rid, $h] = $this->idem[$key];
                if ($h !== $hash) {
                    return Http::response(['error' => ['code' => 'idempotency_conflict', 'message' => '同一个 Idempotency-Key 已用于内容不同的请求']], 409);
                }

                return Http::response($this->renders[$rid], 200, ['Idempotent-Replayed' => 'true']);
            }
            $tpl = $this->templates[$body['template_id'] ?? ''] ?? null;
            if (! $tpl) {
                return Http::response(['error' => ['code' => 'template_not_found', 'message' => '模板不存在']], 404);
            }
            foreach ($tpl['variables'] as $v) {
                if (($v['required'] ?? true) && ! isset(($body['variables'] ?? [])[$v['key']])) {
                    return Http::response(['error' => ['code' => 'invalid_variables', 'message' => '缺少必填变量 '.$v['key']]], 422);
                }
            }
            $id = 'rnd_'.(++$this->seq);
            $this->renders[$id] = ['id' => $id, 'status' => 'queued', 'progress' => 0, 'template_id' => $body['template_id'], 'version' => $body['version'] ?? null,
                'output' => null, 'output_expired' => false, 'error' => null, 'metadata' => $body['metadata'] ?? null, 'variables' => $body['variables'] ?? [],
                'callback_url' => $body['callback_url'] ?? null];
            if ($key !== '') {
                $this->idem[$key] = [$id, $hash];
            }

            return Http::response($this->renders[$id], 202);
        }
        if ($m === 'GET' && preg_match('#^/v1/renders/([^/]+)$#', $path, $mm)) {
            return isset($this->renders[$mm[1]]) ? Http::response($this->renders[$mm[1]])
                : Http::response(['error' => ['code' => 'render_not_found', 'message' => '渲染任务不存在']], 404);
        }

        return Http::response(['error' => ['code' => 'not_found', 'message' => '接口不存在']], 404);
    }

    /** 运营在编辑器里发布了一个版本 */
    public function publish(string $tplId, array $variables): void
    {
        $this->templates[$tplId]['latest_version'] = (int) ($this->templates[$tplId]['latest_version'] ?? 0) + 1;
        $this->templates[$tplId]['variables'] = $variables;
    }

    public function complete(string $id): array
    {
        $this->renders[$id]['status'] = 'succeeded';
        $this->renders[$id]['progress'] = 1;
        $this->renders[$id]['output'] = ['url' => self::BASE.'/files/outputs/'.$id.'.mp4?exp=9999999999&sig=abc', 'expires_at' => now()->addDays(7)->toIso8601String(),
            'size_bytes' => 20, 'width' => 1080, 'height' => 1920, 'duration' => 15.0];

        return $this->renders[$id];
    }

    public function fail(string $id, string $code = 'render_failed'): array
    {
        $this->renders[$id]['status'] = 'failed';
        $this->renders[$id]['error'] = ['code' => $code, 'message' => '渲染失败'];

        return $this->renders[$id];
    }

    /**
     * 按帧印 worker 的格式生成回调：[headers, raw body]
     *
     * @return array{0: array<string,string>, 1: string}
     */
    public function webhook(string $id, ?string $secret = null, ?int $t = null, ?string $delivery = null): array
    {
        $r = $this->renders[$id];
        $type = $r['status'] === 'succeeded' ? 'render.succeeded' : ($r['status'] === 'failed' ? 'render.failed' : 'render.canceled');
        $evt = $delivery ?? 'evt_'.(++$this->seq);
        $body = json_encode(['id' => $evt, 'type' => $type, 'created_at' => now()->toIso8601String(), 'data' => $r], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return [[
            'Content-Type' => 'application/json',
            'X-Zhenyin-Event' => $type,
            'X-Zhenyin-Delivery' => $evt,
            'X-Zhenyin-Signature' => WebhookVerifier::sign($secret ?? self::SECRET, $body, $t ?? time()),
        ], $body];
    }

    /** @return list<array> */
    public function callsTo(string $method, string $pathPrefix): array
    {
        return array_values(array_filter($this->calls, fn ($c) => $c['method'] === $method && str_starts_with($c['path'], $pathPrefix)));
    }

    public function lastRenderId(): string
    {
        return (string) array_key_last($this->renders);
    }
}
