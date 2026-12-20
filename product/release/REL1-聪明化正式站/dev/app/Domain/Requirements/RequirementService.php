<?php

namespace App\Domain\Requirements;

use App\Domain\Attachments\AiSessionAttachment;
use App\Domain\Attachments\AttachmentScope;
use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Contract\FieldTypeVocabulary;
use App\Models\AiGenMessage;
use App\Models\AiGenProposal;
use App\Models\AiGenSession;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 用户硬要求的账本：从哪些话里抽、抽出来怎么给模型看、核对结果存哪。
 *
 * 一份「要求集」(set) 的形状：
 *   items    list   每条要求，见 RequirementParser
 *   floating list   说了控件却没说字段的（「做个下拉，选项用附件里的」）
 *   tables   list   会话附件里的表格数据
 *   texts    list   用户原话，按先后
 *   by_table bool   「参考表格建表」
 */
class RequirementService
{
    private const MAX_MESSAGES = 60;

    private const MAX_TEXT = 8000;

    public function __construct(private readonly AttachmentTables $attachments) {}

    /** 生成新系统：看用户到目前为止说过的所有话 */
    public function forGeneration(AiGenSession $session, Blueprint $blueprint): array
    {
        $tables = $this->attachments->forSession($session);
        $texts = $this->userTexts($session);
        $parser = $this->parser($blueprint, $tables);
        $items = [];
        $floating = [];
        $byTable = false;
        $last = [];

        foreach ($texts as $text) {
            $r = $parser->parse($text, self::refersBack($text) ? $last : []);
            $items = [...$items, ...$r['items']];
            $floating = [...$floating, ...$r['unbound']];
            $byTable = $byTable || $r['by_table'];
            $last = $r['last'] !== [] ? array_slice($r['last'], -1) : $last;
        }

        $set = ['items' => RequirementParser::merge(self::withoutFillers($items)), 'floating' => self::uniqueFloating($floating), 'tables' => $tables, 'texts' => $texts, 'by_table' => $byTable];
        $this->store($session, ['items_json' => [...$set['items'], ...$set['floating']]]);

        return $set;
    }

    /**
     * 对话里改系统：只看这一轮说的话。以前的要求不重新强加 —— 用户后来可能手动改过。
     *
     * @param  array<string, mixed>  $selection
     */
    public function forTurn(AiGenSession $session, Blueprint $blueprint, string $instruction, array $selection): array
    {
        $tables = $this->attachments->forSession($session);
        $texts = $this->turnTexts($session, $instruction);
        $parser = $this->parser($blueprint, $tables);
        $selected = self::selectedLabels($blueprint, $selection);
        $items = [];
        $floating = [];
        $byTable = false;

        foreach ($texts as $i => $text) {
            // 「还是不对，我要的是下拉」：没点名字段，指的是上一句说的那个
            $context = $selected !== [] ? $selected : ($i === 0 && self::refersBack($text) ? $this->lastSubject($session, $parser, $text) : ($last ?? []));
            $r = $parser->parse($text, $context);
            $items = [...$items, ...$r['items']];
            $floating = [...$floating, ...$r['unbound']];
            $byTable = $byTable || $r['by_table'];
            $last = $r['last'] !== [] ? $r['last'] : ($last ?? []);
        }

        $set = ['items' => RequirementParser::merge(self::withoutFillers($items)), 'floating' => self::uniqueFloating($floating), 'tables' => $tables, 'texts' => $texts, 'by_table' => $byTable];

        if ($set['items'] !== []) {
            $this->store($session, ['items_json' => RequirementParser::merge([...$this->stored($session, 'items_json'), ...$set['items']])]);
        }

        return $set;
    }

    /** @param  list<array<string, mixed>>  $results */
    public function saveResults(AiGenSession $session, array $results): void
    {
        $this->store($session, ['results_json' => ['at' => now()->toIso8601String(), 'results' => array_slice($results, 0, 200)]]);
    }

    /**
     * 账本里现在记着的内容（给接口 / 排查用）。
     *
     * @return array{items: list<array<string, mixed>>, results: array<string, mixed>}
     */
    public function ledger(AiGenSession $session): array
    {
        return ['items' => array_values($this->stored($session, 'items_json')), 'results' => $this->stored($session, 'results_json')];
    }

