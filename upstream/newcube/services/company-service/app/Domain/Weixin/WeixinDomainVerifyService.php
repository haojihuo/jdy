<?php

namespace App\Domain\Weixin;

use App\Models\Company;
use App\Models\CompanyWeixinDomainVerify;
use Illuminate\Validation\ValidationException;

/**
 * WeChat domain-verify files (control DB: company_weixin_domain_verify).
 *
 * WeChat fetches {base}/MP_verify_xxx.txt while adding a JS-safe / webpage-auth
 * domain. That request carries no company context, so lookups are filename-only
 * and filenames must stay unique across companies.
 * Messages use Unicode escapes so source stays ASCII-safe on Windows.
 */
class WeixinDomainVerifyService
{
    private const CONTENT_MAX = 255;

    /**
     * @return list<array<string, mixed>>
     *
     * @throws ValidationException
     */
    public function listForCompany(int $companyId): array
    {
        $this->requireCompany($companyId);

        return CompanyWeixinDomainVerify::query()
            ->where('company_id', $companyId)
            ->orderByDesc('id')
            ->get()
            ->map(fn (CompanyWeixinDomainVerify $row): array => $this->toPublicPayload($row))
            ->all();
    }

    /**
     * Create or overwrite one verify file for a company.
     *
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public function saveForCompany(
        int $companyId,
        string $filename,
        string $content,
        ?string $bizType = null,
    ): array {
        $this->requireCompany($companyId);

        $filename = $this->normalizeFilename($filename);
        $content = $this->normalizeContent($content);
        $bizType = $this->normalizeBizType($bizType);

        /** @var CompanyWeixinDomainVerify|null $existing */
        $existing = CompanyWeixinDomainVerify::query()->where('filename', $filename)->first();
        if ($existing !== null && (int) $existing->company_id !== $companyId) {
            throw ValidationException::withMessages([
                'filename' => ["\u{8be5}\u{6821}\u{9a8c}\u{6587}\u{4ef6}\u{540d}\u{5df2}\u{88ab}\u{5176}\u{4ed6}\u{4f01}\u{4e1a}\u{5360}\u{7528}\u{ff0c}\u{8bf7}\u{91cd}\u{65b0}\u{4ece}\u{5fae}\u{4fe1}\u{540e}\u{53f0}\u{4e0b}\u{8f7d}"],
            ]);
        }

        $row = $existing ?? new CompanyWeixinDomainVerify;
        $row->company_id = $companyId;
        $row->filename = $filename;
        $row->content = $content;
        $row->biz_type = $bizType;
        $row->save();

        return $this->toPublicPayload($row->refresh());
    }

    /**
     * Public lookup for the WeChat crawler: filename => raw file content.
     */
    public function findContentByFilename(string $filename): ?string
    {
        $filename = basename(trim($filename));
        if ($filename === '' || preg_match(CompanyWeixinDomainVerify::FILENAME_PATTERN, $filename) !== 1) {
            return null;
        }

        /** @var CompanyWeixinDomainVerify|null $row */
        $row = CompanyWeixinDomainVerify::query()->where('filename', $filename)->first();

        return $row === null ? null : (string) $row->content;
    }

    /**
     * @throws ValidationException
     */
    public function deleteForCompany(int $companyId, int $id): void
    {
        $this->requireCompany($companyId);

        /** @var CompanyWeixinDomainVerify|null $row */
        $row = CompanyWeixinDomainVerify::query()
            ->where('company_id', $companyId)
            ->where('id', $id)
            ->first();

        if ($row === null) {
            throw ValidationException::withMessages([
                'id' => ["\u{6821}\u{9a8c}\u{6587}\u{4ef6}\u{4e0d}\u{5b58}\u{5728}"],
            ]);
        }

        $row->delete();
    }

    /**
     * Public URL WeChat will fetch; the host must be the domain filled into the
     * WeChat console, which may differ from the API gateway host.
     */
    public function buildPublicUrl(string $filename): string
    {
        $base = rtrim((string) config('weixin.domain_verify_base_url', ''), '/');
        if ($base === '') {
            $base = rtrim((string) config('app.url', 'http://127.0.0.1'), '/');
        }

        return $base.'/'.ltrim($filename, '/');
    }

    /**
     * @throws ValidationException
     */
    private function normalizeFilename(string $filename): string
    {
        $filename = basename(trim($filename));

        if ($filename === '' || preg_match(CompanyWeixinDomainVerify::FILENAME_PATTERN, $filename) !== 1) {
            throw ValidationException::withMessages([
                'filename' => ["\u{6821}\u{9a8c}\u{6587}\u{4ef6}\u{540d}\u{683c}\u{5f0f}\u{4e0d}\u{6b63}\u{786e}\u{ff0c}\u{5e94}\u{5f62}\u{5982} MP_verify_xxx.txt"],
            ]);
        }

        return $filename;
    }

    /**
     * @throws ValidationException
     */
    private function normalizeContent(string $content): string
    {
        $content = trim($content);

        if ($content === '') {
            throw ValidationException::withMessages([
                'content' => ["\u{8bf7}\u{586b}\u{5199}\u{6821}\u{9a8c}\u{6587}\u{4ef6}\u{5185}\u{5bb9}"],
            ]);
        }

        if (mb_strlen($content) > self::CONTENT_MAX) {
            throw ValidationException::withMessages([
                'content' => ["\u{6821}\u{9a8c}\u{6587}\u{4ef6}\u{5185}\u{5bb9}\u{8fc7}\u{957f}"],
            ]);
        }

        return $content;
    }

    /**
     * @throws ValidationException
     */
    private function normalizeBizType(?string $bizType): string
    {
        $bizType = trim((string) $bizType);
        if ($bizType === '') {
            return CompanyWeixinDomainVerify::BIZ_GENERAL;
        }

        if (! in_array($bizType, CompanyWeixinDomainVerify::bizTypes(), true)) {
            throw ValidationException::withMessages([
                'biz_type' => ["\u{7528}\u{9014}\u{53c2}\u{6570}\u{65e0}\u{6548}"],
            ]);
        }

        return $bizType;
    }

    /**
     * @throws ValidationException
     */
    private function requireCompany(int $companyId): Company
    {
        if ($companyId <= 0) {
            throw ValidationException::withMessages([
                'company_id' => ["\u{4f01}\u{4e1a} ID \u{65e0}\u{6548}\u{3002}"],
            ]);
        }

        $company = Company::query()->find($companyId);
        if ($company === null) {
            throw ValidationException::withMessages([
                'company_id' => ["\u{4f01}\u{4e1a}\u{4e0d}\u{5b58}\u{5728}\u{3002}"],
            ]);
        }

        return $company;
    }

    /**
     * @return array<string, mixed>
     */
    private function toPublicPayload(CompanyWeixinDomainVerify $row): array
    {
        $filename = (string) $row->filename;

        return [
            'id' => (int) $row->id,
            'company_id' => (int) $row->company_id,
            'filename' => $filename,
            'content' => (string) $row->content,
            'biz_type' => (string) $row->biz_type,
            'public_url' => $this->buildPublicUrl($filename),
            'created_at' => $row->created_at?->toIso8601String(),
            'updated_at' => $row->updated_at?->toIso8601String(),
        ];
    }
}
