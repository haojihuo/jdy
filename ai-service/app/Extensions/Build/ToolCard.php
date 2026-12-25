<?php

namespace App\Extensions\Build;

use App\Models\AiTool;
use App\Tools\Access\ExternalAiConsent;
use App\Tools\Definition\ParamSpec;
use App\Tools\Definition\ToolDefinition;
use App\Tools\Runtime\ToolException;
use App\Tools\Runtime\ToolPrice;
use App\Tools\Runtime\ToolRunner;

/** 说明卡：全部由定义算出来，不用模型写的话 */
class ToolCard
{
    /** 控件类型 → 接得住的输出类型；页面传来的也可能直接是输出类型 */
    private const RECEIVES = [
        'input_text' => ['text', 'long_text', 'number', 'date', 'datetime', 'boolean', 'enum', 'multi_enum', 'member', 'department'],
        'textarea' => ['text', 'long_text', 'number', 'date', 'datetime', 'boolean', 'enum', 'multi_enum', 'member', 'department'],
        'rich_text' => ['text', 'long_text', 'number', 'date', 'datetime', 'boolean', 'enum', 'multi_enum', 'member', 'department'],
        'text' => ['text', 'long_text', 'number', 'date', 'datetime', 'boolean', 'enum', 'multi_enum', 'member', 'department'],
        'long_text' => ['text', 'long_text', 'number', 'date', 'datetime', 'boolean', 'enum', 'multi_enum', 'member', 'department'],
        'number' => ['number'], 'date_time' => ['date', 'datetime'], 'date' => ['date', 'datetime'], 'datetime' => ['date', 'datetime'],
        'radio' => ['enum', 'boolean', 'text'], 'select' => ['enum', 'boolean', 'text'], 'enum' => ['enum', 'boolean', 'text'],
        'checkbox' => ['multi_enum'], 'multi_select' => ['multi_enum'], 'multi_enum' => ['multi_enum'],
        'subform' => ['table'], 'table' => ['table'],
    ];

    public function __construct(private readonly ToolRunner $runner, private readonly ExternalAiConsent $consent) {}

    /**
     * @param  array<string, mixed>|null  $target
     * @param  list<string>  $changes
     * @param  list<string>  $added
     * @return array<string, mixed>
     */
    public function of(AiTool $tool, ToolDefinition $def, ?array $target, array $changes, array $added, bool $canGrant): array
    {
        $judge = $def->judgementMap();
        $outputs = array_map(fn (ParamSpec $p): array => [
            'key' => $p->key, 'label' => $p->label, 'type' => $p->type, 'judgement' => (bool) ($judge[$p->key] ?? false),
            'target' => $target === null ? null : self::match($p, (array) ($target['fields'] ?? [])),
            'added' => in_array($p->key, $added, true),
        ], $def->outputs);
        $photo = $def->hasImageInput();
        $provider = self::providerOf($this->runner->providersFor($def, $this->sampleInputs($def)));
        $names = (array) config('tools.consent.providers', []);
        $who = trim(preg_replace('/（.*$/u', '', (string) ($names[$provider] ?? $provider)) ?? '');
        $ocr = $def->logic->mode === 'ocr';
        $sent = $photo ? '照片' : '文字';

        return [
            'name' => (string) $tool->name,
            'inputs' => array_map(static fn (ParamSpec $p): array => ['key' => $p->key, 'label' => $p->label, 'type' => $p->type, 'required' => $p->required], $def->inputs),
            'outputs' => $outputs,
            'steps' => $this->steps($def),
            'provider' => [
                'key' => $provider,
                'label' => $ocr ? '平台的证照识别' : '平台 AI',
                'text' => $ocr ? '平台的证照识别（照片会发给腾讯云）' : "平台 AI（{$sent}会发给{$who}）",
            ],
            'personal_data' => $def->personalData,
            'consent' => $this->consentOf((int) $tool->company_id, $def) + ['can_grant' => $canGrant],
            'price' => ToolPrice::of($def),
            'attach' => $target === null ? null : ['form_name' => (string) ($target['form_name'] ?? ''), 'text' => self::attachText((string) ($target['form_name'] ?? ''), $outputs)],
            'changes' => $changes,
        ];
    }

