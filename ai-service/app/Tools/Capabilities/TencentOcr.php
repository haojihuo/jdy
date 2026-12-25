<?php

namespace App\Tools\Capabilities;

use App\Tools\Runtime\ResultChecks;
use App\Tools\Runtime\ErrorText;
use App\Tools\Runtime\ToolException;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * 腾讯云 OCR（TC3-HMAC-SHA256 签名，与网关 BizLicenseOcrClient 同一套），按证照类型切 Action，
 * 把各接口五花八门的返回统一成固定键名，工具的出参只需从这些键里挑。
 *
 * 密钥在 ai-service .env：TENCENT_OCR_SECRET_ID / TENCENT_OCR_SECRET_KEY / TENCENT_OCR_REGION。
 */
class TencentOcr
{
    private const ENDPOINT = 'ocr.tencentcloudapi.com';

    private const VERSION = '2018-11-19';

    /**
     * 证照模板：Action + 固定输出键（key → [label, type]）。
     *
     * @var array<string, array{label: string, action: string, outputs: array<string, array{0: string, 1: string}>}>
     */
    public const TEMPLATES = [
        'biz_license' => [
            'label' => '营业执照', 'action' => 'BizLicenseOCR',
            'outputs' => [
                'company_name' => ['企业名称', 'text'], 'credit_code' => ['统一社会信用代码', 'text'],
                'legal_representative' => ['法定代表人', 'text'], 'register_address' => ['注册地址', 'text'],
                'business_scope' => ['经营范围', 'long_text'], 'register_date' => ['成立日期', 'date'],
                'registered_capital' => ['注册资本', 'text'], 'company_type' => ['企业类型', 'text'],
                'business_term' => ['营业期限', 'text'],
            ],
        ],
        'id_card' => [
            'label' => '身份证', 'action' => 'IDCardOCR',
            'outputs' => [
                'name' => ['姓名', 'text'], 'id_number' => ['身份证号', 'text'], 'gender' => ['性别', 'text'],
                'nation' => ['民族', 'text'], 'birth' => ['出生日期', 'date'], 'address' => ['住址', 'text'],
                'authority' => ['签发机关', 'text'], 'valid_date' => ['有效期限', 'text'],
            ],
        ],
        'vat_invoice' => [
            'label' => '增值税发票', 'action' => 'VatInvoiceOCR',
            'outputs' => [
                'invoice_code' => ['发票代码', 'text'], 'invoice_no' => ['发票号码', 'text'], 'date' => ['开票日期', 'date'],
                'seller' => ['销售方名称', 'text'], 'seller_tax_no' => ['销售方税号', 'text'],
                'buyer' => ['购买方名称', 'text'], 'buyer_tax_no' => ['购买方税号', 'text'],
                'amount' => ['金额（不含税）', 'number'], 'tax' => ['税额', 'number'], 'total' => ['价税合计', 'number'],
                'items' => ['明细行', 'table'],
            ],
        ],
        'bank_card' => [
            'label' => '银行卡', 'action' => 'BankCardOCR',
            'outputs' => ['card_no' => ['卡号', 'text'], 'bank_name' => ['开户行', 'text'], 'card_type' => ['卡类型', 'text'], 'card_name' => ['卡名', 'text']],
        ],
        'vehicle_license' => [
            'label' => '行驶证', 'action' => 'VehicleLicenseOCR',
            'outputs' => [
                'plate_no' => ['车牌号', 'text'], 'vin' => ['车架号', 'text'], 'owner' => ['所有人', 'text'],
                'vehicle_type' => ['车辆类型', 'text'], 'model' => ['品牌型号', 'text'], 'engine_no' => ['发动机号', 'text'],
                'register_date' => ['注册日期', 'date'], 'issue_date' => ['发证日期', 'date'], 'address' => ['住址', 'text'],
            ],
        ],
        'driver_license' => [
            'label' => '驾驶证', 'action' => 'DriverLicenseOCR',
            'outputs' => [
                'name' => ['姓名', 'text'], 'license_no' => ['证号', 'text'], 'gender' => ['性别', 'text'],
                'class' => ['准驾车型', 'text'], 'start_date' => ['有效起始日期', 'date'], 'end_date' => ['有效截止日期', 'date'],
                'first_issue_date' => ['初次领证日期', 'date'], 'address' => ['住址', 'text'],
            ],
        ],
        'general_text' => [
            'label' => '通用文字', 'action' => 'GeneralBasicOCR',
            'outputs' => ['text' => ['识别文字', 'long_text']],
        ],
        'table' => [
            'label' => '表格', 'action' => 'RecognizeTableAccurateOCR',
            'outputs' => ['rows' => ['表格行', 'table'], 'text' => ['表格文字', 'long_text']],
        ],
    ];

