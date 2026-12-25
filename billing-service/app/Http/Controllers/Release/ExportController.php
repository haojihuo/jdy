<?php

namespace App\Http\Controllers\Release;

use App\Billing\Release\Export\Exports;
use App\Billing\Support\Api;
use App\Billing\Support\BillingException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** 客户整包导出（契约 67 §18.4）。只有网关转发来的、企业超级管理员本人的请求。 */
class ExportController
{
    public function __construct(private readonly Exports $exports) {}

    public function index(Request $r): JsonResponse
    {
        return Api::ok($this->exports->index(...$this->me($r)));
    }

    public function start(Request $r): JsonResponse
    {
        [$cid, $role] = $this->me($r);
        $this->exports->mustSee($cid, $role);
        // 网关拿验证码去核对，通过了才带这个标记（客户端自己带来的，网关会先去掉）
        if ((string) $r->headers->get('X-Release-Export-Verified', '') !== '1') {
            throw Exports::refuse('EXPORT_VERIFY_REQUIRED');
        }
        $key = (string) $r->headers->get('Idempotency-Key', '');
        if (preg_match('/^[A-Za-z0-9_-]{8,80}$/', $key) !== 1) {
            throw BillingException::invalid('IDEMPOTENCY_KEY_REQUIRED', '请刷新页面再试');
        }
        [$row] = $this->exports->start($cid, $this->uid($r), $role, $key, $r->ip());

        return Api::ok($row, 'ok', 202);
    }

    public function show(Request $r, int $id): JsonResponse
    {
        return Api::ok($this->exports->show(...[...$this->me($r), $id]));
    }

    public function cancel(Request $r, int $id): JsonResponse
    {
        [$cid, $role] = $this->me($r);

        return Api::ok($this->exports->cancel($cid, $this->uid($r), $role, $id, $r->ip()));
    }

    /** 一段一段取，断了能接上。不带 Range 给整卷；多段、越界、看不懂的一律 416 */
    public function part(Request $r, int $id, int $no): Response
    {
        [$e, $p, $file] = $this->exports->part(...[...$this->me($r), $id, $no]);
        $size = (int) $p->bytes;
        $head = ['Accept-Ranges' => 'bytes', 'Cache-Control' => 'private, no-store', 'ETag' => '"'.$p->sha256.'"', 'X-Content-Type-Options' => 'nosniff'];
        $range = $r->headers->get('Range');
        [$from, $to, $status] = [0, $size - 1, 200];
        if ($range !== null) {
            $got = self::range($range, $size);
            if ($got === null) {
                return Api::fail('RANGE_NOT_SATISFIABLE', '要取的范围不对', 416)->withHeaders($head + ['Content-Range' => 'bytes */'.$size]);
            }
            [$from, $to] = $got;
            $status = 206;
            $head['Content-Range'] = "bytes $from-$to/$size";
        }
        $h = @fopen($file, 'rb');
        if ($h === false) {
            throw new BillingException('EXPORT_NOT_READY', '这一卷暂时取不到，请稍后再试', 503);
        }
        $this->exports->downloaded($e, $p, $this->uid($r), $r->ip(), $to - $from + 1);
        $name = '整包导出-'.$id.'-第'.$no.'卷.zip';

        return new StreamedResponse(static function () use ($h, $from, $to): void {
            fseek($h, $from);
            for ($left = $to - $from + 1; $left > 0 && ! feof($h) && ! connection_aborted(); $left -= strlen($buf)) {
                $buf = (string) fread($h, min(262144, $left));
                if ($buf === '') {
                    break;
                }
                echo $buf;
                if (ob_get_level() > 0) {
                    @ob_flush();
                }
                flush();
            }
            fclose($h);
        }, $status, $head + ['Content-Type' => 'application/zip', 'Content-Length' => (string) ($to - $from + 1),
            'Content-Disposition' => 'attachment; filename="export-'.$id.'-'.$no.'.zip"; filename*=UTF-8\'\''.rawurlencode($name)]);
    }

    /** @return array{int, int}|null */
    private static function range(string $h, int $size): ?array
    {
        if (preg_match('/^bytes=(\d{0,18})-(\d{0,18})$/', trim($h), $m) !== 1 || ($m[1] === '' && $m[2] === '')) {
            return null;
        }
        if ($m[1] === '') {
            return (int) $m[2] === 0 ? null : [max(0, $size - (int) $m[2]), $size - 1];
        }
        $from = (int) $m[1];
        $to = $m[2] === '' ? $size - 1 : min((int) $m[2], $size - 1);

        return $from >= $size || $from > $to ? null : [$from, $to];
    }

    /** @return array{int, string} */
    private function me(Request $r): array
    {
        return [(int) $r->attributes->get('company_id'), (string) $r->attributes->get('role')];
    }

    private function uid(Request $r): int
    {
        return (int) $r->attributes->get('user_id');
    }
}
