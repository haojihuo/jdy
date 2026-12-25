<?php

namespace App\Domain\Generation\Modify;

/**
 * 复测 F11 · 原则②：一个结论一个出处。
 *
 * 以前同一张方案卡的同一条，有三处各判各的：ExecutionReport::covered（按名字在改动里找）、PromiseCheck（结构化核对）、
 * 出卡时存下的「落不了地」。于是会话 78 #106 一条回复里先说「在职状态的选项改为…培训中」，又说「培训中没做到」，
 * 对账段说「不能算改好了」——几处互相矛盾。
 *
 * 现在每一条方案条目只有一个结论，三种之一：
 *  - ok：做到了；
 *  - unmet：确定没做到——只有 PromiseCheck 在最终蓝本里确定找不到承诺的结果时才是；
 *    唯一的例外：这次系统里一处都没改（ChangeDiff 为空），卡上写了的当然都没做到；
 *  - unsure：认不准（不打勾，也不说没做到，只记在审计里）。
 * 回复正文的「没做到的」、对账段、状态行、流水线检查完那一句、方案卡上的「落不了地」，都从这里出。
 */
final class Verdict
{
    public const OK = 'ok';

    public const UNMET = 'unmet';

    public const UNSURE = 'unsure';

    /** 各处写「这一条没做到」的说法：前缀 + 「条目名」 + 后缀 */
    private const ITEM_LINES = [
        ['方案里的「', '」这次没有对应的改动'],
        ['「', '」这条同意后也不会生效'],
        ['「', '」这条按现在的做法落不了地'],
        ['方案里答应的「', '」没做到'],
        ['没做到：「', '」这条按现在的做法落不了地'],
    ];

    /**
     * 每一条方案条目的结论。
     *
     * @param  list<array{title?: string, detail?: string}>  $planItems
     * @param  list<array<string, mixed>>  $checked  PromiseCheck::verify 的结果
     * @return array<string, array{status: string, why: list<string>}>  条目名 => 结论
     */
    public static function items(array $planItems, array $checked, bool $nothingChanged = false): array
    {
        $statuses = [];
        $whys = [];
        foreach ($planItems as $item) {
            $title = is_array($item) ? self::title($item) : '';
            if ($title !== '') {
                $statuses[$title] ??= [];
                $whys[$title] ??= [];
            }
        }
        foreach ($checked as $c) {
            $t = (string) ($c['item'] ?? '');
            if ($t === '') {
                continue;
            }
            $statuses[$t][] = (string) ($c['status'] ?? '');
            $whys[$t] ??= [];
            if (($c['status'] ?? '') === 'unmet') {
                $whys[$t][] = (string) ($c['why'] ?? '');
            }
        }
        $out = [];
        foreach ($statuses as $t => $list) {
            $status = match (true) {
                in_array('unmet', $list, true) => self::UNMET,
                // 一条里拆出好几样，全都 ok 才算做到
                $list !== [] && array_unique($list) === ['ok'] => self::OK,
                // 系统里一处都没改：卡上写了的当然都没做到
                $nothingChanged => self::UNMET,
                default => self::UNSURE,
            };
            $out[(string) $t] = ['status' => $status, 'why' => array_values(array_unique($whys[$t] ?? []))];
        }

        return $out;
    }

    /**
     * 「没做到的」各条里，讲某一条方案条目的那几句，只留结论是 unmet 的那一句（PromiseCheck 说得具体的那句）；
     * 讲平台做不到的（短信、定时推送…）、没执行成的，不归哪一条，原样留着。
     *
     * @param  list<string>  $lines
     * @param  array<string, array{status: string, why: list<string>}>  $verdict
     * @return list<string>
     */
    public static function filter(array $lines, array $verdict, bool $nothingChanged = false): array
    {
        $out = [];
        foreach ($lines as $line) {
            $line = (string) $line;
            $item = self::itemOf($line, array_keys($verdict));
            if ($item === null) {
                $out[] = $line;

                continue;
            }
            $status = $verdict[$item]['status'];
            if ($status !== self::UNMET) {
                continue;
            }
            // 同一条只说一次：优先 PromiseCheck 那句（「方案里答应的「X」没做到：…」），一处都没改时留「没有对应的改动」那句
            $own = str_starts_with($line, '方案里答应的「') || str_contains($line, '这条按现在的做法落不了地');
            if ($own || $nothingChanged) {
                $out[] = $line;
            }
        }

        return array_values(array_unique($out));
    }

