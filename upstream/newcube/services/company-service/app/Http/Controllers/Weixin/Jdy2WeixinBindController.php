<?php

namespace App\Http\Controllers\Weixin;

use App\Http\Controllers\Controller;
use App\Jdy2Weixin\BindException;
use App\Jdy2Weixin\BindService;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * jdy2 overlay 新增文件（契约 product/31 第 6 节）：公众号绑定向导的接口。
 * 管理接口：企业号和操作人只认网关写的 X-Company-Id / X-User-Id，不看 query 里的 company_id；权限由 EnsureWeixinServiceEdit 查。
 */
class Jdy2WeixinBindController extends Controller
{
    public function __construct(private readonly BindService $bind) {}

    public function show(Request $r): JsonResponse
    {
        return $this->run($r, fn (int $cid) => $this->bind->state($cid));
    }

    public function account(Request $r): JsonResponse
    {
        return $this->run($r, fn (int $cid, int $uid) => $this->bind->setAccount($cid, $uid, $this->str($r, 'kind')));
    }

    public function credentials(Request $r): JsonResponse
    {
        return $this->run($r, fn (int $cid, int $uid) => $this->bind->setCredentials($cid, $uid, $this->str($r, 'appid'), $this->str($r, 'appsecret'), $this->version($r)));
    }

    public function domainFile(Request $r): JsonResponse
    {
        return $this->run($r, function (int $cid, int $uid) use ($r) {
            $file = $r->file('file');
            if ($file instanceof \Illuminate\Http\UploadedFile) {
                $name = $file->getClientOriginalName();
                // 多读一个字节就够判断「超过 1KB」，不把大文件整个读进来
                $content = $file->isValid() ? (string) file_get_contents($file->getRealPath(), false, null, 0, 1025) : '';
            } else {
                [$name, $content] = [$this->str($r, 'filename'), $this->str($r, 'content')];
            }

            return $this->bind->setDomainFile($cid, $uid, $name, $content);
        });
    }

    public function menu(Request $r): JsonResponse
    {
        return $this->run($r, fn (int $cid) => $this->bind->menu($cid));
    }

    public function publishMenu(Request $r): JsonResponse
    {
        return $this->run($r, fn (int $cid, int $uid) => $this->bind->setMenu($cid, $uid, $this->str($r, 'mode'), $r->boolean('confirm_replace'), $this->version($r)));
    }

    public function restoreMenu(Request $r): JsonResponse
    {
        return $this->run($r, fn (int $cid, int $uid) => $this->bind->restoreMenu($cid, $uid));
    }

    public function issueTicket(Request $r): JsonResponse
    {
        return $this->run($r, fn (int $cid) => $this->bind->issueTicket($cid));
    }

    public function ticketStatus(Request $r, string $ticket): JsonResponse
    {
        return $this->run($r, fn (int $cid) => $this->bind->ticketStatus($cid, $ticket));
    }

    public function login(Request $r): JsonResponse
    {
        return $this->run($r, function (int $cid, int $uid) use ($r) {
            if (! $r->has('enabled')) {
                throw new BindException('ENABLED_REQUIRED', '没有说明要打开还是关闭。', '刷新页面，再点一次开关。');
            }

            return $this->bind->setLogin($cid, $uid, $r->boolean('enabled'));
        });
    }

    public function destroy(Request $r): JsonResponse
    {
        return $this->run($r, fn (int $cid, int $uid) => $this->bind->unbind($cid, $uid));
    }

    // ---- 公开（网关限频）----

    public function h5Entry(Request $r): JsonResponse
    {
        $cid = $this->q($r, 'cid');

        return response()->json(['oa_login' => preg_match('/^[1-9]\d{0,17}$/', $cid) === 1 && $this->bind->loginEnabled((int) $cid)]);
    }

    public function testEntry(Request $r): JsonResponse
    {
        return $this->answer(fn () => ['company_id' => $this->bind->ticketEntry($this->q($r, 'ticket'))]);
    }

    public function testConfirm(Request $r): JsonResponse
    {
        return $this->answer(function () use ($r) {
            $code = $this->str($r, 'code');
            if (preg_match('/^[\x21-\x7E]{1,512}$/', $code) !== 1) {
                throw new BindException('CODE_REQUIRED', '微信没有返回授权结果。', '回到电脑点「换一张二维码」，用微信再扫一次。');
            }
            $this->bind->ticketConfirm($this->str($r, 'ticket'), $code);

            return ['status' => 'success', 'message' => '测试成功。'];
        });
    }

    // ---- 内部（users-service）----

    public function gate(Request $r): JsonResponse
    {
        return response()->json($this->bind->gate((int) $r->header('X-Company-Id', '0'), $this->str($r, 'ticket')));
    }

    /** @param Closure(int, int): array<string, mixed> $fn */
    private function run(Request $r, Closure $fn): JsonResponse
    {
        $cid = (int) $r->header('X-Company-Id', '0');
        $uid = (int) $r->header('X-User-Id', '0');
        if ($cid <= 0 || $uid <= 0) {
            // 上游的 EnsureWeixinServiceEdit 对「没带用户」的请求直接放行，这里不跟
            return response()->json(['code' => 'UNAUTHENTICATED', 'message' => '登录状态失效了。', 'action' => '请重新登录后再试。'], 401);
        }

        return $this->answer(fn () => $fn($cid, $uid));
    }

    /** @param Closure(): array<string, mixed> $fn */
    private function answer(Closure $fn): JsonResponse
    {
        try {
            return response()->json($fn())->header('Cache-Control', 'no-store');
        } catch (BindException $e) {
            return response()->json($e->body(), $e->status)->header('Cache-Control', 'no-store');
        }
    }

    private function str(Request $r, string $key): string
    {
        $v = $r->input($key);

        return is_string($v) ? $v : '';
    }

    private function q(Request $r, string $key): string
    {
        $v = $r->query($key);

        return is_string($v) ? $v : '';
    }

    private function version(Request $r): ?int
    {
        $v = $r->input('version');

        return is_int($v) || (is_string($v) && ctype_digit($v)) ? (int) $v : null;
    }
}
