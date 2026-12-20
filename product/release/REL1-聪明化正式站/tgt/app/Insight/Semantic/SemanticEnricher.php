<?php

namespace App\Insight\Semantic;

use App\Infrastructure\Llm\ModelGateway;
use App\Models\AiFormSemantic;
use Illuminate\Support\Facades\Log;

/**
 * 用模型给语义卡补「人话」：这张表是干什么的、业务上怎么称呼这些字段、查的时候要注意什么。
 *
 * 规则推导（SemanticCardBuilder）解决的是「能不能查」，这里解决的是「用户随口一说能不能对上」——
 * 用户问「今天出了多少货」，字段叫「发货数量」，没有同义词模型就要多绕一圈。
 *
 * 一次把一个系统的所有表单打包成一个请求，输出按 form_key 分组的 JSON。失败不抛，卡片保持规则版。
 */
class SemanticEnricher
{
    public function __construct(
        private readonly ModelGateway $client,
        private readonly SemanticCardRepository $cards,
    ) {}

    /** 一次请求最多带几张表：60 张表的字段清单一次塞进去，输出会被 max_tokens 截断成半截 JSON */
    public const CHUNK = 8;

    /**
     * @param  iterable<AiFormSemantic>  $cards
     * @return int 成功补充的卡片数
     */
    public function enrich(iterable $cards, string $systemName = ''): int
    {
        $list = [];
        foreach ($cards as $card) {
            $list[] = $card;
        }

        if ($list === [] || ! $this->client->isConfigured()) {
            return 0;
        }

        $count = 0;
        foreach (array_chunk($list, self::CHUNK) as $chunk) {
            $count += $this->enrichChunk($chunk, $systemName);
        }

        return $count;
    }

    /**
     * @param  list<AiFormSemantic>  $list
     */
    private function enrichChunk(array $list, string $systemName): int
    {
        $digest = array_map(static function (AiFormSemantic $card): array {
            $c = $card->card ?? [];

            return [
                'form_key' => $card->formKey(),
                'name' => $card->name,
                'purpose' => $c['purpose'] ?? '',
                'business_date_field' => $c['business_date_field'] ?? null,
                'fields' => array_map(static fn (array $f): array => array_filter([
                    'code' => $f['code'],
                    'label' => $f['label'],
                    'type' => $f['type'],
                    'options' => isset($f['options']) ? array_slice($f['options'], 0, 12) : null,
                    'parent' => $f['parent'] ?? null,
                ], static fn ($v) => $v !== null), $c['fields'] ?? []),
            ];
        }, $list);

        $messages = [
            ['role' => 'system', 'content' => $this->systemPrompt()],
            ['role' => 'user', 'content' => json_encode([
                'system_name' => $systemName,
                'forms' => $digest,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)],
        ];

        try {
            $result = $this->client->chatJson($messages, ['temperature' => 0.2, 'max_tokens' => 6000]);
            $json = $result->json();
        } catch (\Throwable $e) {
            Log::warning('ai-insight: 语义卡模型补充失败', [
                'system' => $systemName,
                'forms' => count($list),
                'error' => $e->getMessage(),
            ]);

            return 0;
        }

        $forms = is_array($json['forms'] ?? null) ? $json['forms'] : [];
        if ($forms === []) {
            Log::warning('ai-insight: 语义卡模型补充返回里没有 forms', [
                'system' => $systemName,
                'keys' => array_keys(is_array($json) ? $json : []),
            ]);
        }
        $count = 0;

        foreach ($list as $card) {
            $enrichment = $forms[$card->formKey()] ?? null;
            if (! is_array($enrichment)) {
                continue;
            }
            $this->cards->saveEnrichment($card, $enrichment);
            $count++;
        }

        return $count;
    }

    /**
     * 把模型补充叠到规则卡上。
     *
     * 只接受四类字段：purpose、synonyms（表级）、field_synonyms（字段级 {code: [..]}）、caveats（追加）。
     *
     * @param  array<string, mixed>  $card
     * @param  array<string, mixed>  $enrichment
     * @return array<string, mixed>
     */
    public static function apply(array $card, array $enrichment): array
    {
        $purpose = trim((string) ($enrichment['purpose'] ?? ''));
        if ($purpose !== '') {
            $card['purpose'] = mb_substr($purpose, 0, 200);
        }

        $synonyms = self::stringList($enrichment['synonyms'] ?? null, 12);
        if ($synonyms !== []) {
            $card['synonyms'] = $synonyms;
        }

        $fieldSynonyms = $enrichment['field_synonyms'] ?? null;
        if (is_array($fieldSynonyms)) {
            foreach ($card['fields'] ?? [] as $i => $field) {
                $list = self::stringList($fieldSynonyms[$field['code']] ?? null, 6);
                if ($list !== []) {
                    $card['fields'][$i]['synonyms'] = $list;
                }
            }
        }

        $caveats = self::stringList($enrichment['caveats'] ?? null, 5);
        if ($caveats !== []) {
            $card['caveats'] = array_values(array_unique(array_merge($card['caveats'] ?? [], $caveats)));
        }

        return $card;
    }

    /**
     * 结构重建后把旧卡上的模型补充搬到新卡上（字段仍存在的才搬）。
     *
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     * @return array<string, mixed>
     */
    public static function carryOver(array $old, array $new): array
    {
        $fieldSynonyms = [];
        foreach ($old['fields'] ?? [] as $field) {
            if (isset($field['synonyms']) && is_array($field['synonyms'])) {
                $fieldSynonyms[$field['code']] = $field['synonyms'];
            }
        }

        return self::apply($new, [
            'purpose' => ($new['purpose'] ?? '') === '' ? ($old['purpose'] ?? '') : $new['purpose'],
            'synonyms' => $old['synonyms'] ?? [],
            'field_synonyms' => $fieldSynonyms,
        ]);
    }

    /** @return list<string> */
    private static function stringList(mixed $value, int $max): array
    {
        if (! is_array($value)) {
            return [];
        }

        $out = [];
        foreach ($value as $item) {
            $s = trim((string) $item);
            if ($s !== '' && mb_strlen($s) <= 40 && ! in_array($s, $out, true)) {
                $out[] = $s;
            }
            if (count($out) >= $max) {
                break;
            }
        }

        return $out;
    }

    private function systemPrompt(): string
    {
        return <<<'PROMPT'
你是一名企业数据分析师，正在为一套低代码业务系统的表单写「查询备忘」，供另一个只能通过工具查数的 AI 助手使用。
输入是系统名和所有表单的字段清单。请只输出一个 JSON 对象，结构如下：
{
  "forms": {
    "<form_key>": {
      "purpose": "一句话说明这张表记录的业务事实（谁、在什么场景、记了什么），不超过 60 字",
      "synonyms": ["用户口头会怎么称呼这张表或这类数据，3-8 个，如 '产量'、'报工'、'今天做了多少'"],
      "field_synonyms": { "<字段 code>": ["该字段的口语叫法，最多 4 个"] },
      "caveats": ["查这张表时容易出错的点，最多 3 条，如 '状态为作废的记录不应计入产量'，没有就给空数组"]
    }
  }
}
要求：
- form_key 必须原样使用输入里的值，每张表都要有输出；
- 只写业务层面的事实和叫法，不要写技术建议，不要编造输入里没有的字段；
- 注意区分口径：计划 vs 实际、申请 vs 完成、含税 vs 不含税；在 caveats 里提醒。
PROMPT;
    }
}
