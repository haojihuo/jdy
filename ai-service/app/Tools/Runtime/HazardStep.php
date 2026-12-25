<?php

namespace App\Tools\Runtime;

use App\Models\AiToolRun;
use App\Tools\Capabilities\HazardApi;
use App\Tools\Definition\ToolDefinition;

/**
 * 一次隐患识别（logic.mode = hazard）：把照片和说明交给隐患识别服务，把回答整理成工具的出参，成功后按固定点数记账。
 *
 * 回答里的依据原样转述，不改写、不补充：
 *   - 法律法规、强制性标准带条文摘录；
 *   - 推荐性标准接口不给原文（withheld），只写条号并注明「原文未提供」；
 *   - 接口自己拿不准的（unsure）单列在「待核实」后面。
 */
class HazardStep
{
    /** 单张图片交给接口前的大小上限（字节）；超过就缩小重存 */
    private const IMAGE_MAX_BYTES = 3_500_000;

    /** 一次请求里图片合计的大小上限（字节）：接口整个请求不能超过 16 MB，base64 要多占三分之一 */
    private const IMAGES_TOTAL_BYTES = 11_000_000;

    /** 接口收的图片格式 */
    private const MIMES = ['image/jpeg', 'image/png', 'image/webp'];

    public function __construct(
        private readonly HazardApi $api,
        private readonly FixedCharge $charge,
    ) {}

