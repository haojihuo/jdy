<?php

namespace App\SiteAi\Draft;

use App\SiteAi\Validation\SchemaCheck;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * 向导表单 → 起稿输入（校验 + 归一）。
 */
final class DraftInput
{
    /**
     * @param  array<string, mixed>  $raw
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public static function normalize(array $raw, IndustryLibrary $industries): array
    {
        $v = Validator::make($raw, [
            'company' => ['required', 'string', 'max:40'],
            'industry' => ['required', 'string', 'max:40'],
            'business' => ['nullable', 'string', 'max:500'],
            'city' => ['nullable', 'string', 'max:20'],
            'phone' => ['nullable', 'string', 'max:30', 'regex:/^[0-9+\-() 　]{3,30}$/u'],
            'address' => ['nullable', 'string', 'max:100'],
            'email' => ['nullable', 'email', 'max:60'],
            'style' => ['nullable', 'string', 'in:'.implode(',', array_keys(Prompt::STYLES))],
            'columns' => ['nullable', 'array', 'max:12'],
            'columns.*' => ['string', 'in:'.implode(',', array_keys(IndustryLibrary::COLUMNS))],
            'reference_url' => ['nullable', 'string', 'max:2048'],
            'assets' => ['nullable', 'array', 'max:10'],
            'assets.*.kind' => ['required', 'string', 'in:logo,photo'],
            'assets.*.url' => ['required', 'string', 'max:500'],
            'round' => ['nullable', 'integer', 'min:1', 'max:50'],
            'templates' => ['nullable', 'boolean'],
        ], [], [
            'company' => '公司名称', 'industry' => '行业', 'business' => '主营业务', 'city' => '城市', 'phone' => '电话',
            'address' => '地址', 'email' => '邮箱', 'style' => '风格偏好', 'columns' => '栏目', 'reference_url' => '参考网址', 'assets' => '素材',
        ]);
        $d = $v->validate();
        $clean = fn ($s) => trim(preg_replace('/[\x00-\x1F\x7F]/u', ' ', (string) $s) ?? '');
        $assets = [];
        foreach ((array) ($d['assets'] ?? []) as $a) {
            $url = trim((string) $a['url']);
            // 素材只认本站上传的 asset:<id>（S1 素材接口回的引用）；https 图也收（客户已有的图床）
            if (SchemaCheck::imageOk($url) && ! str_starts_with($url, 'static:')) {
                $assets[] = ['kind' => (string) $a['kind'], 'url' => $url];
            }
        }
        $industryKey = $industries->resolve($clean($d['industry']));
        $ind = $industries->get($industryKey);

        return [
            'company' => $clean($d['company']),
            'industry' => $industryKey,
            'industry_name' => (string) ($ind['name'] ?? $industryKey),
            'industry_text' => $clean($d['industry']),
            'business' => $clean($d['business'] ?? ''),
            'city' => $clean($d['city'] ?? ''),
            'phone' => $clean($d['phone'] ?? ''),
            'address' => $clean($d['address'] ?? ''),
            'email' => $clean($d['email'] ?? ''),
            'style' => (string) ($d['style'] ?? ($ind['style'] ?? 'steady')),
            'columns' => $industries->columns(['columns' => $d['columns'] ?? []], $ind),
            'reference_url' => trim((string) ($d['reference_url'] ?? '')),
            'assets' => $assets,
            'round' => (int) ($d['round'] ?? 1),
            'templates' => (bool) ($d['templates'] ?? false),   // 新向导认得官网模板，三套方案用模板的样子
        ];
    }
}