    // ---------- 给模型看的 ----------

    /** 硬要求清单。没有就是空串 */
    public static function checklist(array $set): string
    {
        $lines = [];

        foreach ([...$set['items'], ...$set['floating']] as $i => $item) {
            $bits = [];
            $choice = RequirementParser::isChoice($item['control']);

            if ($item['control'] !== null) {
                $bits[] = '控件：'.self::controlText($item['control']);
            }
            if ($item['options'] !== []) {
                $bits[] = ($item['append'] ? '在原有选项上增加：' : '选项就是：').implode('、', $item['options']);
            }
            if ($item['source'] !== null) {
                $hit = AttachmentTables::locate($set['tables'], $item['source'], $item['field']);
                $bits[] = $hit !== null
                    ? '选项用 options_from: {"attachment_id": '.$hit['attachment_id'].', "sheet": "'.$hit['sheet'].'", "column": "'.$hit['column'].'"}（系统会自己取出 '.$hit['count'].' 个值，不要抄）'
                    : '选项来自附件：从下面的附件列里选出对应的那一列，写成 options_from';
            }
            if ($item['target'] !== null) {
                $bits[] = '关联「'.$item['target'].'」这张表（type=select_data）';
            }
            if ($item['count'] !== null && $item['options'] === [] && $choice) {
                $bits[] = '正好 '.$item['count'].' 个选项';
            }
            if ($item['required'] !== null) {
                $bits[] = $item['required'] ? '必填（required=true）' : '不必填（required=false）';
            }
            if ($item['default'] !== null) {
                $bits[] = '默认值 default="'.$item['default'].'"';
            }

            $subject = $item['field'] !== '' ? '字段「'.$item['field'].'」' : '（没说是哪个字段，请按附件列名和上下文判断）';
            $lines[] = ($i + 1).'. '.($item['form'] !== null ? '表单「'.$item['form'].'」的' : '').$subject.'：'.implode('；', $bits).'。原话：'.mb_substr($item['quote'], 0, 120);

            if (count($lines) >= 60) {
                break;
            }
        }

        return $lines === [] ? '' : "【用户的硬要求】系统会逐条核对，控件类型不能换成别的（说了下拉就不能给文本框），和其它建议冲突时以这里为准；只适用于本表单里有的字段：\n".implode("\n", $lines);
    }

    /** 用户原话。是用户自己说的，当要求看；长了留头留尾 */
    public static function words(array $set, int $maxChars = 4000): string
    {
        $out = [];
        $left = $maxChars;

        foreach ($set['texts'] as $i => $text) {
            $text = trim($text);
            $cap = $i === 0 ? (int) ($maxChars * 0.6) : (int) ($maxChars * 0.2);

            if ($text === '' || $left <= 0) {
                continue;
            }
            $text = mb_strlen($text) > $cap ? mb_substr($text, 0, $cap).'…' : $text;
            $left -= mb_strlen($text);
            $out[] = '- '.$text;
        }

        return $out === [] ? '' : "【用户的原话】按先后顺序，前后矛盾时以后说的为准：\n\"\"\"\n".implode("\n", $out)."\n\"\"\"";
    }

    /** 附件数据目录 + 怎么用它 */
    public static function catalog(array $set, int $maxChars = 6000): string
    {
        $text = AttachmentTables::promptText($set['tables'], $maxChars);

        if ($text === '') {
            return '';
        }

        return "【附件里的表格数据】\n".$text."\n"
            ."用法：某个字段的可选值就在上面某一列里时，写 \"type\": \"select\"（或用户指定的单选 / 多选），并用 \"options_from\": {\"attachment_id\": 数字, \"sheet\": \"表名\", \"column\": \"列名\"} 引用那一列，"
            .'不要自己抄选项、不要编选项，系统会取出全部取值。列名、表名照上面引号里的写。'
            .($set['by_table'] ? "\n用户要求参考表格来建表：表格里和本表单有关的列都要有对应字段，字段名沿用列名，控件按「建议控件」来。" : '');
    }

