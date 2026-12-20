<?php

namespace App\Domain\Expert;

use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Stage;
use App\Domain\Generation\Stages\ClarifyService;
use App\Models\AiGenMessage;
use App\Models\AiGenSession;

/**
 * 从客户的原话里读出和「第一期放什么」有关的几件事：说没说数量、要不要完整、点名了哪些、不要哪些。
 *
 * 只看客户自己说的话、附件，和他在问题卡里亲手选的、填的。模型写的模块说明、按推荐带出来的答案不算 ——
 * 那些里面什么名字都有。纯规则，不调模型。
 */
final class UserWish
{
    private const NUMBER = '(\d{1,3}|[一二两三四五六七八九十]{1,3})';

    /** 客户明确说的张数，没说是 null */
    public readonly ?int $count;

    /** 说了要完整 / 全部 */
    public readonly bool $full;

    private readonly string $text;

    private readonly string $refused;

    /** @var array<int, string> */
    private readonly array $choices;

    /**
     * @param  array<int, string>  $sayings  按说话先后
     * @param  array<int, string>  $tables  附件里的工作表、单据名称
     * @param  array<int, string>  $choices  问题卡里客户自己选的选项（推荐带出来的不算）
     */
    public function __construct(array $sayings, private readonly array $tables = [], array $choices = [])
    {
        // 选项是我们写的话，只拿来认名字，不从里面读张数和「完整」；「暂不做检验」这类否定选项什么都没点
        $this->choices = array_values(array_filter($choices, static fn (string $c): bool => preg_match('/^(?:不|暂不|暂时没|没有|无|几乎没|基本没|基本不|完全不|都没有|均)/u', trim($c)) !== 1));
        $count = null;
        $full = false;
        $wanted = [];
        $refused = [];

        foreach ($sayings as $saying) {
            // 「不要危化品」之后的半句是不要的；「不要漏掉合同」「不要太多」不是
            preg_match_all('/(?:不要|不用|不需要|用不着|无需|暂不|先不|不做|不含|不包括|去掉)(?!漏|少|忘|太|超|多)[^，,。；;！!\n]*/u', $saying, $no);
            $refused = [...$refused, ...$no[0]];
            $rest = str_replace($no[0], ' ', $saying);
            $wanted[] = $rest;

            // 后说的算数：先说「要完整」，后来说「先做 10 张」，就是 10 张
            $said = self::countIn($rest);

            if ($said !== null) {
                [$count, $full] = [$said, false];
            } elseif (preg_match('/(?<![不欠])完整(?!性|度)|全部(?!员工|人员|门店|部门|客户|数据|记录|订单|由|是|用)|全套|全都要|一次性?(?:做|建|搭)?(?:完|全|齐|到位)/u', $rest) === 1) {
                [$count, $full] = [null, true];
            }
        }

        $this->count = $count;
        $this->full = $full;
        $this->text = FormConcept::fold(implode("\n", $wanted));
        $this->refused = FormConcept::fold(implode("\n", $refused));
    }

    public static function of(AiGenSession $session, Blueprint $blueprint): self
    {
        $picked = ClarifyService::chosenByUser($blueprint);
        $said = AiGenMessage::query()
            ->where('session_id', $session->id)
            ->where('role', 'user')
            ->where('is_conversation', true)
            ->whereIn('stage', [Stage::Intent->value, Stage::Clarify->value, Stage::Outline->value])
            ->orderBy('id')
            ->limit(30)
            ->pluck('content')
            ->all();
        $tables = [];

        foreach (app(SessionContextBridge::class)->attachmentTables($session) as $file) {
            foreach ([...(array) ($file['sheets'] ?? []), ...(array) ($file['forms'] ?? [])] as $table) {
                $tables[] = (string) ($table['name'] ?? $table['title'] ?? '');
            }
        }

        return new self(
            array_values(array_unique([trim((string) $session->intent_text), ...array_map('trim', $said), ...$picked['written']])),
            $tables,
            $picked['options'],
        );
    }

