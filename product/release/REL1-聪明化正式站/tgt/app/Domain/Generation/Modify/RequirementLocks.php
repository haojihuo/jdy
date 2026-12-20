<?php

namespace App\Domain\Generation\Modify;

use App\Domain\Generation\Blueprint\Blueprint;
use App\Models\AiGenMessage;
use App\Models\AiGenSession;

/**
 * 需求锁：用户在这个会话里明确定下来的东西，后面的改动不能悄悄推翻。
 *
 * 实测里「拍照那个要必须拍」改好了，三轮之后加填写说明时又被改回选填；「先分派后整改」「老板先看」
 * 攒下的审批步骤，被一句「批的人太多了」整条冲掉。两次都没告诉用户。
 *
 * 锁不是另一张表：每次真正落地的改动（ChangeDiff 里带 lock 的项）连同用户原话记在那条改动消息的
 * payload_json.locks 里，下一次从最近那条取。锁是「断言」—— 改之前成立、改之后不成立，才算这次
 * 改动违背了它。这样撤回之后锁自然失效（改之前就已经不成立了），不用另外清理。
 *
 * 用户这句话里自己点了名（「照片改回选填」），就不是悄悄推翻，照做，但回复里要说一声。
 */
final class RequirementLocks
{
    public const PAYLOAD_KEY = 'locks';

    private const MAX = 60;

    /** @param list<array> $locks */
    public function __construct(public readonly array $locks = []) {}

    public static function load(AiGenSession $session): self
    {
        $messages = AiGenMessage::query()
            ->where('session_id', $session->id)
            ->whereNotNull('payload_json')
            ->orderByDesc('id')
            ->limit(80)
            ->get(['id', 'payload_json']);

        foreach ($messages as $message) {
            $locks = is_array($message->payload_json) ? ($message->payload_json[self::PAYLOAD_KEY] ?? null) : null;

            if (is_array($locks)) {
                return new self(array_values(array_filter($locks, 'is_array')));
            }
        }

        return new self;
    }

    /** 记上这一轮新定下来的，同一处以新的为准 */
    public function merge(ChangeDiff $diff, string $said): self
    {
        $byKey = [];

        foreach ($this->locks as $lock) {
            $byKey[self::key($lock)] = $lock;
        }

        foreach ($diff->locks() as $lock) {
            $lock['said'] = mb_substr(trim($said), 0, 80);
            unset($byKey[self::key($lock)]);
            $byKey[self::key($lock)] = $lock;
        }

        return new self(array_slice(array_values($byKey), -self::MAX));
    }

    /**
     * 这次改动推翻了哪些锁。
     *
     * @return list<array{lock: array, text: string, silent: bool}>
     */
    public function violations(Blueprint $before, Blueprint $after, string $instruction, ?\App\Domain\Generation\Artifacts\PatternCatalog $patterns = null): array
    {
        $out = [];

        foreach ($this->locks as $lock) {
            if (! self::holds($lock, $before, $patterns) || self::holds($lock, $after, $patterns)) {
                continue;
            }

            $label = (string) ($lock['label'] ?? '');
            $out[] = [
                'lock' => $lock,
                'text' => self::describe($lock, $after, $patterns),
                // 这句话里点了名，就不是「悄悄」
                'silent' => ! self::mentions($instruction, $label),
            ];
        }

        return $out;
    }

    /** 写进修改提示词的那一段：只列现在还成立的 */
    public function promptText(Blueprint $current, ?\App\Domain\Generation\Artifacts\PatternCatalog $patterns = null): string
    {
        $lines = [];

        foreach ($this->locks as $lock) {
            if (! self::holds($lock, $current, $patterns)) {
                continue;
            }

            $lines[] = '- '.self::statement($lock, $current).(($lock['said'] ?? '') !== '' ? '（用户原话：「'.$lock['said'].'」）' : '');
        }

        if ($lines === []) {
            return '';
        }

        return "【用户在本会话里已经定下来的】\n这些是用户前面明确要过、已经改好的。这次的改动不能把它们改回去或去掉；"
            ."用户这句话没点名要改它们时，一律保持原样。确实非改不可，先在 reply 里说明会影响哪一条，不要直接改。\n"
            .implode("\n", array_slice($lines, -25));
    }

    /** @return array<string, mixed> 存进消息 payload 的那一段 */
    public function toPayload(): array
    {
        return [self::PAYLOAD_KEY => $this->locks];
    }

    // ---------- 断言 ----------