    /**
     * @return array{outputs: array<string, mixed>, confidence: array<string, float>, evidence: array, sources: array, notes: string, model: string, warnings: list<string>, repair_rounds: int}
     *
     * @throws ToolException
     */
    public function run(ToolDefinition $def, ResolvedInputs $resolved, RunContext $ctx, AiToolRun $run): array
    {
        $warnings = [];
        $images = $resolved->images;
        if (count($images) > HazardApi::MAX_IMAGES) {
            $warnings[] = '隐患识别一次最多看 '.HazardApi::MAX_IMAGES.' 张照片，只识别了前 '.HazardApi::MAX_IMAGES.' 张';
            $images = array_slice($images, 0, HazardApi::MAX_IMAGES);
        }
        $description = trim($resolved->text('description'));
        if (mb_strlen($description) > HazardApi::MAX_DESCRIPTION) {
            $description = mb_substr($description, 0, HazardApi::MAX_DESCRIPTION);
            $warnings[] = '现场说明超过 '.HazardApi::MAX_DESCRIPTION.' 字，后面的没有送去识别';
        }
        if ($images === [] && $description === '') {
            throw ToolException::badRequest('请先上传现场照片，或者填写现场说明');
        }

        $limit = $images === [] ? self::IMAGE_MAX_BYTES : min(self::IMAGE_MAX_BYTES, intdiv(self::IMAGES_TOTAL_BYTES, count($images)));
        $payload = array_map(fn (array $img): array => $this->fit($img, $limit), $images);

        // 统一点数：调外部接口前先冻结（余额不够不调），成了结算、失败全退；同一次运行重试只冻结一笔
        try {
            $hold = \App\Billing\PointsGate::holdFixed($ctx->companyId, $ctx->userId, 'hazard', 'ai:hazard:run:'.$run->id, '隐患识别 '.max(1, count($payload)).' 张照片');
        } catch (\App\Support\Billing\BillingDenied $e) {
            // 只有没带原因代号、确实是点数不够的老回包，才在这里说「买点数包」；
            // 带了原因、或者不是点数的事，状态、代号、原话、data 都照 billing 的。仍包成 ToolException：后台跑时不算任务出错
            $d = $e->data();
            if ($e->errorCode() === 'QUOTA_EXCEEDED' && (string) ($d['reason'] ?? '') === '' && ($d['meter'] ?? 'points') === 'points') {
                throw ToolException::badRequest('点数不够，隐患识别要 5 点。可以在费用中心买点数包后再试');
            }

            throw new ToolException($e->getMessage(), $e->errorCode(), $e->status, false, ['data' => $e->body['data'] ?? null]);
        }
        try {
            $result = $this->api->ask(
                $payload,
                $description,
                mb_substr(trim($resolved->text('industry')), 0, 50),
                mb_substr(trim($resolved->text('region')), 0, 50),
            );
        } catch (\Throwable $e) {
            \App\Billing\PointsGate::finishFixed($ctx->companyId, $ctx->userId, $hold, false);

            throw $e;
        }
        // 后面整理结果、存库都成了才真的扣；没做成退回（ChargeScope）
        \App\Billing\ChargeScope::later(
            static fn () => \App\Billing\PointsGate::finishFixed($ctx->companyId, $ctx->userId, $hold, true),
            static fn () => \App\Billing\PointsGate::finishFixed($ctx->companyId, $ctx->userId, $hold, false),
        );
        // 成本账照旧（ai_usage_ledger，模型 hazard-api）；点数模式下 billing 把它当成本，不再另扣
        $this->charge->record($ctx, $run, HazardApi::MODEL, max(0.0, (float) config('tools.hazard.points', 5)));

        $hazards = array_values(array_filter((array) ($result['hazards'] ?? []), 'is_array'));
        $rows = [];
        $weak = [];
        foreach ($hazards as $i => $h) {
            $status = (string) ($h['basis_status'] ?? '');
            if ($status !== '' && $status !== 'sufficient') {
                $weak[] = $i + 1;
            }
            $rows[] = [
                'description' => $this->str($h['description'] ?? ''),
                'category' => $this->str($h['category'] ?? ''),
                'risk_level' => $this->str($h['risk_level'] ?? ''),
                'legal_basis' => $this->basisText($h),
                'rectification' => $this->str($h['rectification'] ?? ''),
                'basis_status' => $this->str($h['basis_status_text'] ?? ''),
                'scene' => $this->joined($h['scene'] ?? []),
                'domain' => $this->joined($h['domain'] ?? []),
                'source' => 'AI 识别',
            ];
        }
        if ($weak !== []) {
            $warnings[] = '第 '.implode('、', $weak).' 条隐患的依据不充分，请人工核对后再用';
        }

        $count = count($rows);
        $outputs = [
            'hazards' => $rows,
            'hazard_count' => $count,
            'summary' => $this->summary($count, is_array($result['summary'] ?? null) ? $result['summary'] : []),
            'analysis' => $this->str($result['analysis'] ?? ''),
            'overall_rectification' => $this->str($result['overall_rectification'] ?? ''),
            'report' => $this->str($result['markdown'] ?? ''),
        ];
        $confidence = [];
        foreach ($def->outputs as $p) {
            $confidence[$p->key] = $p->key === 'hazards' && $weak !== [] ? 0.6 : 0.9;
        }

        return [
            'outputs' => $outputs,
            'confidence' => $confidence,
            'evidence' => [],
            'sources' => [],
            'notes' => $count > 0 ? "识别出 {$count} 条隐患，等级和依据请核对后再写入" : '没有识别出隐患',
            'model' => HazardApi::MODEL,
            'warnings' => $warnings,
            'repair_rounds' => 0,
        ];
    }

    /**
     * 一条隐患的依据写成几行字：先法律法规，再标准，最后是接口自己拿不准的。
     *
     * @param  array<string, mixed>  $hazard
     */
    private function basisText(array $hazard): string
    {
        $lines = [];
        foreach (['legal_basis', 'standard_basis'] as $kind) {
            foreach ((array) ($hazard[$kind] ?? []) as $b) {
                if (! is_array($b)) {
                    continue;
                }
                $cite = $this->str($b['cite'] ?? '');
                if ($cite === '') {
                    continue;
                }
                $tags = array_values(array_filter([
                    $this->str($b['nature'] ?? ''),
                    // 「适用」是常态不用写；「参照」要让人知道这一条不是直接适用的
                    $this->str($b['verdict'] ?? '') === '适用' ? '' : $this->str($b['verdict'] ?? ''),
                    // 「现行 / 有效」不用写，别的状态（已废止、已修改、未标）要写出来
                    in_array($this->str($b['state'] ?? ''), ['', '现行', '有效'], true) ? '' : $this->str($b['state'] ?? ''),
                ]));
                $quote = $this->str($b['quote'] ?? '');
                if ($quote === '' && ! ($b['withheld'] ?? false)) {
                    $quote = mb_substr($this->str($b['text'] ?? ''), 0, 300);
                }
                if ($quote === '' && ($b['withheld'] ?? false)) {
                    $tags[] = '原文未提供';
                }
                $line = $cite.($tags !== [] ? '（'.implode('，', $tags).'）' : '');
                $lines[] = (count($lines) + 1).'. '.$line.($quote !== '' ? '：'.$quote : '');
            }
        }
        $unsure = [];
        foreach ((array) ($hazard['unsure'] ?? []) as $u) {
            $cite = is_array($u) ? $this->str($u['cite'] ?? '') : $this->str($u);
            if ($cite !== '') {
                $unsure[] = $cite;
            }
        }
        if ($unsure !== []) {
            $lines[] = '待核实：'.implode('；', $unsure);
        }

        return implode("\n", $lines);
    }

