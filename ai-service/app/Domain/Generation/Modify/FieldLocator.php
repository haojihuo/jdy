<?php

namespace App\Domain\Generation\Modify;

use App\Domain\Generation\Blueprint\Blueprint;

/**
 * 客户用简称、近义说法指单据和填写项时，找出最可能的那几处（狠测 P1）。
 *
 * 「派单那张 师傅那个」→「派单与完工」里的「维修师傅」；「店名」→「门店名称」；「钱」→「费用」。
 * 以前只有名字完整出现在原话里才算提到，简称一个都对不上，模型只拿到字段名、拿不到编号，
 * 就自己编一个，被驳回三轮后反问客户「告诉我它的编号」。
 *
 * 这里只负责排候选，不替模型拍板：
 *  - 去掉「那张 / 那个 / 的 / 吧」这类虚词后，按最长共同片段、包含关系、近义词、共同字打分；
 *  - 最近几轮对话按较低权重一起算，「那就先手填吧」这种什么名字都没有的话，也能接上上一轮说的那一项；
 *  - 回复里向客户要「编号 / ID」时，换成用业务名称列候选让他点选。
 */
final class FieldLocator
{
    /** 只是语气、指代、动作的词：在这里断开，不让它们参与匹配 */
    private const FILLERS = '/(那张|这张|那个|这个|那些|这些|那一栏|这一栏|那一项|这一项|那一块|这一块|那栏|这栏|那项|这项|那块|这块|那里|这里|那边|这边|里面|里头|上面|下面|最下面|最上面|后面|前面|一下|一点|别是|不要|不用|改成|改为|换成|弄成|设成|变成|能直接|直接|我们|咱们|你们|他们|公司|老板|告诉我|帮我|给我|怎么|什么|为啥|可以|能不能|是不是|吧|啊|呀|呢|嘛|哦|噢|了|的|地|得|把|让|给|将|就|也|都|还|再|要|能|在|和|跟|与|及|那|这|个|张|栏|项|吗|啥|呗|哈)/u';

    /** 太常见、到处都有的片段：撞上了只算一点点分 */
    private const GENERIC = ['名称', '名字', '时间', '日期', '编号', '类型', '状态', '说明', '备注', '信息', '记录', '情况', '单号', '内容', '数量', '人员', '管理', '登记', '单据', '表单', '明细'];

    /** 常用字，共同字打分时不算 */
    private const COMMON_CHARS = '的了是在人有我他这中大为上个国不以要们时来用生到作地于出就分对成会可主发年动同工也能下过子说产种面而方后多定行学法所民得经十三之进着等部度家电力里如水化高自二理起小物现实加量都两体制机当使点从业本去把性好应开它合还因由其些然前外天政四日那社义事平形相全表间样与关各重新线内数正心反你明看原又么利比或但质气第向道命此变条只没结解问意建月公无系军很情者最立代想已通并提直题党程展五果料象员革位入常文总次品式活设及管特件长求老头基资边流路级少图山统接知较将组见计别她手角期根论运农指几九区强放决西被干做必战先回则任取据处府理';

    /** 近义：客户的说法 => 系统里常见的叫法 */
    private const SYNONYMS = [
        '师傅' => ['维修师傅', '维修工', '维修人员', '技师', '技工', '处理人', '工程师', '维修员', 'technician'],
        '维修工' => ['维修师傅', '师傅', '维修人员', '处理人'],
        '店名' => ['门店名称', '门店', '店铺', '店面', '店名称'],
        '店' => ['门店', '店铺', '店面'],
        '钱' => ['金额', '费用', '价格', '价钱', '总价', '单价'],
        '费用' => ['金额', '价格', '总价', '花费', '成本'],
        '价钱' => ['单价', '价格', '金额'],
        '电话' => ['联系电话', '手机', '手机号', '联系方式'],
        '手机' => ['联系电话', '电话', '手机号', '联系方式'],
        '小区' => ['社区', '楼盘', '项目', '园区', '小区名称'],
        '楼' => ['楼栋', '楼号', '房号'],
        '照片' => ['图片', '相片', '现场照片', '拍照', '附件'],
        '图片' => ['照片', '相片'],
        '地址' => ['位置', '地点', '所在地'],
        '负责人' => ['责任人', '处理人', '经办人'],
        '责任人' => ['负责人', '处理人', '整改人'],
        '业主' => ['住户', '报修人', '客户', '联系人'],
        '客户' => ['业主', '顾客', '联系人'],
        '原因' => ['事由', '说明', '理由', '描述'],
        '问题' => ['故障', '隐患', '问题描述', '故障描述'],
        '故障' => ['问题', '报修内容', '故障描述'],
        '材料' => ['用料', '物料', '配件', '耗材'],
        '用料' => ['材料', '物料', '配件', '耗材'],
        '日子' => ['日期', '时间'],
        '慢' => ['时长', '耗时', '用时', '天数'],
        '快' => ['时长', '耗时', '用时'],
        '多久' => ['时长', '耗时', '用时', '天数'],
        '贵' => ['费用', '金额', '价格', '成本'],
        '花钱' => ['费用', '金额', '成本'],
        '啥时候' => ['日期', '时间'],
        '派单' => ['派工', '指派', '分派', '派单与完工'],
        '完工' => ['完成', '竣工', '派单与完工'],
        '回访' => ['回访记录', '业主回访', '满意度'],
        '报修' => ['报修单', '报修记录', '维修申请'],
        '进货' => ['采购', '报货', '订货'],
        '供应商' => ['供货商', '厂家'],
        '仓库' => ['库房', '库位'],
    ];