    private static function holds(array $lock, Blueprint $blueprint, ?\App\Domain\Generation\Artifacts\PatternCatalog $patterns): bool
    {
        $formKey = (string) ($lock['formKey'] ?? '');
        $ref = (string) ($lock['ref'] ?? '');
        $attr = (string) ($lock['attr'] ?? '');

        switch ((string) ($lock['scope'] ?? '')) {
            case 'form':
                $column = $blueprint->findColumn($formKey);

                return $attr === 'flow' ? ($column['node_type'] ?? '') === 'flow_form' : $column !== null;

            case 'field':
                $field = null;

                foreach ($blueprint->fields($formKey) as $f) {
                    if ((string) ($f['id'] ?? '') === $ref) {
                        $field = $f;
                    }
                }

                if ($field === null) {
                    return false;
                }

                return match ($attr) {
                    'present' => true,
                    'required' => (bool) ($field['required'] ?? false) === (bool) $lock['value'],
                    'readonly' => (bool) ($field['readonly'] ?? false) === (bool) $lock['value'],
                    'type' => (string) ($field['type'] ?? '') === (string) $lock['value'],
                    default => true,
                };

            case 'node':
                $flow = ChangeDiff::flowOf($blueprint, $formKey);
                $nodes = ChangeDiff::nodesOf($flow, $blueprint, $formKey, $patterns);
                // 节点 id 只在审批流被逐节点改过（存着节点）时才可信：换了骨架、按骨架重新展开的节点也叫 appr_1、appr_2，
                // 但已经不是原来那一步了
                $byId = ($flow['flow']['nodes'] ?? []) !== [] ? (string) ($lock['nodeId'] ?? '') : '';

                foreach (ChangeDiff::flat($nodes) as $id => $node) {
                    if ((string) ($node['name'] ?? '') !== $ref && ($byId === '' || (string) $id !== $byId)) {
                        continue;
                    }

                    return match ($attr) {
                        'approver' => ChangeDiff::who($node) === (string) $lock['value'],
                        default => true,
                    };
                }

                return false;
        }

        return true;
    }

    private static function statement(array $lock, Blueprint $blueprint): string
    {
        $form = ChangeDiff::formName($blueprint, (string) ($lock['formKey'] ?? ''));
        $label = (string) ($lock['label'] ?? '');

        return match ((string) ($lock['scope'] ?? '').'.'.(string) ($lock['attr'] ?? '')) {
            'form.present' => '要有「'.$label.'」这张单据',
            'form.flow' => '「'.$label.'」要走审批',
            'field.present' => '「'.$form.'」要有「'.$label.'」这一项',
            'field.required' => '「'.$form.'」的「'.$label.'」'.($lock['value'] ? '必须填' : '可以不填'),
            'field.readonly' => '「'.$form.'」的「'.$label.'」'.($lock['value'] ? '只读' : '可以填写'),
            'field.type' => '「'.$form.'」的「'.$label.'」用「'.\App\Domain\Generation\Contract\FieldTypeVocabulary::label((string) $lock['value']).'」',
            'node.present' => '「'.$form.'」的审批里要有「'.$label.'」这一步',
            'node.approver' => '「'.$form.'」审批的「'.$label.'」由'.$lock['value'].'审',
            default => '「'.$form.'」的「'.$label.'」保持现在的设置',
        };
    }

    private static function describe(array $lock, Blueprint $after, ?\App\Domain\Generation\Artifacts\PatternCatalog $patterns): string
    {
        $said = (string) ($lock['said'] ?? '');

        return '您之前'.($said !== '' ? '说过「'.$said.'」，定下了' : '定下了').self::statement($lock, $after).'，这次会被改掉';
    }

    /** 这句话里有没有点到这一项：全名，或者去掉「名称、照片」这类尾巴后的叫法 */
    public static function mentions(string $text, string $label): bool
    {
        if ($label === '') {
            return false;
        }

        if (mb_strpos($text, $label) !== false) {
            return true;
        }

        $short = (string) preg_replace('/(名称|名字|信息|情况|记录|编号|人员|字段|这一项|审批|审核)$/u', '', $label);

        return mb_strlen($short) >= 2 && $short !== $label && mb_strpos($text, $short) !== false;
    }

    private static function key(array $lock): string
    {
        return implode('|', [$lock['scope'] ?? '', $lock['formKey'] ?? '', $lock['ref'] ?? '', $lock['attr'] ?? '']);
    }
}