    public static function controlText(string $control): string
    {
        return match ($control) {
            'select' => '下拉单选（type=select）',
            'multi_select' => '下拉多选（type=multi_select）',
            'radio' => '单选按钮（type=radio）',
            'checkbox' => '复选框（type=checkbox）',
            'multi' => '多选（type=multi_select 或 checkbox）',
            'date' => '日期（type=date_time，format=YYYY-MM-DD）',
            'datetime' => '日期时间（type=date_time，format=YYYY-MM-DD HH:mm）',
            'date_range' => '日期范围（type=date_range）',
            'money' => '金额（type=number，semantic=money）',
            'percent' => '百分比（type=number，semantic=percent）',
            'number' => '数字（type=number）',
            'image' => '图片上传（type=image_upload）',
            'attachment' => '附件上传（type=attachment）',
            'member' => '选人员（type=member_picker）',
            'member_multi' => '选多个人员（type=member_multi）',
            'department' => '选部门（type=department_picker）',
            'department_multi' => '选多个部门（type=department_multi）',
            'serial' => '自动编号（type=serial_number）',
            'textarea' => '多行文本（type=textarea）',
            'text' => '文本（type=input_text）',
            'relation' => '关联别的表单（type=select_data）',
            default => $control,
        };
    }

    // ---------- 用户说过的话 ----------

    /** @return list<string> */
    private function userTexts(AiGenSession $session): array
    {
        $texts = [trim((string) $session->intent_text)];

        try {
            // 粘贴的长文字也是附件：只算此刻可读的那几份（附件按消息生效，见 AttachmentScope）
            foreach (AttachmentScope::apply(AiSessionAttachment::query()->where('company_id', $session->company_id)->where('session_id', $session->id), $session)->orderBy('id')->get() as $a) {
                // 还挂在输入框里没发出去的粘贴内容，不算他说过的话
                if (AttachmentTables::isPaste($a) && $a->message_id !== null) {
                    $texts[] = $this->attachments->pastedText($a);
                }
            }

            $messages = AiGenMessage::query()->where('session_id', $session->id)->where('role', 'user')->where('is_conversation', true)
                ->orderByDesc('id')->limit(self::MAX_MESSAGES)->get(['id', 'content'])->reverse();
            $reverted = self::revertedRanges($session);

            foreach ($messages as $message) {
                // 回到某一版之后，那一版之后说的话不再算需求（复测 D4 · N4）
                if (! self::inRanges((int) $message->id, $reverted)) {
                    $texts[] = (string) $message->content;
                }
            }
        } catch (Throwable $e) {
            Log::warning('ai.requirements.texts_failed', ['session_id' => $session->id, 'error' => mb_substr($e->getMessage(), 0, 200)]);
        }

        $out = [];

        foreach ($texts as $text) {
            $text = mb_substr(trim($text), 0, self::MAX_TEXT);

            // 第一条消息往往就是 intent_text 本身
            if ($text !== '' && ! in_array($text, $out, true)) {
                $out[] = $text;
            }
        }

        return $out;
    }