    /**
     * 每张有字段的单据的得分（话里的分 + 最近对话的分 × 0.4）。
     *
     * @return array<string, float> formKey => 分数，按高到低
     */
    public static function formScores(Blueprint $blueprint, string $text, string $context = ''): array
    {
        $said = self::segment($text);
        $recent = self::segment($context);
        $scores = [];

        foreach ($blueprint->formColumns() as $column) {
            $key = (string) ($column['key'] ?? '');

            if ($key === '') {
                continue;
            }

            $name = (string) ($column['name'] ?? '');
            $best = 0.0;
            $bestRecent = 0.0;

            foreach ($blueprint->fields($key) as $field) {
                $best = max($best, self::score($said, (string) ($field['label'] ?? '')));
                $bestRecent = max($bestRecent, self::score($recent, (string) ($field['label'] ?? '')));
            }

            // 单据名本身最重要；字段名撞上了说明多半也在说这张表
            $scores[$key] = round(self::score($said, $name) * 1.5 + $best * 0.5 + (self::score($recent, $name) * 1.5 + $bestRecent * 0.5) * 0.4, 2);
        }

        arsort($scores);

        return $scores;
    }

    /**
     * 最可能指的那几处：单据 + 填写项，按分数排。
     *
     * @return list<array{formKey: string, formName: string, fieldId: string, label: string, code: string, type: string, score: float}>
     */
    public static function candidates(Blueprint $blueprint, string $text, string $context = '', int $limit = 8, ?array $types = null): array
    {
        $said = self::segment($text);
        $recent = self::segment($context);
        $forms = self::formScores($blueprint, $text, $context);
        $top = $forms === [] ? 0.0 : max($forms);
        $out = [];

        foreach ($blueprint->formColumns() as $column) {
            $key = (string) ($column['key'] ?? '');
            $formName = (string) ($column['name'] ?? $key);
            $formScore = self::score($said, $formName) + self::score($recent, $formName) * 0.4;

            foreach ($blueprint->fields($key) as $field) {
                $type = (string) ($field['type'] ?? '');

                if ($types !== null && ! in_array($type, $types, true)) {
                    continue;
                }

                $label = (string) ($field['label'] ?? '');
                $own = self::fieldScore($text, $said, $label, $formName) + self::fieldScore($context, $recent, $label, $formName) * 0.4;

                if ($own <= 0) {
                    continue;
                }

                // 同名的项在几张表里都有时，话里提到的那张表排前面
                $score = $own + ($formScore > 0 ? 2 + $formScore * 0.3 : 0) + ($top > 0 && ($forms[$key] ?? 0) === $top ? 1 : 0);
                $out[] = [
                    'formKey' => $key,
                    'formName' => $formName,
                    'fieldId' => (string) ($field['id'] ?? ''),
                    'label' => $label,
                    'code' => (string) ($field['code'] ?? ''),
                    'type' => $type,
                    'score' => round($score, 2),
                ];
            }
        }

        usort($out, static fn (array $a, array $b): int => $b['score'] <=> $a['score']);

        return array_slice($out, 0, $limit);
    }