    /** @var array<string, array{0: string, 1: string}> 发票明细行的列 */
    public const VAT_ITEM_COLUMNS = [
        'name' => ['货物或应税劳务名称', 'text'], 'spec' => ['规格型号', 'text'], 'unit' => ['单位', 'text'],
        'quantity' => ['数量', 'number'], 'price' => ['单价', 'number'], 'amount' => ['金额', 'number'],
        'tax_rate' => ['税率', 'text'], 'tax' => ['税额', 'number'],
    ];

    private const WARN_PARAMS = [
        'biz_license' => ['EnableCopyWarn' => true],
        'bank_card' => ['EnableCopyCheck' => true, 'EnableReshootCheck' => true, 'EnableBorderCheck' => true, 'EnableQualityValue' => true],
    ];

    private const COPY = '照片像是复印件，请核对原件';

    private const RESHOOT = '照片像是翻拍的，请核对原件';

    private const REFLECT = '照片有反光，请核对或重拍';

    private const BLUR = '照片不够清楚，请核对或重拍';

    private const BORDER = '证件边角没拍全，请核对或重拍';

    /** 告警码在不同接口里意思不一样，按证照分开写 */
    private const WARN_TEXT = [
        'biz_license' => [-9102 => self::COPY, -9104 => self::RESHOOT, -9108 => '经营范围可能没认全，请核对'],
        'vehicle_license' => [-9102 => self::COPY, -9103 => self::RESHOOT, -9104 => self::REFLECT, -9105 => self::BLUR, -9106 => self::BORDER],
        'driver_license' => [-9102 => self::COPY, -9103 => self::RESHOOT, -9104 => self::REFLECT, -9105 => self::BLUR, -9106 => self::BORDER],
        'bank_card' => [-9110 => '有效期可能不对，请核对', -9111 => self::BORDER, -9112 => self::REFLECT, -9113 => self::COPY, -9114 => self::RESHOOT],
    ];

    /** 照片本身的问题，重拍就行；其余（欠费、限流、密钥）是服务的问题 */
    private const PHOTO_ERRORS = ['ImageNoText', 'ImageBlur', 'ImageDecodeFailed', 'NoBizLicense', 'ImageNoBizLicense', 'ImageNoSpecifiedCard', 'ImageNoIdCard',
        'OcrFailed', 'RecognizeFailed', 'CardSideError', 'TooLargeFileError', 'ImageSizeTooLarge', 'NoCard', 'ErrorBankCard'];

    /**
     * @param  array<string, mixed>  $r
     * @return list<string>
     */
    private static function warnings(string $template, array $r): array
    {
        $texts = self::WARN_TEXT[$template] ?? null;
        if ($texts === null) {
            return [];
        }
        $codes = [...(array) ($r['RecognizeWarnCode'] ?? []), ...(array) ($r['WarningCode'] ?? [])];
        $out = [];
        foreach ($codes as $code) {
            if (is_numeric($code) && (int) $code !== 0) {
                $out[] = $texts[(int) $code] ?? '识别服务提示这张照片可能有问题，请核对';
            }
        }
        if ($template === 'bank_card' && is_numeric($r['QualityValue'] ?? null) && (int) $r['QualityValue'] > 0 && (int) $r['QualityValue'] < 50) {
            $out[] = self::BLUR;
        }

        return array_values(array_unique($out));
    }

    public function isConfigured(): bool
    {
        return trim((string) config('tools.ocr.secret_id', '')) !== '' && trim((string) config('tools.ocr.secret_key', '')) !== '';
    }

