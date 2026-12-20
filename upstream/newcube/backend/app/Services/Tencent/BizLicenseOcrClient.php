<?php

namespace App\Services\Tencent;

use Illuminate\Support\Facades\Http;
use RuntimeException;

class BizLicenseOcrClient
{
    private const ENDPOINT = 'ocr.tencentcloudapi.com';

    private const SERVICE = 'ocr';

    private const ACTION = 'BizLicenseOCR';

    private const VERSION = '2018-11-19';

    private const CONTENT_TYPE = 'application/json; charset=utf-8';

    /**
     * @return array<string, mixed>
     */
    public function recognizeBase64(string $imageBase64): array
    {
        $secretId = trim((string) config('tencent_ocr.secret_id'));
        $secretKey = trim((string) config('tencent_ocr.secret_key'));

        if ($secretId === '' || $secretKey === '') {
            throw new RuntimeException('腾讯云 OCR 密钥未配置');
        }

        $payload = json_encode(['ImageBase64' => $imageBase64], JSON_UNESCAPED_UNICODE);
        if (! is_string($payload)) {
            throw new RuntimeException('OCR 请求体编码失败');
        }

        $headers = $this->buildAuthHeaders($secretId, $secretKey, $payload);

        $response = Http::timeout(30)
            ->withHeaders($headers)
            ->withBody($payload, self::CONTENT_TYPE)
            ->post('https://'.self::ENDPOINT.'/');

        if (! $response->successful()) {
            throw new RuntimeException('腾讯云 OCR 请求失败：HTTP '.$response->status());
        }

        /** @var array<string, mixed> $json */
        $json = $response->json() ?? [];

        if (isset($json['Response']['Error']) && is_array($json['Response']['Error'])) {
            $error = $json['Response']['Error'];
            $message = is_string($error['Message'] ?? null) ? $error['Message'] : '未知错误';
            $code = is_string($error['Code'] ?? null) ? $error['Code'] : 'Unknown';

            throw new RuntimeException('腾讯云 OCR 识别失败：'.$message.' ('.$code.')');
        }

        return $json;
    }

    /**
     * @param  array<string, mixed>  $response
     * @return array<string, string>
     */
    public function mapToCertFields(array $response): array
    {
        /** @var array<string, mixed> $result */
        $result = is_array($response['Response'] ?? null) ? $response['Response'] : $response;

        $fields = [
            'company_name' => $this->pickString($result, 'Name'),
            'credit_code' => $this->pickString($result, 'RegNum'),
            'legal_representative' => $this->pickString($result, 'Person'),
            'register_address' => $this->pickString($result, 'Address'),
            'business_scope' => $this->pickString($result, 'Business'),
            'register_date' => $this->normalizeRegisterDate($this->pickString($result, 'SetDate')),
        ];

        return array_filter(
            $fields,
            static fn (?string $value): bool => $value !== null && $value !== '',
        );
    }

    /**
     * @return array<string, string>
     */
    private function buildAuthHeaders(string $secretId, string $secretKey, string $payload): array
    {
        $timestamp = time();
        $date = gmdate('Y-m-d', $timestamp);

        $canonicalRequest = implode("\n", [
            'POST',
            '/',
            '',
            'content-type:'.self::CONTENT_TYPE,
            'host:'.self::ENDPOINT,
            '',
            'content-type;host',
            hash('sha256', $payload),
        ]);

        $credentialScope = $date.'/'.self::SERVICE.'/tc3_request';
        $stringToSign = implode("\n", [
            'TC3-HMAC-SHA256',
            (string) $timestamp,
            $credentialScope,
            hash('sha256', $canonicalRequest),
        ]);

        $secretDate = hash_hmac('sha256', $date, 'TC3'.$secretKey, true);
        $secretService = hash_hmac('sha256', self::SERVICE, $secretDate, true);
        $secretSigning = hash_hmac('sha256', 'tc3_request', $secretService, true);
        $signature = hash_hmac('sha256', $stringToSign, $secretSigning);

        $authorization = sprintf(
            'TC3-HMAC-SHA256 Credential=%s/%s, SignedHeaders=content-type;host, Signature=%s',
            $secretId,
            $credentialScope,
            $signature,
        );

        return [
            'Authorization' => $authorization,
            'Content-Type' => self::CONTENT_TYPE,
            'X-TC-Action' => self::ACTION,
            'X-TC-Timestamp' => (string) $timestamp,
            'X-TC-Version' => self::VERSION,
            'X-TC-Region' => (string) config('tencent_ocr.region', 'ap-guangzhou'),
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function pickString(array $payload, string $key): ?string
    {
        $value = $payload[$key] ?? null;
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }

    private function normalizeRegisterDate(?string $value): ?string
    {
        if ($value === null || trim($value) === '') {
            return null;
        }

        $value = trim($value);

        if (preg_match('/^(\d{4})年(\d{1,2})月(\d{1,2})日?$/u', $value, $matches) === 1) {
            return sprintf('%04d-%02d-%02d', (int) $matches[1], (int) $matches[2], (int) $matches[3]);
        }

        if (preg_match('/^(\d{4})年(\d{1,2})月$/u', $value, $matches) === 1) {
            return sprintf('%04d-%02d-01', (int) $matches[1], (int) $matches[2]);
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1) {
            return $value;
        }

        return $value;
    }
}