    /**
     * 字段名和话的相似度。撞上的那一段其实是单据名（「派单那张」里的「派单」撞上「派单时间」）时不算：
     * 客户是在说哪张单子，不是在说这一项。
     */
    private static function fieldScore(string $text, string $segmented, string $label, string $formName): float
    {
        $score = self::score($segmented, $label);

        if ($score <= 0 || $score >= 10) {
            return $score;
        }

        $piece = self::longestCommon(explode("\x01", $segmented, 2)[1] ?? '', $label);

        if ($piece !== '' && mb_strpos($formName, $piece) !== false) {
            return self::score(self::segment(str_replace($piece, '|', $text)), $label);
        }

        return $score;
    }

    /** 一个名字和一段话有多像（0 = 毫无关系） */
    public static function similarity(string $text, string $name): float
    {
        return self::score(self::segment($text), $name);
    }

    /**
     * 写进提示词的「可能指的是」：模型直接从这里拿 formKey / fieldId，不用自己编。
     */
    public static function promptText(Blueprint $blueprint, string $text, string $context = ''): string
    {
        $lines = [];

        foreach (array_slice(array_filter(self::formScores($blueprint, $text, $context), static fn (float $s): bool => $s >= 3), 0, 3, true) as $key => $score) {
            $lines[] = '  - 单据「'.($blueprint->findColumn((string) $key)['name'] ?? $key).'」（formKey='.$key.'）';
        }

        foreach (self::candidates($blueprint, $text, $context, 8) as $c) {
            $lines[] = '  - 「'.$c['formName'].'」里的「'.$c['label'].'」（formKey='.$c['formKey'].'，fieldId='.$c['fieldId'].'，code='.$c['code'].'，'.$c['type'].'）';
        }

        if ($lines === []) {
            return '';
        }

        return "【用户这句话最可能指的是】（按可能性排序；客户说的是简称、近义说法时就是这几处，直接用这里的 formKey / fieldId / code）\n".implode("\n", $lines);
    }

    /** 回复里是不是在向客户要编号、ID、字段编码这类技术标识 */
    public static function asksForId(string $reply): bool
    {
        return preg_match('/(告诉我|告知|提供|给我|发我|发一下|说一下|报一下|确认一下|填一下|麻烦您?|请您?)[^。！？\n]{0,16}(编号|编码|代码|ID|Id|id|fieldId|formKey|key|code|标识)/u', $reply) === 1
            || preg_match('/(编号|编码|ID|fieldId|formKey)[^。！？\n]{0,6}(是多少|是什么|是哪个|发我|给我|告诉我)/u', $reply) === 1
            || preg_match('/拿不到[^。！？\n]{0,12}(编号|编码|ID|id)/u', $reply) === 1;
    }

    /**
     * 护栏：回复里的技术编号换成业务名称；向客户要编号的句子去掉，换成带候选的点选。
     */
    public static function scrubReply(string $reply, Blueprint $blueprint, string $instruction, string $context = ''): string
    {
        $reply = self::humanize($reply, $blueprint);

        if (! self::asksForId($reply)) {
            return $reply;
        }

        // 回复里点到的名字（「总费用」）也是线索
        preg_match_all('/「([^」]{1,20})」/u', $reply, $m);
        $hints = trim($instruction.' '.implode(' ', $m[1] ?? []));

        $kept = [];

        foreach (preg_split('/(?<=[。！？!?\n])/u', $reply) ?: [] as $sentence) {
            if (trim($sentence) !== '' && ! self::asksForId($sentence) && preg_match('/(编号|ID|编码)/u', $sentence) !== 1) {
                $kept[] = trim($sentence);
            }
        }

        return trim(implode('', $kept)."\n".self::pickList($blueprint, $hints, $context));
    }

    /**
     * 用业务名称列出候选让客户点选。一个都对不上时列出所有单据。
     */
    public static function pickList(Blueprint $blueprint, string $text, string $context = ''): string
    {
        $candidates = self::candidates($blueprint, $text, $context, 4);

        if ($candidates !== []) {
            $lines = [];

            foreach ($candidates as $i => $c) {
                $lines[] = ($i + 1).'. 「'.$c['formName'].'」里的「'.$c['label'].'」';
            }

            return "您说的是下面哪一项？回个数字或名字就行：\n".implode("\n", $lines);
        }

        $forms = array_values(array_filter(array_map(static fn (array $c): string => (string) ($c['name'] ?? ''), $blueprint->formColumns())));

        return $forms === []
            ? '您说的是哪一项？直接说那一项的名字就行。'
            : '您说的是哪张单子上的哪一项？现在有这几张：「'.implode('」「', array_slice($forms, 0, 12)).'」，说单子名和那一项的名字就行。';
    }