    /**
     * 这一轮的话：最初那句 + 针对同一份方案补充过的意见（方案会一版版重出，但要求是累计的）。
     *
     * @return list<string>
     */
    private function turnTexts(AiGenSession $session, string $instruction): array
    {
        $texts = [$instruction];

        try {
            // 这句话里带着的长粘贴（前端把长文字转成了附件）也是他这次说的
            $messageId = AiGenMessage::query()->where('session_id', $session->id)->where('role', 'user')->where('is_conversation', true)
                ->where('content', $instruction)->max('id');

            if ($messageId !== null) {
                foreach (AiSessionAttachment::query()->where('company_id', $session->company_id)->where('session_id', $session->id)->where('message_id', $messageId)->orderBy('id')->get() as $a) {
                    if (AttachmentTables::isPaste($a)) {
                        $texts[] = $this->attachments->pastedText($a);
                    }
                }
            }

            // 这一份待定方案的那一串（同一句话一版版重出的）：从待定的那张往前，连着是同一句话、被新版顶掉的才算。
            // 复测 D4 · N4：以前取「同一句话最早的一张」，测试里回退后重放同一句，就把上一轮回退前说的「改成选人」「那就先手填吧」也套用了
            $pendingCard = AiGenProposal::query()->where('session_id', $session->id)->where('instruction', $instruction)
                ->where('status', AiGenProposal::STATUS_PENDING)->orderByDesc('id')->first();
            $first = $pendingCard;
            $pending = $pendingCard !== null;

            if ($pendingCard !== null) {
                foreach (AiGenProposal::query()->where('session_id', $session->id)->where('id', '<', $pendingCard->id)
                    ->orderByDesc('id')->limit(20)->get(['id', 'instruction', 'status', 'created_at']) as $earlier) {
                    if ($earlier->instruction !== $instruction || $earlier->status !== AiGenProposal::STATUS_SUPERSEDED) {
                        break;
                    }
                    $first = $earlier;
                }
            }

            if ($pending) {
                foreach (AiGenMessage::query()->where('session_id', $session->id)->where('role', 'user')->where('is_conversation', true)
                    ->where('created_at', '>=', $first->created_at)->orderBy('id')->limit(20)->get(['id', 'content']) as $message) {
                    if (! self::inRanges((int) $message->id, self::revertedRanges($session))) {
                        $texts[] = (string) $message->content;
                    }
                }
            }
        } catch (Throwable $e) {
            Log::warning('ai.requirements.turn_texts_failed', ['session_id' => $session->id, 'error' => mb_substr($e->getMessage(), 0, 200)]);
        }

        return array_values(array_unique(array_filter(array_map(static fn (string $t): string => mb_substr(trim($t), 0, self::MAX_TEXT), $texts))));
    }

    /**
     * 「那就先手填吧」被解析成要加一个叫「那就」的字段（复测 D4 · N4）：口头语、虚词当不了字段名。
     * RequirementParser 本身由合并负责人另行加过滤（见 product/studio-handoff/D5），这里在调用方再兜一道。
     *
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    public static function withoutFillers(array $items): array
    {
        return array_values(array_filter($items, static fn (array $item): bool => ! self::isFiller((string) ($item['field'] ?? ''))));
    }

    public static function isFiller(string $field): bool
    {
        $field = trim($field);

        if ($field === '') {
            return false;   // 没点名字段的要求另有处理（floating），不在这里判
        }

        if (preg_match('/^(那就|那么|然后|还是|要不|要不然|那还是|这就|就先|先|那|就|也|都|再|还|好的?|行吧?|可以|嗯+|哦+|这样|那样|这个|那个|这些|那些|先手填|手填|手动填|自己填|随便|算了|不用了?)$/u', $field) === 1) {
            return true;
        }

        // 全是虚字拼起来的（「那就先」「就先这样」）
        return mb_strlen($field) <= 4 && preg_match('/^[那就先也都再还这样么吧了呢啊嗯哦好行]+$/u', $field) === 1;
    }

    /**
     * 回退记下的「不再算需求」的消息段（已被恢复的不算）。
     *
     * @return list<array{0: int, 1: int}>
     */
    public static function revertedRanges(AiGenSession $session): array
    {
        try {
            $out = [];

            foreach (AiGenMessage::query()->where('session_id', $session->id)->where('role', 'system')->whereNotNull('payload_json')
                ->orderByDesc('id')->limit(200)->get(['id', 'payload_json']) as $message) {
                $range = is_array($message->payload_json) ? ($message->payload_json['requirements_reverted'] ?? null) : null;

                if (is_array($range) && ! ($range['restored'] ?? false) && isset($range['after'], $range['until'])) {
                    $out[] = [(int) $range['after'], (int) $range['until']];
                }
            }

            return $out;
        } catch (Throwable) {
            return [];
        }
    }

    /** @param list<array{0: int, 1: int}> $ranges */
    private static function inRanges(int $id, array $ranges): bool
    {
        foreach ($ranges as [$after, $until]) {
            if ($id > $after && $id <= $until) {
                return true;
            }
        }

        return false;
    }