    /** @return array{ok: bool, missing: list<array{key: string, label: string}>} */
    public function consentOf(int $companyId, ToolDefinition $def): array
    {
        try {
            $this->consent->assertAllowed($companyId, $def, $this->runner->providersFor($def, $this->sampleInputs($def)));

            return ['ok' => true, 'missing' => []];
        } catch (ToolException $e) {
            return ['ok' => false, 'missing' => self::missing($e)];
        }
    }

    /** @return list<array{key: string, label: string}> */
    public static function missing(ToolException $e): array
    {
        return array_map(static fn (string $k): array => ['key' => $k, 'label' => ExternalAiConsent::LABELS[$k] ?? $k], array_values((array) ($e->extra['missing'] ?? [])));
    }

    /** 假定照片都给了，看会用到哪家 @return array<string, mixed> */
    private function sampleInputs(ToolDefinition $def): array
    {
        $in = [];
        foreach ($def->inputs as $p) {
            if ($p->isImage()) {
                $in[$p->key] = 'x';
            }
        }

        return $in;
    }

    /** @param  array<string, string>  $providers */
    private static function providerOf(array $providers): string
    {
        return (string) (array_key_first($providers) ?? '');
    }

    /** @return list<string> */
    private function steps(ToolDefinition $def): array
    {
        $keys = array_map(static fn (ParamSpec $p): string => $p->key, $def->outputs);
        $steps = [];
        if ($def->logic->mode === 'ocr') {
            $steps[] = '认照片上的字';
            if ($def->logic->ocrTemplate === 'biz_license' && in_array('credit_code', $keys, true)) {
                $steps[] = '检查信用代码对不对';
            }
        } else {
            $steps[] = $def->hasImageInput() ? '看照片上的内容' : '读填进来的文字';
            $judged = array_values(array_filter($def->outputs, static fn (ParamSpec $p): bool => $p->judgement));
            $steps[] = '整理出 '.count($def->outputs).' 项';
            if ($judged !== []) {
                $steps[] = '给出「'.implode('」「', array_map(static fn (ParamSpec $p): string => $p->label, array_slice($judged, 0, 3))).'」的建议';
            }
        }
        $steps[] = '请填表的人核对';

        return $steps;
    }

    /**
     * 按名字对上表里已有的项，类型接得住才算。
     *
     * @param  list<array<string, mixed>>  $fields
     * @return array{field_id: string|int|null, label: string, is_new: bool}
     */
    private static function match(ParamSpec $p, array $fields): array
    {
        $fold = static fn (string $s): string => mb_strtolower(preg_replace('/[\s\p{P}]+/u', '', $s) ?? $s);
        foreach ($fields as $f) {
            if ($fold((string) ($f['label'] ?? '')) === $fold($p->label) && in_array($p->type, self::RECEIVES[$f['type'] ?? ''] ?? [], true)) {
                return ['field_id' => $f['id'], 'label' => (string) $f['label'], 'is_new' => false];
            }
        }

        return ['field_id' => null, 'label' => $p->label, 'is_new' => true];
    }

    /** @param  list<array<string, mixed>>  $outputs */
    private static function attachText(string $form, array $outputs): string
    {
        $new = array_values(array_filter($outputs, static fn (array $o): bool => (bool) $o['target']['is_new']));
        $old = count($outputs) - count($new);
        $parts = [];
        if ($old > 0) {
            $parts[] = "{$old} 项填进已有的项";
        }
        if ($new !== []) {
            $parts[] = '另外会多 '.count($new).' 项（'.implode('、', array_column($new, 'label')).'）';
        }

        return "发布后挂到「{$form}」：".implode('，', $parts);
    }
}