    /** 客户点名要这张表单：说了全名、附件里就有这张表、或者在问题卡里自己选了它 */
    public function names(string $formName): bool
    {
        $name = FormConcept::fold($formName);

        if (mb_strlen($name) < 2 || $this->refuses($formName)) {
            return false;
        }

        $base = FormConcept::base($formName);

        if (str_contains($this->text, $name) || (mb_strlen($base) >= 4 && str_contains($this->text, $base))) {
            return true;
        }

        foreach ($this->choices as $choice) {
            // 选项是简称：「高处作业」说的是「高处作业许可证」，「客户回访」说的是「客户回访与服务」
            foreach (preg_split('/[+＋、，,\/；;（）()]+/u', $choice) ?: [] as $part) {
                $part = FormConcept::fold($part);

                if (str_contains($part, $name) || (mb_strlen($part) >= 3 && str_starts_with($name, $part))) {
                    return true;
                }
            }
        }

        foreach ($this->tables as $table) {
            if ($table !== '' && FormConcept::same(['name' => $table], ['name' => $formName])) {
                return true;
            }
        }

        return false;
    }

    /** 话里沾到边：「客户」之于「客户档案」，「检维修」之于「设备设施与检维修」 */
    public function touches(string $name): bool
    {
        foreach (preg_split('/[与和及、\/（）()\s]+/u', $name) ?: [] as $part) {
            $part = FormConcept::base($part);

            if (mb_strlen($part) >= 2 && str_contains($this->text.FormConcept::fold(implode('', $this->choices)), $part)) {
                return true;
            }
        }

        return false;
    }

    public function refuses(string $formName): bool
    {
        $name = FormConcept::fold($formName);

        return $name !== '' && $this->refused !== '' && str_contains($this->refused, $name);
    }

    private static function countIn(string $text): ?int
    {
        // 「现在有 30 张表」说的是现状，不是要求
        $pattern = '/(?<![第\d])'.self::NUMBER.'\s*(?:多|来|几)?\s*[张个份]\s*(?:核心|主要|基本)?\s*(?:表单|表格|表(?!示|明|现|达)|单据|台账)(?![^，。；\n]{0,4}(?:系统|管理|应用|平台|软件))/u';

        if (preg_match_all($pattern, $text, $found, PREG_OFFSET_CAPTURE | PREG_SET_ORDER) === 0) {
            return null;
        }

        $sum = 0;

        foreach ($found as $hit) {
            $number = self::number($hit[1][0]);
            $before = mb_substr(substr($text, 0, $hit[0][1]), -8);

            if ($number === 0 || preg_match('/(?:现有|现在|目前|原来|已有|已经|每|这|那|其中|(?<![要需])有)[^，。；]{0,3}$/u', $before) === 1) {
                continue;
            }

            // 说了总数就以总数为准，后面的「一张记设备、一张记维修」是在解释
            if (preg_match('/(?:只要|只需要?|只做|只建|就要|就做|就建|仅需?|一共|总共|合计|控制在|不(?:要)?超过|最多|大概|大约|先做|先建|先搭)[^，。；]{0,4}$/u', $before) === 1) {
                return $number;
            }

            $sum += $number;
        }

        // 单单一句「一张表」多半是在描述某一张，不是在限定总数
        return $sum > 1 ? $sum : null;
    }

    private static function number(string $raw): int
    {
        if (ctype_digit($raw)) {
            return (int) $raw;
        }

        $digits = ['一' => 1, '二' => 2, '两' => 2, '三' => 3, '四' => 4, '五' => 5, '六' => 6, '七' => 7, '八' => 8, '九' => 9];

        if (! str_contains($raw, '十')) {
            // 「一两张」按多的算；「三五张」同理
            return max(array_map(static fn (string $c): int => $digits[$c] ?? 0, mb_str_split($raw)));
        }

        [$tens, $ones] = explode('十', $raw, 2);

        return ($tens === '' ? 1 : $digits[$tens] ?? 1) * 10 + ($ones === '' ? 0 : $digits[$ones] ?? 0);
    }
}
