<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Support\Jdy2\FormShareSchema;
use App\Support\Jdy2\FormShareService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

/**
 * jdy2 overlay 新增文件（G5，缺口第 7 项）：表单分享链接的两个匿名接口（不需要登录）。
 *
 *   GET  /api/v1/public/form-share/{token}         读表单结构：只给填写要用的字段（FormShareSchema::forPublic），不给任何记录数据
 *   POST /api/v1/public/form-share/{token}/submit  匿名提交 {root_values, subform_values}
 *
 * 企业、应用、栏目一律取自链接这一行，请求里带什么都不认（企业隔离）；token 是 32 字节随机数，查不到就是 404。
 * 停用、过期、份数满了、删掉了：立即失效（每次请求都查库，不缓存）。
 *
 * 防刷（平台没有图形验证码，只做限流）：
 *   读：同一 IP 每分钟 60 次；
 *   提交：同一 IP + 同一链接 10 分钟内成功 5 次（按库里记录算，多台网关一致）、尝试 10 次；同一 IP 每小时尝试 30 次；
 *   同一链接每小时成功 300 次。超出回 429。
 * 提交走 forms-service 的 POST /api/v1/forms/instances（和登录用户提交同一条保存 / 校验路径：必填、只读、数字、流水号、审批），
 * 以分享人身份落库，带 X-Jdy2-Submit-Source: share，修改历史里来源记为「分享链接」。
 */
class Jdy2FormSharePublicController extends Controller
{
    public function show(Request $request, string $token): JsonResponse
    {
        $ip = (string) $request->ip();
        if ($limited = $this->hit('g5share:read:'.$ip, 60, 60)) {
            return $limited;
        }
        $share = FormShareService::find($token);
        if ($err = FormShareService::state($share)) {
            return $this->error(...$err);
        }
        try {
            $form = FormShareService::resolveForm($share, false);
        } catch (\Throwable $e) {
            Log::warning('jdy2.form_share.show_failed', ['share_id' => (int) $share->id, 'error' => $e->getMessage()]);

            return $this->error(502, 'SHARE_CHECK_FAILED', '暂时无法打开，请稍后重试');
        }
        if (! $form['ok']) {
            return $this->error($form['status'], $form['code'], $form['message']);
        }

        return response()->json([
            'title' => $form['title'],
            'schema' => $form['public']['schema'],
            'expires_at' => $share->expires_at !== null ? date(DATE_ATOM, strtotime((string) $share->expires_at)) : null,
            'remaining' => $share->max_submissions !== null ? max(0, (int) $share->max_submissions - (int) $share->submit_count) : null,
        ]);
    }

    public function submit(Request $request, string $token): JsonResponse
    {
        $ip = (string) $request->ip();
        $ipHash = FormShareService::ipHash($ip);
        if ($limited = $this->hit('g5share:ip:'.$ipHash, 30, 3600)) {
            return $limited;
        }
        if (FormShareService::validToken($token) && ($limited = $this->hit('g5share:try:'.$ipHash.':'.$token, 10, 600))) {
            return $limited;
        }
        $share = FormShareService::find($token);
        if ($err = FormShareService::state($share)) {
            return $this->error(...$err);
        }
        $since = date('Y-m-d H:i:s', time() - 600);
        $mine = DB::table(FormShareService::LOG_TABLE)->where('share_id', $share->id)->where('ip_hash', $ipHash)->where('created_at', '>=', $since)->count();
        $all = DB::table(FormShareService::LOG_TABLE)->where('share_id', $share->id)->where('created_at', '>=', date('Y-m-d H:i:s', time() - 3600))->count();
        if ($mine >= 5 || $all >= 300) {
            return $this->error(429, 'SHARE_RATE_LIMITED', '提交太频繁了，请稍后再试', ['retry_after' => 600]);
        }

        if (strlen((string) $request->getContent()) > 512 * 1024) {
            return $this->error(413, 'SHARE_TOO_LARGE', '填写的内容太多了');
        }
        $root = $request->input('root_values');
        $subs = $request->input('subform_values', []);
        if (! is_array($root) || ($subs !== null && ! is_array($subs))) {
            return $this->error(422, 'SHARE_BAD_INPUT', '提交的内容格式不对');
        }

        try {
            $form = FormShareService::resolveForm($share, true);
        } catch (\Throwable $e) {
            Log::warning('jdy2.form_share.submit_check_failed', ['share_id' => (int) $share->id, 'error' => $e->getMessage()]);

            return $this->error(502, 'SHARE_CHECK_FAILED', '暂时无法提交，请稍后重试');
        }
        if (! $form['ok']) {
            return $this->error($form['status'], $form['code'], $form['message']);
        }
        [$rootValues, $subformValues] = FormShareSchema::filterValues($form['public']['allowed'], $root, $subs);

        if (! FormShareService::reserve((int) $share->id)) {
            return $this->error(410, 'SHARE_FULL', '这个链接收集的份数已满');
        }
        try {
            $r = Http::timeout(30)->acceptJson()
                ->withHeaders(FormShareService::formsHeaders($share) + $form['access_headers'] + ['X-Jdy2-Submit-Source' => 'share'])
                ->post(rtrim((string) config('atomic.forms_url'), '/').'/api/v1/forms/instances', [
                    'definition_id' => $form['definition_id'],
                    'submit_mode' => 'submit',
                    'root_values' => (object) $rootValues,
                    'subform_values' => (object) $subformValues,
                ]);
        } catch (\Throwable $e) {
            FormShareService::release((int) $share->id);
            Log::warning('jdy2.form_share.submit_failed', ['share_id' => (int) $share->id, 'error' => $e->getMessage()]);

            return $this->error(502, 'SHARE_SUBMIT_FAILED', '提交失败，请稍后重试');
        }
        if (! $r->successful()) {
            FormShareService::release((int) $share->id);
            if ($r->status() === 422) {
                $msg = trim((string) ($r->json('message') ?? ''));

                return $this->error(422, 'SHARE_INVALID', $msg !== '' ? $msg : '请检查必填项后再提交', is_array($r->json('errors')) ? ['errors' => $r->json('errors')] : []);
            }
            Log::warning('jdy2.form_share.submit_rejected', ['share_id' => (int) $share->id, 'status' => $r->status()]);

            return $this->error(502, 'SHARE_SUBMIT_FAILED', '提交失败，请稍后重试');
        }

        $instanceId = (string) ($r->json('mongo_instance_id') ?? $r->json('instance.mongo_instance_id') ?? '');
        DB::table(FormShareService::LOG_TABLE)->insert([
            'share_id' => (int) $share->id,
            'company_id' => (int) $share->company_id,
            'system_id' => (int) $share->system_id,
            'column_id' => (int) $share->column_id,
            'mongo_instance_id' => preg_match('/^[a-f0-9]{24}$/i', $instanceId) ? strtolower($instanceId) : null,
            'ip_hash' => $ipHash,
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        return response()->json(['ok' => true, 'message' => '提交成功'], 201);
    }

    private function hit(string $key, int $max, int $decay): ?JsonResponse
    {
        if (RateLimiter::tooManyAttempts($key, $max)) {
            return $this->error(429, 'SHARE_RATE_LIMITED', '操作太频繁了，请稍后再试', ['retry_after' => RateLimiter::availableIn($key)]);
        }
        RateLimiter::hit($key, $decay);

        return null;
    }

    /** @param  array<string, mixed>  $extra */
    private function error(int $status, string $code, string $message, array $extra = []): JsonResponse
    {
        return response()->json(['code' => $code, 'message' => $message] + $extra, $status);
    }
}