    /** @param  array<string, mixed>  $summary */
    private function summary(int $count, array $summary): string
    {
        if ($count === 0) {
            return '没有识别出隐患';
        }
        $parts = [];
        foreach ((array) ($summary['risk_stats'] ?? []) as $s) {
            if (is_array($s) && $this->str($s['name'] ?? '') !== '') {
                $parts[] = $this->str($s['name']).' '.(int) ($s['count'] ?? 0).' 条';
            }
        }
        $basis = [];
        foreach (['sufficient' => '依据充分', 'partial' => '依据待核实', 'insufficient' => '依据不足'] as $key => $label) {
            $n = (int) ($summary[$key] ?? 0);
            if ($n > 0) {
                $basis[] = "{$label} {$n} 条";
            }
        }

        return "共识别出 {$count} 条隐患"
            .($parts !== [] ? '：'.implode('，', $parts) : '')
            .($basis !== [] ? '；'.implode('，', $basis) : '');
    }

    /**
     * 接口只收 JPEG / PNG / WebP，单张不能太大：格式不对或者太大的，缩小后存成 JPEG 再送。
     *
     * @param  array{mime: string, base64: string, bytes: int}  $img
     * @return array{mime: string, base64: string}
     */
    private function fit(array $img, int $limit): array
    {
        if (in_array($img['mime'], self::MIMES, true) && $img['bytes'] <= $limit) {
            return ['mime' => $img['mime'], 'base64' => $img['base64']];
        }
        if (! function_exists('imagecreatefromstring')) {
            throw ToolException::badRequest('照片太大或格式不是 JPG / PNG / WebP，请换一张再试');
        }
        $src = @imagecreatefromstring((string) base64_decode($img['base64'], true));
        if ($src === false) {
            throw ToolException::badRequest('有一张照片打不开，请换一张再试');
        }
        try {
            foreach ([[2400, 85], [1800, 80], [1280, 75]] as [$side, $quality]) {
                $jpeg = $this->jpeg($src, $side, $quality);
                if ($jpeg !== '' && strlen($jpeg) <= $limit) {
                    return ['mime' => 'image/jpeg', 'base64' => base64_encode($jpeg)];
                }
            }
        } finally {
            imagedestroy($src);
        }

        throw ToolException::badRequest('有一张照片太大，缩小后还是超过上限，请换一张再试');
    }

    private function jpeg(\GdImage $src, int $maxSide, int $quality): string
    {
        $w = imagesx($src);
        $h = imagesy($src);
        $scale = min(1.0, $maxSide / max(1, max($w, $h)));
        $nw = max(1, (int) round($w * $scale));
        $nh = max(1, (int) round($h * $scale));
        $dst = imagecreatetruecolor($nw, $nh);
        if ($dst === false) {
            return '';
        }
        // 透明的地方垫白底（JPEG 没有透明）
        imagefill($dst, 0, 0, (int) imagecolorallocate($dst, 255, 255, 255));
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
        ob_start();
        imagejpeg($dst, null, $quality);
        $out = (string) ob_get_clean();
        imagedestroy($dst);

        return $out;
    }

    private function str(mixed $v): string
    {
        return is_scalar($v) ? trim((string) $v) : '';
    }

    private function joined(mixed $v): string
    {
        if (! is_array($v)) {
            return $this->str($v);
        }

        return implode('、', array_values(array_filter(array_map(fn ($x): string => $this->str($x), $v), static fn (string $s): bool => $s !== '')));
    }
}