    /**
     * @param  array{mime: string, base64: string}  $image
     * @return array{values: array<string, mixed>, raw: array<string, mixed>, warnings: list<string>}
     */
    public function recognize(string $template, array $image): array
    {
        if (! isset(self::TEMPLATES[$template])) {
            throw ToolException::badRequest("证照类型「{$template}」不支持");
        }
        if (! $this->isConfigured()) {
            throw ToolException::unavailable('证照识别服务未配置（TENCENT_OCR_SECRET_ID / SECRET_KEY）');
        }

        $action = self::TEMPLATES[$template]['action'];
        $params = ['ImageBase64' => $image['base64']];
        if ($template === 'id_card') {
            $params['CardSide'] = 'FRONT';
        }
        if ($template === 'table') {
            unset($params['ImageBase64']);
            $params['ImageBase64'] = $image['base64'];
        }

        $on = ResultChecks::on();
        if ($on) {
            // 复印件、翻拍这些告警默认不返回，要明说才给
            $params += self::WARN_PARAMS[$template] ?? [];
        }

        $response = $this->call($action, $params);

        return ['values' => $this->map($template, $response), 'raw' => $response, 'warnings' => $on ? self::warnings($template, $response) : []];
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function call(string $action, array $params): array
    {
        $secretId = trim((string) config('tools.ocr.secret_id'));
        $secretKey = trim((string) config('tools.ocr.secret_key'));
        $region = (string) config('tools.ocr.region', 'ap-guangzhou');

        $payload = json_encode($params, JSON_UNESCAPED_UNICODE);
        if (! is_string($payload)) {
            throw ToolException::internal('OCR 请求体编码失败');
        }

        $timestamp = time();
        $date = gmdate('Y-m-d', $timestamp);
        $contentType = 'application/json; charset=utf-8';
        $canonical = implode("\n", ['POST', '/', '', 'content-type:'.$contentType, 'host:'.self::ENDPOINT, '', 'content-type;host', hash('sha256', $payload)]);
        $scope = $date.'/ocr/tc3_request';
        $stringToSign = implode("\n", ['TC3-HMAC-SHA256', (string) $timestamp, $scope, hash('sha256', $canonical)]);
        $kDate = hash_hmac('sha256', $date, 'TC3'.$secretKey, true);
        $kService = hash_hmac('sha256', 'ocr', $kDate, true);
        $kSigning = hash_hmac('sha256', 'tc3_request', $kService, true);
        $signature = hash_hmac('sha256', $stringToSign, $kSigning);

        try {
            $response = Http::timeout((int) config('tools.ocr.timeout', 30))
                ->withHeaders([
                    'Authorization' => sprintf('TC3-HMAC-SHA256 Credential=%s/%s, SignedHeaders=content-type;host, Signature=%s', $secretId, $scope, $signature),
                    'Content-Type' => $contentType,
                    'X-TC-Action' => $action,
                    'X-TC-Timestamp' => (string) $timestamp,
                    'X-TC-Version' => self::VERSION,
                    'X-TC-Region' => $region,
                ])
                ->withBody($payload, $contentType)
                ->post('https://'.self::ENDPOINT.'/');
        } catch (Throwable $e) {
            throw ToolException::service($e, '证照识别服务请求失败：', true, ErrorText::PHOTO);
        }

        if (! $response->successful()) {
            throw ToolException::unavailable('证照识别服务返回 HTTP '.$response->status(), retryable: $response->status() >= 500);
        }

        $json = $response->json();
        if (! is_array($json)) {
            throw ToolException::unavailable('证照识别服务返回了无法解析的内容');
        }
        $body = is_array($json['Response'] ?? null) ? $json['Response'] : $json;
        if (isset($body['Error']) && is_array($body['Error'])) {
            $code = (string) ($body['Error']['Code'] ?? 'Unknown');
            $msg = (string) ($body['Error']['Message'] ?? '未知错误');
            if (ResultChecks::on()) {
                $tail = substr((string) strrchr('.'.$code, '.'), 1);
                throw in_array($tail, self::PHOTO_ERRORS, true)
                    ? ToolException::photo('照片上没有认出内容，请重拍一张清楚的')
                    : ToolException::unavailable("证照识别服务没有办成：{$msg}（{$code}）", retryable: str_starts_with($code, 'RequestLimitExceeded') || str_starts_with($code, 'InternalError'));
            }
            // FailedOperation.ImageNoText 之类是「图不对」，不是服务故障
            throw ToolException::badRequest("证照识别失败：{$msg}（{$code}）");
        }

        return $body;
    }

    /**
     * @param  array<string, mixed>  $r
     * @return array<string, mixed>
     */
    private function map(string $template, array $r): array
    {
        $s = static fn (string $k): ?string => isset($r[$k]) && is_scalar($r[$k]) && trim((string) $r[$k]) !== '' ? trim((string) $r[$k]) : null;

        return match ($template) {
            'biz_license' => [
                'company_name' => $s('Name'), 'credit_code' => $s('RegNum'), 'legal_representative' => $s('Person'),
                'register_address' => $s('Address'), 'business_scope' => $s('Business'), 'register_date' => $s('SetDate'),
                'registered_capital' => $s('Capital'), 'company_type' => $s('Type'), 'business_term' => $s('Period'),
            ],
            'id_card' => [
                'name' => $s('Name'), 'id_number' => $s('IdNum'), 'gender' => $s('Sex'), 'nation' => $s('Nation'),
                'birth' => $s('Birth'), 'address' => $s('Address'), 'authority' => $s('Authority'), 'valid_date' => $s('ValidDate'),
            ],
            'vat_invoice' => $this->mapVatInvoice($r),
            'bank_card' => ['card_no' => $s('CardNo'), 'bank_name' => $s('BankInfo'), 'card_type' => $s('CardType'), 'card_name' => $s('CardName')],
            'vehicle_license' => (function () use ($r): array {
                $f = is_array($r['FrontInfo'] ?? null) ? $r['FrontInfo'] : $r;
                $g = static fn (string $k): ?string => isset($f[$k]) && is_scalar($f[$k]) && trim((string) $f[$k]) !== '' ? trim((string) $f[$k]) : null;

                return [
                    'plate_no' => $g('PlateNo'), 'vin' => $g('Vin'), 'owner' => $g('Owner'), 'vehicle_type' => $g('VehicleType'),
                    'model' => $g('Model'), 'engine_no' => $g('EngineNo'), 'register_date' => $g('RegisterDate'),
                    'issue_date' => $g('IssueDate'), 'address' => $g('Address'),
                ];
            })(),
            'driver_license' => [
                'name' => $s('Name'), 'license_no' => $s('CardCode'), 'gender' => $s('Sex'), 'class' => $s('Class'),
                'start_date' => $s('StartDate'), 'end_date' => $s('EndDate'), 'first_issue_date' => $s('DateOfFirstIssue'), 'address' => $s('Address'),
            ],
            'general_text' => ['text' => $this->joinDetections($r)],
            'table' => $this->mapTable($r),
            default => [],
        };
    }

    /** @param  array<string, mixed>  $r */
    private function joinDetections(array $r): ?string
    {
        $lines = [];
        foreach ((array) ($r['TextDetections'] ?? []) as $d) {
            $t = is_array($d) ? trim((string) ($d['DetectedText'] ?? '')) : '';
            if ($t !== '') {
                $lines[] = $t;
            }
        }

        return $lines === [] ? null : implode("\n", $lines);
    }

    /**
     * @param  array<string, mixed>  $r
     * @return array<string, mixed>
     */
    private function mapVatInvoice(array $r): array
    {
        $kv = [];
        foreach ((array) ($r['VatInvoiceInfos'] ?? []) as $info) {
            if (is_array($info) && isset($info['Name'])) {
                $kv[(string) $info['Name']] = trim((string) ($info['Value'] ?? ''));
            }
        }
        $pick = static function (array $names) use ($kv): ?string {
            foreach ($names as $n) {
                if (isset($kv[$n]) && $kv[$n] !== '') {
                    return $kv[$n];
                }
            }

            return null;
        };
        $items = [];
        foreach ((array) ($r['Items'] ?? []) as $it) {
            if (! is_array($it)) {
                continue;
            }
            $items[] = [
                'name' => $it['Name'] ?? null, 'spec' => $it['Spec'] ?? null, 'unit' => $it['Unit'] ?? null,
                'quantity' => $it['Quantity'] ?? null, 'price' => $it['UnitPrice'] ?? null, 'amount' => $it['AmountWithoutTax'] ?? null,
                'tax_rate' => $it['TaxRate'] ?? null, 'tax' => $it['TaxAmount'] ?? null,
            ];
        }

        return [
            'invoice_code' => $pick(['发票代码']), 'invoice_no' => $pick(['发票号码']), 'date' => $pick(['开票日期']),
            'seller' => $pick(['销售方名称']), 'seller_tax_no' => $pick(['销售方识别号', '销售方纳税人识别号']),
            'buyer' => $pick(['购买方名称']), 'buyer_tax_no' => $pick(['购买方识别号', '购买方纳税人识别号']),
            'amount' => $pick(['合计金额', '金额']), 'tax' => $pick(['合计税额', '税额']), 'total' => $pick(['价税合计(小写)', '小写金额', '价税合计']),
            'items' => $items,
        ];
    }

    /**
     * 表格：按单元格行列坐标拼成二维数组；第一行当表头生成列 key（col_1 …），rows 为对象数组。
     *
     * @param  array<string, mixed>  $r
     * @return array<string, mixed>
     */
    private function mapTable(array $r): array
    {
        $grid = [];
        foreach ((array) ($r['TableDetections'] ?? []) as $tbl) {
            foreach ((array) ($tbl['Cells'] ?? []) as $cell) {
                if (! is_array($cell)) {
                    continue;
                }
                $row = (int) ($cell['RowTl'] ?? 0);
                $col = (int) ($cell['ColTl'] ?? 0);
                $grid[$row][$col] = trim((string) ($cell['Text'] ?? ''));
            }
        }
        ksort($grid);
        $rows = [];
        $lines = [];
        foreach ($grid as $cols) {
            ksort($cols);
            $values = array_values($cols);
            $lines[] = implode(' | ', $values);
            $obj = [];
            foreach ($values as $i => $v) {
                $obj['col_'.($i + 1)] = $v;
            }
            $rows[] = $obj;
        }

        return ['rows' => $rows, 'text' => $lines === [] ? null : implode("\n", $lines)];
    }
}