    /** 回退时：账本里从被退掉的那几句话解析出的要求一起清掉 */
    public function forgetSaidBetween(AiGenSession $session, int $after, int $until): void
    {
        $said = AiGenMessage::query()->where('session_id', $session->id)->where('role', 'user')->where('is_conversation', true)
            ->where('id', '>', $after)->where('id', '<=', $until)->pluck('content')->map(static fn ($c): string => (string) $c)->all();

        if ($said === []) {
            return;
        }

        $items = $this->stored($session, 'items_json');
        $kept = array_values(array_filter($items, static function ($item) use ($said): bool {
            $quote = is_array($item) ? trim((string) ($item['quote'] ?? '')) : '';

            if ($quote === '') {
                return true;
            }

            foreach ($said as $text) {
                if (str_contains($text, $quote)) {
                    return false;
                }
            }

            return true;
        }));

        if (count($kept) !== count($items)) {
            $this->store($session, ['items_json' => $kept]);
        }
    }

    private static function refersBack(string $text): bool
    {
        return preg_match('/还是|不对|不行|这个|那个|它|刚才|刚刚|上面|应该是|不是(?:让|要|说)|明明|我要的是|再改/u', $text) === 1;
    }

    /** @return list<string> */
    private function lastSubject(AiGenSession $session, RequirementParser $parser, string $now): array
    {
        $last = [];

        foreach ($this->userTexts($session) as $text) {
            if ($text !== trim($now)) {
                $r = $parser->parse($text, $last);
                $last = $r['last'] !== [] ? array_slice($r['last'], -1) : $last;
            }
        }

        return $last;
    }

    /** @return list<string> */
    private static function selectedLabels(Blueprint $blueprint, array $selection): array
    {
        if (($selection['kind'] ?? '') !== 'field') {
            return [];
        }

        $byId = array_column($blueprint->fields((string) ($selection['formKey'] ?? '')), 'label', 'id');
        $labels = [];

        foreach ((array) ($selection['ids'] ?? []) as $id) {
            if (is_scalar($id) && isset($byId[(string) $id])) {
                $labels[] = (string) $byId[(string) $id];
            }
        }

        return $labels;
    }

    private function parser(Blueprint $blueprint, array $tables): RequirementParser
    {
        $forms = [];
        $known = [];

        foreach ($blueprint->formColumns() as $column) {
            $forms[] = (string) ($column['name'] ?? '');

            foreach ($blueprint->fields((string) ($column['key'] ?? '')) as $field) {
                if (FieldTypeVocabulary::isDataBearing((string) ($field['type'] ?? ''))) {
                    $known[] = (string) ($field['label'] ?? '');
                }
            }
        }

        foreach ($tables as $t) {
            foreach ($t['sheets'] as $s) {
                foreach ($s['columns'] as $c) {
                    $known[] = (string) $c['name'];
                }
            }
        }

        return new RequirementParser($forms, $known, array_column($tables, 'filename'));
    }

    private static function uniqueFloating(array $floating): array
    {
        return array_values(array_column(array_slice($floating, -5), null, 'quote'));
    }

    // ---------- 落库 ----------

    private function stored(AiGenSession $session, string $column): array
    {
        try {
            $row = DB::table('ai_session_requirements')->where('session_id', $session->id)->where('company_id', $session->company_id)->value($column);

            return is_string($row) ? (array) json_decode($row, true) : [];
        } catch (Throwable) {
            return [];
        }
    }

    /** 存不下来不影响生成：账本是用来核对和排查的，不是生成的前提 */
    private function store(AiGenSession $session, array $values): void
    {
        try {
            $values = array_map(static fn (array $v): string => (string) json_encode($v, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), $values);
            $now = now();

            if (DB::table('ai_session_requirements')->where('session_id', $session->id)->update($values + ['updated_at' => $now]) === 0) {
                DB::table('ai_session_requirements')->insertOrIgnore(['company_id' => $session->company_id, 'session_id' => $session->id, 'created_at' => $now, 'updated_at' => $now] + $values);
            }
        } catch (Throwable $e) {
            Log::warning('ai.requirements.store_failed', ['session_id' => $session->id, 'error' => mb_substr($e->getMessage(), 0, 200)]);
        }
    }
}