    /** 这一句说的是哪一条方案条目（按条目名对，条目名里可以带「」） */
    public static function itemOf(string $line, array $titles): ?string
    {
        usort($titles, static fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));
        foreach ($titles as $t) {
            foreach (self::ITEM_LINES as [$pre, $post]) {
                if (str_contains($line, $pre.$t.$post)) {
                    return $t;
                }
            }
        }

        return null;
    }

    public static function title(array $item): string
    {
        $title = trim((string) ($item['title'] ?? ''));
        $text = trim((string) preg_replace('/^[。\s]+|[。\s]+$/u', '', $title.'。'.(string) ($item['detail'] ?? '')));

        return $title !== '' ? $title : mb_substr($text, 0, 20);
    }

    /** 审计用：认不准的那几条（不进回复） @return list<array{item: string, why: string}> */
    public static function unsure(array $verdict, array $checked): array
    {
        $out = [];
        foreach ($verdict as $t => $v) {
            if ($v['status'] !== self::UNSURE) {
                continue;
            }
            $whys = [];
            foreach ($checked as $c) {
                if ((string) ($c['item'] ?? '') === $t && ($c['status'] ?? '') !== 'ok' && trim((string) ($c['why'] ?? '')) !== '') {
                    $whys[] = (string) $c['why'];
                }
            }
            $out[] = ['item' => $t, 'why' => $whys === [] ? '没拆出能核对的承诺' : implode('；', array_unique($whys))];
        }

        return $out;
    }

    /**
     * 方案卡分析里模型自己写的「平台做不到」的事（「轮播和语音播报平台做不到」「第三处「自动发短信」平台做不到」）。
     * 出卡时存下，同意后最终回复的「没做到的」里也要列（卡上说了做不到，最后不能不提）。
     *
     * @return list<string>
     */
    public static function cannotDo(string $analysis, string $where = '方案卡上已说明'): array
    {
        $out = [];
        foreach (preg_split('/[。；;\n]+/u', $analysis) ?: [] as $sentence) {
            $sentence = trim($sentence);
            if (preg_match('/^(.{2,40}?)(?:这一?(?:条|项|块|处)|这件事|这个)?(?:平台|系统|这里|目前|暂时)?(?:都|也|还|是)?(?:做不到|做不了|实现不了|不支持|办不到|没法做|无法实现|没有这个功能)/u', $sentence, $m) !== 1) {
                continue;
            }
            $what = trim((string) preg_replace('/^(?:但是?|不过|另外|而|其中|第[一二三四五六七八九十0-9]+(?:处|条|项)|您要的|你要的|要的)[，,：:\s]*/u', '', $m[1]));
            // 复测 F15（HK15 · S-A3）：PHP 的 trim 按字节去字符——「，：「」」的字节会把「罚」（E7 BD 9A）这类字切掉半个，
            // 存进 analysis_json 时 json_encode 失败，整回合报错、没有回复（照扣点）。按字去
            $what = \App\Support\Text::trim((string) preg_replace('/(?:这一?(?:条|项|块|处))$/u', '', $what), " ，,：:「」");
            // 「先说清楚，下面这些平台做不到…」是段落开头，不是某一件事
            if (mb_strlen($what) < 2 || preg_match('/(?:不是|并非|没有)$|下面|以下|这些|如下|先说清楚/u', $what) === 1) {
                continue;
            }
            $tail = mb_substr(trim((string) preg_replace('/^.*?(?:做不到|做不了|实现不了|不支持|办不到|没法做|无法实现|没有这个功能)[：:，,—\s]*/u', '', $sentence)), 0, 50);
            // 复测 F13（HK13 阻塞③）：「有一点做不到：平台没有自动打电话的能力…」——「有一点」不是那件事，事情在冒号后面
            if (preg_match('/^(?:有|还有)?(?:一|两|二|三|几)?(?:点|处|件|条|项|个地方|件事)$/u', $what) === 1) {
                $what = trim((string) preg_replace('/^(?:平台|系统)?(?:没有|不能|没法|无法)/u', '', (string) preg_split('/[，,]/u', $tail)[0]));
                $what = (string) preg_replace('/的?能力$/u', '', $what);
                if (mb_strlen($what) < 2) {
                    continue;
                }
                $tail = mb_substr(trim((string) preg_replace('/^[^，,]*[，,]\s*/u', '', $tail, 1)), 0, 50);
            }
            // 复测 F12（HK12）：「替代办法见说明」后面却没有说明——这种指过去的话不当替代办法，照实给一个能做的
            if (preg_match('/^(?:替代(?:办法|做法|方案)?|办法|具体)?(?:见|看)(?:说明|下面|下文|下方|后面)/u', $tail) === 1) {
                $tail = '这一项对话里配不了；能做的是在单据上加一个记录项，由经办人手工记下来';
            }
            $out[] = $what.'：平台做不到'.($where !== '' ? '（'.$where.'）' : '').($tail !== '' ? '，'.$tail : '').'。';
        }

        return array_values(array_unique($out));
    }

    /**
     * 卡上说过做不到、最终回复「没做到的」里还没说到的（按意思去重：和已有那几条字对重合多的算说过了）。
     *
     * @param  list<string>  $cannot
     * @param  list<string>  $already
     * @return list<string>
     */
    /**
     * 复测 F24（HK24 · H24-S3）：出卡时还没建好的（目标单是这张卡新建的），卡上 / 原型里先记了一句「这次还没配上自动生成」；
     * 同意后规则真建出来了（最终核对 Verdict 里生成规则这条是 ok，或最终蓝本比改之前多了 / 改了一条生成规则、且没有判 unmet 的规则条目），
     * 这句就不能再出现在「没做到的」里——以最终核对为准，不让前后两种说法打架。
     *
     * @param  list<string>  $lines
     * @param  list<array<string, mixed>>  $checked  PromiseCheck::verify 的结果
     * @return list<string>
     */
    public static function withoutSettledAutoCreate(array $lines, array $checked, \App\Domain\Generation\Blueprint\Blueprint $before, \App\Domain\Generation\Blueprint\Blueprint $after): array
    {
        $ok = false;
        foreach ($checked as $c) {
            if (($c['kind'] ?? '') === 'rule') {
                if (($c['status'] ?? '') !== 'ok') {
                    return $lines;
                }
                $ok = true;
            }
        }
        if (! $ok) {
            $old = [];
            foreach (\App\Domain\Generation\DocRules\DocRules::all($before) as $r) {
                $old[(string) ($r['source'] ?? '').'|'.(string) ($r['target'] ?? '')] = json_encode($r['conditions'] ?? []);
            }
            foreach (\App\Domain\Generation\DocRules\DocRules::all($after) as $r) {
                $k = (string) ($r['source'] ?? '').'|'.(string) ($r['target'] ?? '');
                if ((! isset($old[$k]) || $old[$k] !== json_encode($r['conditions'] ?? [])) && ($r['missing'] ?? []) === []) {
                    $ok = true;
                }
            }
        }
        if (! $ok) {
            return $lines;
        }

        return array_values(array_filter($lines, static fn ($l): bool => ! (is_string($l) && str_contains($l, '这次还没配上自动生成'))));
    }

    public static function missingCannot(array $cannot, array $already): array
    {
        $out = [];
        // 复测 F13（HK13 阻塞③）：「自动打电话通知：…」和「有一点：平台做不到…打电话…」是一件事——按能力类别去重
        $kinds = [];
        // 只看每条冒号前说的那件事（后面的替代办法里会提到「消息 / 服务号」，不能拿来算）
        $headOf = static fn (string $l): string => (string) preg_replace('/[：:].*$/su', '', $l);
        foreach ($already as $a) {
            array_push($kinds, ...CapabilityGaps::requested($headOf((string) $a)));
        }
        foreach ($cannot as $line) {
            $mine = CapabilityGaps::requested($headOf((string) $line));
            if ($mine !== [] && array_diff($mine, $kinds) === []) {
                continue;
            }
            array_push($kinds, ...$mine);
            $head = (string) preg_replace('/：.*$/u', '', $line);
            // 一件事拆在好几条里说过（「打电话通知和连电子秤」↔「自动打电话通知：…」「连电子秤 / 设备自动读数：…」）也算说过
            $dup = self::overlap($head, implode('', array_map('strval', $already))) >= 0.75;
            foreach ($dup ? [] : $already as $a) {
                if (self::overlap($head, (string) $a) >= 0.5) {
                    $dup = true;
                    break;
                }
            }
            if (! $dup) {
                $out[] = $line;
            }
        }

        return $out;
    }

    /**
     * 复测 F12（HK12 阻塞②）：直接改模式（不出方案卡）也走同一个结论。客户这句话按小句拆成「条目」，
     * 用 PromiseCheck 在最终蓝本里核；只有确定没做到的才进「没做到的」，认不准的只进审计。
     *
     * @param  list<array<string, mixed>>  $ops
     * @return array{unmet: list<string>, verdict: array<string, array{status: string, why: list<string>}>, unsure: list<array{item: string, why: string}>, promises: list<array<string, mixed>>}
     */
    public static function direct(string $instruction, array $ops, \App\Domain\Generation\Blueprint\Blueprint $before, \App\Domain\Generation\Blueprint\Blueprint $after): array
    {
        $items = [];
        foreach (preg_split('/[。；;！!\n]+|，?另外|，?还有，?|，?再(?=把|给|加|新)/u', $instruction) ?: [] as $clause) {
            $clause = trim((string) preg_replace('/^[\s，,、]+|[\s，,、]+$/u', '', $clause));
            // 要的是平台做不到的能力（打电话、连电子秤…）：这一小句不进逐句结论（不许落成「做到了」），由 CapabilityGaps 写进「没做到的」并给替代办法
            if (array_intersect(CapabilityGaps::requested($clause, CapabilityGaps::names($after)), [CapabilityGaps::PHONE, CapabilityGaps::DEVICE, CapabilityGaps::SMS]) !== []) {
                continue;
            }
            if (mb_strlen($clause) >= 4 && preg_match('/^(?:先给我看(?:看)?方案|先出方案|谢谢|好的?)$/u', $clause) !== 1) {
                $items[] = ['title' => mb_substr($clause, 0, 60), 'detail' => ''];
            }
        }
        // E4：@ 了人却没设成审批人 / 抄送人的，照实说
        $people = \App\Domain\Composer\MentionWishes::unmet(\App\Domain\Composer\Mentions::currentSession(), $instruction, $after);
        if ($items === []) {
            return ['unmet' => $people, 'verdict' => [], 'unsure' => [], 'promises' => []];
        }
        try {
            // 复测 F17：这里的条目是客户自己的原话（要求），不是方案卡的说明——照原话拆，不按操作收窄
            $promises = PromiseCheck::extract($items, $ops, $before, false);
            $checked = PromiseCheck::verify($promises, $before, $after, ['stage' => 'final', 'said' => $instruction]);
        } catch (\Throwable) {
            return ['unmet' => $people, 'verdict' => [], 'unsure' => [], 'promises' => []];
        }
        // 每一小句只认拆出了承诺的；没拆出的不算（不制造「假失败」）
        $titles = array_values(array_unique(array_map(static fn (array $p): string => (string) ($p['item'] ?? ''), $checked)));
        $verdict = self::items(array_map(static fn (string $t): array => ['title' => $t], $titles), $checked);
        $unmet = $people;
        foreach ($verdict as $item => $v) {
            if ($v['status'] === self::UNMET && $v['why'] !== []) {
                $unmet[] = '您说的「'.$item.'」没做到：'.implode('；', $v['why']).'。';
            }
        }

        return [
            'unmet' => $unmet,
            'verdict' => array_map(static fn (array $v): array => ['status' => $v['status'], 'why' => $v['why']], $verdict),
            'unsure' => self::unsure($verdict, $checked),
            'promises' => array_map(static fn (array $c): array => array_intersect_key($c, array_flip(['item', 'kind', 'target_name', 'subjects', 'values', 'status', 'why'])), $checked),
        ];
    }

    /** head 的字对有多少出现在 text 里 */
    private static function overlap(string $head, string $text): float
    {
        $head = (string) preg_replace('/[^\x{4e00}-\x{9fa5}A-Za-z0-9]/u', '', $head);
        $text = (string) preg_replace('/[^\x{4e00}-\x{9fa5}A-Za-z0-9]/u', '', $text);
        $n = mb_strlen($head);
        if ($n < 2) {
            return 0.0;
        }
        $hit = 0;
        for ($i = 0; $i + 1 < $n; $i++) {
            $hit += str_contains($text, mb_substr($head, $i, 2)) ? 1 : 0;
        }

        return $hit / ($n - 1);
    }
}