    /** 回复里出现的 fld_x / frm_x / 字段 code，换成「名字」 */
    public static function humanize(string $reply, Blueprint $blueprint): string
    {
        if (preg_match('/[A-Za-z_][A-Za-z0-9_]{2,}/', $reply) !== 1) {
            return $reply;
        }

        $map = [];
        // 字段编号每张表都从 fld_1 排起：同一个编号在几张表里指不同的项时不换，免得换错
        $ambiguous = [];

        foreach ($blueprint->formColumns() as $column) {
            $key = (string) ($column['key'] ?? '');

            if ($key !== '') {
                $map[$key] = '「'.($column['name'] ?? $key).'」';
            }

            foreach ($blueprint->fields($key) as $field) {
                $label = '「'.($field['label'] ?? '').'」';

                foreach (['id', 'code'] as $k) {
                    $v = (string) ($field[$k] ?? '');

                    if (mb_strlen($v) < 3 || preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $v) !== 1) {
                        continue;
                    }

                    if (isset($map[$v]) && $map[$v] !== $label) {
                        $ambiguous[$v] = true;
                    }

                    $map[$v] ??= $label;
                }
            }
        }

        $map = array_diff_key($map, $ambiguous);

        return (string) preg_replace_callback('/(?<![A-Za-z0-9_])[A-Za-z_][A-Za-z0-9_]{2,}(?![A-Za-z0-9_])/', static function (array $m) use ($map): string {
            return $map[$m[0]] ?? $m[0];
        }, $reply);
    }

    // ---------- 打分 ----------

    /**
     * 原话去掉虚词、标点后切成的片段，用「|」隔开；前面带一份只去了空白标点的原文（「派单与完工」整名照样认得出）。
     */
    private static function segment(string $text): string
    {
        $raw = (string) preg_replace('/[\s\p{P}\p{S}]+/u', '', $text);
        $text = (string) preg_replace('/[\s\p{P}\p{S}]+/u', '|', $text);
        $text = (string) preg_replace(self::FILLERS, '|', $text);

        return $raw."\x01|".trim((string) preg_replace('/\|+/', '|', $text), '|').'|';
    }

    private static function score(string $segmentedWithRaw, string $name): float
    {
        [$raw, $segmented] = array_pad(explode("\x01", $segmentedWithRaw, 2), 2, '');
        $name = trim((string) preg_replace('/[\s\p{P}\p{S}]+/u', '', $name));
        $len = mb_strlen($name);

        if ($len < 1 || $segmented === '||') {
            return 0.0;
        }

        if ($len >= 2 && mb_strpos($raw, $name) !== false) {
            return 10.0 + min($len, 6);
        }

        $score = 0.0;
        $common = self::longestCommon($segmented, $name);
        $k = mb_strlen($common);

        if ($k >= 2) {
            $score = in_array($common, self::GENERIC, true) ? 1.0 : 2.0 * $k + 2;

            // 话里的整段都落在名字里（「师傅」⊂「维修师傅」「派单」⊂「派单与完工」）
            if (preg_match('/\|'.preg_quote($common, '/').'\|/u', $segmented) === 1 && ! in_array($common, self::GENERIC, true)) {
                $score += 2;
            }
        }

        foreach (self::SYNONYMS as $word => $alts) {
            if (mb_strpos($segmented, $word) === false) {
                continue;
            }

            foreach ($alts as $alt) {
                if ($alt === $name || (mb_strlen($alt) >= 2 && mb_strpos($name, $alt) !== false)) {
                    $score = max($score, 6.0 + ($alt === $name ? 2 : 0));
                }
            }
        }

        if ($score === 0.0) {
            // 共同字（去掉常用字）：至少两个才算，分很低，只用来排在毫不相干的后面
            $shared = 0;

            foreach (array_unique(mb_str_split($name)) as $ch) {
                if (mb_strpos(self::COMMON_CHARS, $ch) === false && preg_match('/\p{Han}/u', $ch) === 1 && mb_strpos($segmented, $ch) !== false) {
                    $shared++;
                }
            }

            $score = $shared >= 2 ? (float) $shared : 0.0;
        }

        return $score;
    }

    /** 名字里最长的、在原话片段里出现过的一段（不跨虚词） */
    private static function longestCommon(string $segmented, string $name): string
    {
        $len = mb_strlen($name);

        for ($size = min($len, 8); $size >= 2; $size--) {
            for ($i = 0; $i + $size <= $len; $i++) {
                $piece = mb_substr($name, $i, $size);

                if (mb_strpos($segmented, $piece) !== false) {
                    return $piece;
                }
            }
        }

        return '';
    }
}
