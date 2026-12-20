<?php

namespace App\Domain\Requirements;

/**
 * 从用户原话里抽「硬要求」（契约 30 · 第 3 节第 3 条）：哪个字段、用什么控件、选项从哪来、必填、默认值、几个选项。
 *
 * 用规则而不是模型来抽，是因为这份清单要拿来考核模型：考官和考生不能是同一个人，而且每次说话都多花一次模型调用不值。
 * 规则认不全的（说了「下拉」却听不出是哪个字段）标成 unbound，由 RequirementService 决定要不要请模型补一次。
 *
 * 一条要求：
 *   form      ?string  用户点名的表单
 *   field     string   字段名（用户的说法）；unbound 时为空串
 *   control   ?string  见 CONTROLS；null = 没说控件
 *   options   string[] 用户直接列出来的选项
 *   source    ?array   选项来自附件 {file, sheet, column}（都可能为 null）
 *   target    ?string  关联哪张表
 *   required  ?bool
 *   default   ?string  @now / @me / @dept 是动态默认值
 *   count     ?int     用户说的选项个数
 *   quote     string   原话（核对、展示用）
 */
final class RequirementParser
{
    /** 控件 → 说法。先长后短，先具体后笼统 */
    private const CONTROLS = [
        'multi_select' => '下拉多选框?|多选下拉框?|下拉复选框?|可以?多选的下拉框?|下拉框?[^，。；、]{0,4}(?:可以|可|能|支持)多选',
        'select' => '单选下拉框?|下拉单选框?|下拉(?:选择框|选项框|列表框|选择|选项|菜单|列表|框|选|式)?|选择框|选项框|'
            // 小白不说「下拉」，说的是「只能选」「别让他们打字」「固定那几种」（方案 41 · 4.2 第 1、2 条）
            .'只能(?:从.{0,8})?选|让(?:他们|她们|人|员工|大家)?(?:去)?选(?![人项择])|(?:别|不要|不让|不能)(?:让)?(?:他们|她们|人|员工|大家)?(?:自己)?(?:打字|手打|乱写|乱填|乱打|自己写|自己打|每次都打|打一遍)|固定(?:成|为)?(?:那|这)?几(?:种|个|样|类)|就(?:那|这)几(?:种|个|样|类)|(?:别|不要)那么多',
        'radio' => '单选(?:按钮|框|题|项|控件)?(?:组)?',
        'checkbox' => '复选框?|勾选框?|打勾|打钩',
        'multi' => '多选(?:按钮|框|题|项|控件)?|(?:能|可以)选(?:好几|多)个|选好几个',
        'date_range' => '(?:日期|时间)(?:范围|区间|段)|起止(?:日期|时间)',
        'datetime' => '日期时间|年月日时分|(?:精确)?到分钟?|时间(?:控件|选择器?|类型|格式)',
        'date' => '日期(?:控件|选择器?|类型|格式|框|选择框)|选择?日期|年月日|日历',
        'money' => '金额(?:控件|类型|格式|框)|货币|千分位|(?:保留)?两位小数|人民币',
        'percent' => '百分比|百分数|百分号',
        'number' => '数字(?:控件|类型|格式|框|输入框?)?|数值(?:类型|型)?|纯数字|整数',
        'image' => '(?:上传|传|拍)(?:图片|照片|相片|图)|(?:图片|照片)(?:上传|控件|类型)|拍照',
        'attachment' => '(?:上传|传|添加|挂)(?:附件|文件|扫描件|资料)|(?:附件|文件)(?:上传|控件|类型)',
        'member_multi' => '多选(?:人员|成员|员工)|选(?:择)?多个人员?',
        'member' => '(?:人员|成员|员工)(?:选择器?|控件|单选|类型)|选择?(?:人员|成员|员工)|(?<!候)选人|从?(?:通讯录|公司成员)(?:里|中)?选?',
        'department_multi' => '多选部门|选(?:择)?多个部门',
        'department' => '部门(?:选择器?|控件|单选|类型)|选择?部门|从?组织架构(?:里|中)?选?',
        'serial' => '流水号|自动编号|自动生成编号|自动生成',
        'textarea' => '多行(?:文本|输入)?框?|长文本|大段文字|太长了?(?:填|写)不(?:完|下)|(?:写|填)不下|(?:写|填)很多字|能多写',
        'text' => '单行文本框?|文本(?:输入)?框?|输入框|手动?输入?|手填|填空',
        'relation' => '关联(?:数据|选择)?|选择数据',
    ];

    /** 「改成 X」「X（Y）」这种语境里，光秃秃的名词也算控件；别处它们多半是字段名 */
    private const BARE = [
        '日期' => 'date', '时间' => 'datetime', '金额' => 'money', '附件' => 'attachment', '文件' => 'attachment', '图片' => 'image', '照片' => 'image',
        '人员' => 'member', '成员' => 'member', '员工' => 'member', '部门' => 'department', '数字' => 'number', '数量' => 'number', '文本' => 'text', '文字' => 'text', '多行' => 'textarea',
        '编号' => 'serial',
    ];

    private const BECOME = '(?:改成|改为|改|换成|换为|变成|变为|做成|做为|做|设置成|设置为|设成|设为|弄成|搞成|调整为|调整成|应该是|应当是|必须是|必须用|得用|要用|使用|采用|选用|用|是|为|走|按|要|需要|支持|可以|能|带|加上?)';

    private const HEDGE = '(?:也|还是|仍然?|都|全部|全|统一|一律|必须|应该|应当|得|最好|请|直接|给我|帮我|我?想|我?要|希望|明明|还|再|先|分别|只能|只|填写?|录入|这里|那里)*';

    private const SOURCE = '附件|上传的|上传了|传上来的|发(?:给)?(?:你|您)的|粘贴的|贴的|excel|xlsx|csv|这个表格?里|表格里|表格中|文件里|文件中|文档里|文档中|清单里|名单里|word|pdf|图片里|照片里';

    /** 不可能是字段名的词 */
    private const GENERIC = ['这个', '那个', '它', '这', '那', '选项', '字段', '内容', '数据', '附件', '表格', '表单', '系统', '控件', '类型', '一个', '个', '里面', '里', '这里', '那里', '其中', '全部', '所有', '输入', '值', '取值', '文件', '选择', '用户', '我', '你', '这些', '那些', '它们', '可以', '需要', '必须', '名称', '都', '要', '是', '用', '的', '有', '另外', '然后', '还有', '同时', '并且', '而且', '以及', '所以', '但是', '不要', '结果', '明明', '上面', '下面', '改', '做', '设', '请', '请把', '麻烦', '他们', '她们', '大家', '人', '员工们', '别人'];

    /** @var list<string> 已知的表单名（长的在前） */
    private array $forms;

    /** @var list<string> 已知的字段名 / 附件列名（长的在前） */
    private array $known;

    /** @var list<string> */
    private array $files;

    /**
     * @param  list<string>  $forms
     * @param  list<string>  $known
     * @param  list<string>  $files
     */
    public function __construct(array $forms = [], array $known = [], array $files = [])
    {
        $long = static function (array $names, int $min): array {
            $names = array_values(array_unique(array_filter(array_map(static fn ($n): string => self::normalize((string) $n), $names), static fn (string $n): bool => mb_strlen($n) >= $min)));
            usort($names, static fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));

            return $names;
        };

        $this->forms = $long($forms, 2);
        $this->known = $long($known, 2);
        $this->files = $long(array_map(AttachmentTables::base(...), $files), 2);
    }

    /**
     * @param  list<string>  $selected  用户在画布上选中的字段名（或上一句说到的字段）：他说「这个改成下拉」时指的就是它
     * @return array{items: list<array<string, mixed>>, unbound: list<array<string, mixed>>, by_table: bool, last: list<string>}
     */
    public function parse(string $text, array $selected = []): array
    {
        $text = self::stripPlanPrefix(self::normalize($text));
        $items = [];
        $unbound = [];
        // 同一段话里前后句共用的语境：刚说过的字段、刚说过的附件
        $last = array_map(static fn (string $f): array => ['form' => null, 'field' => self::normalize($f)], array_values(array_filter($selected, static fn (string $f): bool => trim($f) !== '')));
        $anySource = $this->source($text);

        foreach ($this->sentences($text) as $sentence) {
            if ($this->isQuestionOnly($sentence)) {
                continue;
            }

            $found = $this->labelled($sentence);
            $covered = $found !== [];

            if (! $covered) {
                [$found, $last, $loose] = $this->sentence($sentence, $last, $anySource);

                if ($loose) {
                    $unbound[] = $this->floating($sentence);
                }
            } else {
                $last = array_map(static fn (array $i): array => ['form' => $i['form'], 'field' => $i['field']], array_slice($found, -1));
            }
            // 复测 D4 · N4：「那就先手填吧」不能让「那就」当成下一句的语境
            $last = array_values(array_filter($last, static fn (array $l): bool => ! RequirementService::isFiller((string) ($l['field'] ?? ''))));

            foreach ($found as $item) {
                // 复测 D4 · N4：「那就先手填吧」→ 字段「那就」。口头语、虚词不当字段名
                if (RequirementService::isFiller((string) ($item['field'] ?? ''))) {
                    continue;
                }
                $items[] = $item;
            }
        }

        return [
            'items' => self::merge($items),
            'unbound' => $unbound,
            'by_table' => preg_match('/(?:参考|参照|按照?|照着?|根据|依据|仿照|依照)[^。；\n]{0,16}(?:表格?|附件|excel|xlsx|csv|台账|文件|截图|图片|单据)[^。；\n]{0,16}(?:建|做|搭|生成|来|设计|创建|出)/iu', $text) === 1,
            'last' => array_values(array_map(static fn (array $l): string => $l['field'], $last)),
        ];
    }

    /** 说了控件却听不出是哪个字段的那句话：控件和来源照样记下来，后面按附件列名去对 */
    private function floating(string $sentence): array
    {
        $item = self::blank('', $this->formIn($sentence), $sentence);

        foreach ($this->clauses($sentence) as $clause) {
            $control = $this->control($clause, false);
            $item['control'] ??= $control['key'] ?? null;
            $item['required'] ??= $this->required($clause);
            $item['options'] = $item['options'] !== [] ? $item['options'] : $this->optionList($clause, $control);
        }

        $item['source'] = $item['options'] === [] ? $this->source($sentence) : null;

        return $item;
    }

    /** 合并同一字段的多条要求：后说的算数，没提到的保留 */
    public static function merge(array $items): array
    {
        $out = [];

        foreach ($items as $item) {
            $key = null;

            foreach ($out as $k => $have) {
                $sameForm = $item['form'] === null || $have['form'] === null || Names::score((string) $item['form'], (string) $have['form']) >= 2;

                if ($sameForm && Names::score($item['field'], $have['field']) >= 2) {
                    $key = $k;

                    break;
                }
            }

            if ($key === null) {
                $out[] = $item;

                continue;
            }

            $merged = $out[$key];

            // 换了控件，老控件带的选项来源只在还是选项型时才留
            if ($item['control'] !== null && $item['control'] !== $merged['control'] && ! self::isChoice($item['control'])) {
                $merged['options'] = [];
                $merged['source'] = null;
                $merged['count'] = null;
            }
            // 新说了选项，就不再用老的来源（反过来也一样）
            if ($item['options'] !== []) {
                $merged['source'] = null;
            } elseif ($item['source'] !== null) {
                $merged['options'] = [];
            }

            foreach (['form', 'control', 'source', 'target', 'required', 'default', 'count'] as $k) {
                if ($item[$k] !== null) {
                    $merged[$k] = $item[$k];
                }
            }
            if ($item['options'] !== []) {
                // 「再加一个停用」是在原来的基础上加
                $merged['options'] = $item['append'] && $merged['options'] !== [] ? array_values(array_unique([...$merged['options'], ...$item['options']])) : $item['options'];
                $merged['append'] = $item['append'] && $merged['options'] !== [] ? $merged['append'] : $item['append'];
            }
            if (! str_contains($merged['quote'], $item['quote'])) {
                $merged['quote'] = mb_substr($merged['quote'].'；'.$item['quote'], 0, 300);
            }
            unset($out[$key]);
            $out[] = $merged;
            $out = array_values($out);
        }

        return array_values($out);
    }

    public static function isChoice(?string $control): bool
    {
        return in_array($control, ['select', 'multi_select', 'radio', 'checkbox', 'multi'], true);
    }

    /** @return array<string, mixed> */
    public static function blank(string $field, ?string $form, string $quote): array
    {
        return ['form' => $form, 'field' => $field, 'control' => null, 'options' => [], 'source' => null, 'target' => null, 'required' => null, 'default' => null, 'count' => null, 'append' => false, 'quote' => mb_substr(trim($quote), 0, 200), 'from' => 'rules'];
    }

    // ---------- 句子 ----------

    public static function normalize(string $text): string
    {
        $text = mb_check_encoding($text, 'UTF-8') ? $text : mb_scrub($text, 'UTF-8');
        // 全角字母数字转半角；引号、括号、冒号统一，后面的规则只认一种写法
        $text = mb_convert_kana($text, 'as', 'UTF-8');
        $text = strtr($text, ['“' => '「', '”' => '」', '『' => '「', '』' => '」', '【' => '「', '】' => '」', '《' => '「', '》' => '」', '‘' => '「', '’' => '」', '（' => '(', '）' => ')', '：' => ':', '，' => ',', '；' => ';', '？' => '?', '！' => '!', '｜' => '|', '／' => '/']);
        $open = false;

        $text = (string) preg_replace_callback('/"/', static function () use (&$open): string {
            $open = ! $open;

            return $open ? '「' : '」';
        }, $text);

        return trim((string) preg_replace('/[ \t\x{00A0}\x{3000}]+/u', ' ', $text));
    }

    /**
     * 原型单据页签里点「我还要改」时服务端在话前拼的「（说的是『整改单』）」（契约 43 · 5.2）：
     * 只是告诉模型说的是哪张单，不是要求，不能被当成字段「)负责人」解析。normalize 之后括号已是半角、书名号已是「」。
     */
    public static function stripPlanPrefix(string $text): string
    {
        // 拼在意见开头；意见常和原话连在一起（原话 + 换行 + 意见），所以每一行的开头都认
        return trim((string) preg_replace('/(^|\n)[ \t]*\(说的是「[^」\n]{1,64}」\)[ \t]*/u', '$1', $text));
    }

    /** @return list<string> */
    private function sentences(string $text): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/[。;\n!]+|\?(?=.)/u', $text) ?: []), static fn (string $s): bool => $s !== ''));
    }

    /** 「下拉是什么意思？」「能不能多选？」里，前者是提问，不是要求 */
    private function isQuestionOnly(string $s): bool
    {
        return preg_match('/(什么意思|怎么用|为什么|是不是|有没有|多少|哪些)/u', $s) === 1 && preg_match('/(改|换|做|加|设|要|把)/u', $s) !== 1;
    }

    /**
     * 「姓名(文本,必填)、部门(下拉)」「部门:下拉」这种清单式写法。
     *
     * @return list<array<string, mixed>>
     */
    private function labelled(string $s): array
    {
        $out = [];
        $form = $this->formIn($s);

        if (preg_match_all('/(?:^|[、,:\s]|包括|包含|字段有|有)([\x{4e00}-\x{9fa5}A-Za-z0-9「」]{1,14}?)\s*\(([^()]{1,60})\)/u', $s, $m, PREG_SET_ORDER) >= 1) {
            foreach ($m as $hit) {
                $item = $this->spec($hit[1], $hit[2], $form, $hit[0]);

                if ($item !== null) {
                    $out[] = $item;
                }
            }
        }

        if ($out === [] && preg_match_all('/(?:^|[、,\s]|\d[.、)])\s*([\x{4e00}-\x{9fa5}A-Za-z0-9「」]{1,14}?)\s*[:\-—]+\s*([^:]{1,80}?)(?=$|[、,]\s*[\x{4e00}-\x{9fa5}A-Za-z0-9「」]{1,14}\s*[:\-—])/u', $s, $m, PREG_SET_ORDER) >= 1) {
            foreach ($m as $hit) {
                if (preg_match('/(选项|默认|附件|表格|要求|说明|备注|注意|需求|字段|下拉|单选|多选)$/u', $hit[1]) === 1) {
                    continue;
                }
                $item = $this->spec($hit[1], $hit[2], $form, $hit[0]);

                if ($item !== null) {
                    $out[] = $item;
                }
            }
        }

        return $out;
    }

    /** 字段名 + 一小段说明（下拉,必填,默认在职） */
    private function spec(string $name, string $body, ?string $form, string $quote): ?array
    {
        $field = $this->cleanName($name)['field'];

        if ($field === '') {
            return null;
        }

        $item = self::blank($field, $form, Names::trim($quote, '、,:'));
        $control = $this->control($body, true);
        $item['control'] = $control['key'] ?? null;
        $this->decorate($item, $body, $control);

        return $item['control'] === null && $item['required'] === null && $item['default'] === null && $item['source'] === null ? null : $item;
    }

    /**
     * 一句普通的话。
     *
     * @param  list<array{form: ?string, field: string}>  $last
     * @return array{0: list<array<string, mixed>>, 1: list<array{form: ?string, field: string}>, 2: bool}
     */
    private function sentence(string $s, array $last, ?array $anySource): array
    {
        $items = [];
        $loose = false;
        $form = $this->formIn($s);
        $pending = null;

        // 一句话里说好几件事：「部门做成下拉,选项用附件里的,状态改成单选」
        foreach ($this->clauses($s) as $clause) {
            $control = $this->control($clause, false);
            $required = $this->required($clause);
            $default = $this->default($clause);

            // 「把部门下拉删掉」「下拉里去掉作废」是在减东西，不能理解成「要一个部门下拉」
            if ($required === null && $default === null && preg_match('/删掉|删除|删了|删去|去掉|移除|拿掉|砍掉|取消|不需要|不要了|不用了/u', $clause) === 1) {
                $last = [];

                continue;
            }

            $options = $this->optionList($clause, $control);
            $append = $options !== [] && preg_match('/(?:再|里面?|中)?(?:加上?|增加|添加|补充|新增|补上)(?:一?个|几个|上)?(?:选项)?(?:为|是|:)?\s*「?'.preg_quote($options[0], '/').'/u', $clause) === 1;
            $source = $this->source($clause);
            $target = $this->target($clause);
            $count = $this->count($clause);

            // 「改成附件上传」里的附件是控件，不是资料来源；光提到附件、没说要拿它的数据也不算
            if ($source !== null && (in_array($control['key'] ?? null, ['attachment', 'image'], true)
                || ($control === null && preg_match('/(选项|可选|取值|从|来自|用|取|读|放|填|导|按|在|数据|内容)/u', $clause) !== 1))) {
                $source = null;
            }

            if ($control === null && $required === null && $default === null && $options === [] && $target === null && $source === null) {
                // 只是提到一个字段（「现在说部门这个字段」）：记住它，下一句的「它」就有着落
                $mentioned = preg_match('/^(.{2,20}?)(?:的)?(?:选项|可选项|这个字段|字段|这一列|取值)/u', $clause, $m) === 1 ? $this->namesIn($m[1]) : [];
                $mentioned = $mentioned !== [] ? $mentioned : array_map(static fn (string $f): array => ['form' => null, 'field' => $f], $this->knownIn($clause));

                if ($mentioned !== [] && count($mentioned) <= 2) {
                    $last = array_map(static fn (array $n): array => ['form' => $n['form'] ?? $form, 'field' => $n['field']], $mentioned);
                }

                continue;
            }

            $named = $this->subjects($clause, $control, $required, $default, $options, $target, $source);
            $key = $control['key'] ?? null;
            $named = $this->byKind($named, $clause, $key, $required);

            if ($named === []) {
                // 没点名就是接着说上一个字段。换控件要有「改成 / 用 / 可以」这类话头，免得把「要能上传附件」安到部门头上
                $continues = $key === null || preg_match('/^(?:'.self::HEDGE.self::BECOME.'|这个|那个|它|控件|类型)/u', $clause) === 1 || mb_strlen($clause) <= mb_strlen($control['word']) + 3 || $source !== null || $options !== [];

                if ($key !== null && in_array($key, ['attachment', 'image'], true) && preg_match('/改|换|变|设/u', $clause) !== 1) {
                    $continues = false;
                }
                $named = $continues ? $last : [];
            }

            if ($named === []) {
                // 说了控件却听不出是哪个字段。「选项从附件来,放到部门的下拉里」这种后半句会补上，先记着来源
                $loose = $loose || self::isChoice($key) || ($key !== null && preg_match('/改|换/u', $clause) === 1) || ($source !== null && preg_match('/选项|可选|取值/u', $clause) === 1)
                    || ($required !== null && preg_match(self::KIND_WORDS, $clause) === 1);
                $pending = $source ?? $pending;

                continue;
            }

            $next = [];

            foreach ($named as $subject) {
                $item = self::blank($subject['field'], $subject['form'] ?? $form, $clause);
                $was = $subject['control'] ?? null;
                // 「做成下拉,可以多选」是下拉多选；「做成下拉,单选」还是下拉
                $item['control'] = match (true) {
                    $was === 'select' && in_array($key, ['multi', 'checkbox'], true) => 'multi_select',
                    in_array($was, ['select', 'multi_select'], true) && $key === 'radio' && preg_match('/改|换/u', $clause) !== 1 => 'select',
                    $key === 'multi' && $options === [] && $source === null && preg_match('/(人员|成员|员工|负责人|人)$/u', $subject['field']) === 1 => 'member_multi',
                    $key === 'multi' && $options === [] && $source === null && preg_match('/部门$/u', $subject['field']) === 1 => 'department_multi',
                    default => $key,
                };
                $item['options'] = $options;
                $item['append'] = $append;
                $item['source'] = $options === [] ? ($source ?? (self::isChoice($key) ? $pending : null)) : null;
                $item['target'] = $target;
                $item['required'] = $required;
                $item['default'] = $default;
                $item['count'] = $count;

                if ($target !== null && $item['control'] === null) {
                    $item['control'] = 'relation';
                }
                $items[] = $item;
                $next[] = ['form' => $item['form'], 'field' => $item['field'], 'control' => $item['control'] ?? $was];
            }

            if (self::isChoice($key)) {
                $pending = null;
            }
            $last = $next;
        }

        // 整句只在说选项来源、没点字段名，而附件列名里正好只有一个对得上：「做个下拉,选项用附件里的部门名称」
        if ($loose && $items === [] && ($anySource['column'] ?? null) !== null && ! ($anySource['weak'] && $this->known !== [])) {
            $item = self::blank(self::trimColumn($anySource['column']), $form, $s);
            $item['control'] = $this->control($s, false)['key'] ?? 'select';
            $item['source'] = $anySource;
            $item['required'] = $this->required($s);

            return [[$item], [['form' => $form, 'field' => $item['field']]], false];
        }

        return [$items, $last, $loose && $items === []];
    }

    /** 小白说的是「哪一类东西」而不是名字：「拍照那个」「附件」「单子」 */
    private const KIND_WORDS = '/拍照|拍|照片|图片|相片|附件|文件|扫描件|单子/u';

    /** 类别词 → 已知填写项里属于这一类的名字 */
    private const KINDS = [
        '/拍照|拍|照片|图片|相片/u' => '/照片|图片|相片|拍照/u',
        '/附件|文件|扫描件|单子/u' => '/附件|文件|扫描件|证明/u',
    ];

    /**
     * 「拍照那个要必须拍」「附件必须传」：没说名字，只说了是哪一类。已知填写项里这一类只有一个，就是它；
     * 有好几个时不替模型拍板，留给修改那一步按上下文先猜、再请用户确认。
     *
     * @param  list<array<string, mixed>>  $named
     * @return list<array<string, mixed>>
     */
    private function byKind(array $named, string $clause, ?string $key, ?bool $required): array
    {
        $generic = ['拍照', '拍', '照片', '图片', '相片', '附件', '文件', '单子', '扫描件'];
        $word = match (true) {
            count($named) === 1 && in_array($named[0]['field'], $generic, true) => $named[0]['field'],
            $named === [] && ($required !== null || in_array($key, ['image', 'attachment'], true)) => $clause,
            default => null,
        };

        if ($word === null || $this->known === []) {
            return $named;
        }

        foreach (self::KINDS as $said => $labels) {
            if (preg_match($said, $word) !== 1) {
                continue;
            }
            $hits = array_values(array_filter($this->known, static fn (string $l): bool => preg_match($labels, $l) === 1));

            if (count($hits) === 1) {
                return [['form' => $named[0]['form'] ?? null, 'field' => $hits[0]]];
            }

            return count($hits) > 1 ? [] : $named;
        }

        return $named;
    }

    /** @return list<string> 按逗号切，但「、」列举和括号里的不切 */
    private function clauses(string $s): array
    {
        $parts = preg_split('/,(?![^(]*\))|(?:然后|并且|而且|同时|另外|还有)(?=.{2,})/u', $s) ?: [$s];
        $out = [];

        foreach ($parts as $part) {
            $part = trim($part);

            if ($part === '') {
                continue;
            }
            // 「选项:高,中,低」被逗号切碎了：没有动词、很短的碎片并回去
            if ($out !== [] && mb_strlen($part) <= 8 && preg_match('/(选项|取值|分为|包括|下拉|单选|多选|有)[^,]*(?:[:为是有括]|、)/u', $out[count($out) - 1]) === 1
                && $this->control($part, false) === null && preg_match('/(必填|选填|默认|附件|改|换|做|加|删|要|用|不)/u', $part) !== 1) {
                $out[count($out) - 1] .= '、'.$part;

                continue;
            }
            $out[] = $part;
        }

        return $out;
    }

    // ---------- 各种说法 ----------

    /**
     * @param  bool  $bare  光名词算不算控件
     * @return array{key: string, at: int, word: string}|null  at 是字节位置
     */
    private function control(string $s, bool $bare): ?array
    {
        // 「不要文本框」「别做成输入框」「而不是文本」「结果做了个文本输入」说的是不想要的，先抹掉（等长空格，位置不变）
        $masked = (string) preg_replace_callback(
            '/(?:不要|不是|(?<![性类级区特个分识差告])别|而不是|不能|不应该|不该|不用|避免|从)(?:再|是|用|做成?|弄成|写成|改成|让.{0,3}人?|给我)?(?:一?个)?[^,、。]{0,3}?(?:单行文本框?|多行文本框?|文本(?:输入)?框?|输入框|手动?(?:输入?|填)|下拉框?|单选框?|多选框?|日期|数字)|(?:结果|却|居然|竟然|现在|目前|原来)(?:AI)?.{0,6}(?:做了|做成了?|是|变成了?|成了|给了|弄成了?)(?:一?个)?(?:普通)?(?:单行文本框?|文本(?:输入)?框?|输入框)/u',
            static fn (array $m): string => str_repeat(' ', strlen($m[0])),
            $s,
        );
        $best = null;

        foreach (self::CONTROLS as $key => $pattern) {
            if (preg_match_all('/(?:'.$pattern.')/u', $masked, $m, PREG_OFFSET_CAPTURE) < 1) {
                continue;
            }

            foreach ($m[0] as [$word, $at]) {
                // 「选择日期」「关联」之类也可能出现在字段名里（关联客户）。靠后、靠长的那个说法更可能是控件
                $end = $at + strlen($word);

                if ($best === null || ($at <= $best['at'] && $end > $best['at'] + strlen($best['word']))) {
                    $best = ['key' => $key, 'at' => $at, 'word' => $word];
                }
            }
        }

        // 更具体的优先：multi_select 已排在 select 前面，同一位置不会被短的覆盖
        if ($best === null || in_array($best['key'], ['relation', 'serial'], true)) {
            $wanted = preg_match('/'.self::BECOME.'(?:一?个|一下)?(日期|时间|金额|附件|文件|图片|照片|人员|成员|员工|部门|数字|文本|文字|多行)(?:控件|类型|格式|字段|的)?$/u', (string) preg_replace('/[ 吧呢啊呀了]+$/u', '', $masked), $m, PREG_OFFSET_CAPTURE) === 1
                ? ['key' => self::BARE[$m[1][0]], 'at' => $m[1][1], 'word' => $m[1][0]] : null;
            // 「加个日期」是加一个叫日期的字段，不是把什么改成日期
            if ($wanted !== null && preg_match('/(加|新增|增加|添加)上?(一?个|一下)?$/u', substr($masked, 0, $wanted['at'])) !== 1) {
                $best = $wanted;
            }
        }

        if ($best === null && $bare) {
            foreach (self::BARE as $word => $key) {
                $at = strpos($masked, $word);

                if ($at !== false) {
                    return ['key' => $key, 'at' => $at, 'word' => $word];
                }
            }
        }

        return $best;
    }

    private function required(string $s): ?bool
    {
        if (preg_match('/(不用|不需要|不是|不必|不要求|非|取消|去掉|(?<![性类级区])别|不|无需)\s*(?:设成|设为|是|要)?\s*(必填|必录|必须填)|选填|可不填|可以不填|可空|可以空|可以为空|允许为空/u', $s) === 1) {
            return false;
        }

        // 「必须拍」「附件必须传」「不拍交不了」也是必填（方案 41 · 4.2 第 7、10 条）
        return preg_match('/必填|必录|必须填|必须要填|必须得填|一定要填|一定得填|不能为空|不能空|不可为空|不能不填|不允许为空|(?:必须|必需|一定要|非得)(?:要|得)?(?:拍|传|上传|选|写|填)|不(?:拍|传|上传|填)(?:就)?(?:不让|不能|交不了|提交不了)/u', $s) === 1 ? true : null;
    }

    private function default(string $s): ?string
    {
        if (preg_match('/(不要|取消|去掉|没有|不用)默认/u', $s) === 1) {
            return null;
        }
        // 「谁提的就是谁」= 默认当前登录人
        if (preg_match('/谁(?:提|填|交|报|发起|申请)的就是谁/u', $s) === 1) {
            return '@me';
        }
        if (preg_match('/(?:默认|缺省|初始)(?:的?值)?(?:选中|选择|选|填写|填入|填|显示|带出|就是|设置为|设置成|设为|设成|是|为|成|用|取|:|=)*\s*「?([^「」,。;()]{1,30})/u', $s, $m) !== 1) {
            return null;
        }

        $v = trim((string) preg_replace('/(吧|就行|就好|即可|就可以了?|的)$/u', '', trim($m[1])));

        if ($v === '' || preg_match('/^(值|选项|下拉|单选|情况下|都|不)/u', $v) === 1) {
            return null;
        }

        return match (true) {
            preg_match('/^(今天|今日|当天|当日|当前(日期|时间)|现在|系统(日期|时间)|填表(日期|时间)|提交(日期|时间)|填写当天)/u', $v) === 1 => '@now',
            preg_match('/^(当前(用户|登录人|登录用户|操作人|人员|填表人|人)|登录人|本人|自己|我自己|填表人|提交人|发起人|填写人)/u', $v) === 1 => '@me',
            preg_match('/^((当前|所在|所属|自己的?|本人的?|本|我的?|登录人的?|填表人的?)(所在)?部门)/u', $v) === 1 => '@dept',
            default => $v,
        };
    }

    /**
     * 用户直接列出来的选项。
     *
     * @param  array{key: string, at: int, word: string}|null  $control
     * @return list<string>
     */
    private function optionList(string $s, ?array $control): array
    {
        $tail = null;

        if (preg_match('/(?:选项|可选项|可选值|取值|分类|状态|等级|类型|类别|级别)?(?:就?(?:有|是|为)|包括|包含|分别(?:是|为)|分为|分成|:|=)+\s*([^:]{2,200})$/u', $s, $m) === 1 && preg_match('/[、\/|]|和|或/u', $m[1]) === 1) {
            $tail = $m[1];
        } elseif (preg_match('/\(([^()]{2,200})\)/u', $s, $m) === 1 && preg_match('/[、\/|,]/u', $m[1]) === 1) {
            $tail = $m[1];
        } elseif ($control !== null && self::isChoice($control['key'])) {
            $after = (string) preg_replace('/^[ :,的]+/u', '', substr($s, $control['at'] + strlen($control['word'])));

            if (preg_match('/[、\/|]/u', $after) === 1) {
                $tail = $after;
            }
        }

        if ($tail === null) {
            return [];
        }
        // 「部门、岗位、班组都用下拉」里的顿号在列字段，不在列选项
        if (preg_match('/(下拉|单选|多选|复选|必填|选填|控件|附件|字段)/u', $tail) === 1) {
            $tail = (string) preg_replace('/(?:的)?(?:下拉框?|单选框?|多选框?|复选框?)(?:选项)?$/u', '', $tail);

            if (preg_match('/(下拉|单选|多选|复选|必填|选填|控件|附件|字段)/u', $tail) === 1) {
                return [];
            }
        }

        $tail = (string) preg_replace('/^.*?(?:选项|里面?|中)?(?:再)?(?:加上|增加|添加|补充|新增|补上|加)(?:一?个|几个|上)?(?:选项)?(?:为|是|:)?\s*(?=[^、]{1,20}、)/u', '', $tail);
        $tail = (string) preg_replace('/(?:这|共|一共|总共)?(?:\d+|[一二两三四五六七八九十几]+)(?:个|种|项|档|级)(?:选项|状态|类型|等级|类别)?$/u', '', Names::trim($tail, '「」'));
        $items = TableExtractor::splitList((string) preg_replace('/\s*(?:和|或者?|以及|还有)\s*/u', '、', $tail));

        // 一长串里有动词，是句子不是选项
        foreach ($items as $item) {
            if (preg_match('/(改成|做成|需要|可以|附件|系统|应该)/u', $item) === 1) {
                return [];
            }
        }

        return count($items) >= 2 && count($items) <= 60 ? $items : [];
    }

    /** @return array{file: ?string, sheet: ?string, column: ?string, weak: bool}|null */
    private function source(string $s): ?array
    {
        $file = null;

        foreach ($this->files as $name) {
            if (mb_stripos($s, $name) !== false && preg_match('/'.preg_quote($name, '/').'\s*(?:\.(?:xlsx?|csv|docx?|txt|md|pdf|png|jpe?g)|」?\s*(?:这个|那个|这份|那份|这张|那张)?(?:附件|表格|文件|excel|文档|图片|里|中))/iu', $s) === 1) {
                $file = $name;

                break;
            }
        }
        if ($file === null && preg_match('/([^\s「」,、。:()]{1,40})\.(?:xlsx?|csv|docx?|txt|md|pdf|png|jpe?g)/iu', $s, $m) === 1) {
            $file = (string) preg_replace('/^.*(?:附件|用|从|取|按|的|在|和)(?=.{2,})/u', '', $m[1]);
        }
        if ($file === null && preg_match('/'.self::SOURCE.'/iu', $s) !== 1) {
            return null;
        }

        $column = null;
        $sheet = null;
        // 在「附件」两个字之后找列名
        $at = preg_match('/'.self::SOURCE.'|\.(?:xlsx?|csv|docx?|txt)/iu', $s, $m, PREG_OFFSET_CAPTURE) === 1 ? $m[0][1] + strlen($m[0][0]) : 0;
        $m0 = $at > 0 ? $m[0][1] : 0;
        $weak = false;
        $rest = substr($s, $at);

        if (preg_match('/「([^「」]{1,30})」\s*(?:这|那)?(?:个|张)?(?:工作表|sheet|页签|表)/iu', $rest, $m) === 1) {
            $sheet = $m[1];
            $rest = str_replace($m[0], ' ', $rest);
        }
        preg_match_all('/「([^「」]{1,30})」/u', $rest, $quoted);
        $quoted = array_values(array_filter($quoted[1], static fn (string $q): bool => preg_match('/\.\w{2,4}$/', $q) !== 1 && Names::score($q, (string) $file) < 3));

        if ($quoted !== []) {
            $column = $quoted[0];
        } elseif (preg_match('/(?:的|里的?|中的?|里面的?|内的?)\s*([\x{4e00}-\x{9fa5}A-Za-z0-9]{1,14}?)\s*(?:这|那)?(?:一|1)?(?:列|栏|字段)/u', $rest, $m) === 1) {
            $column = $m[1];
        } else {
            foreach ($this->known as $name) {
                if (str_contains($rest, $name)) {
                    $column = $name;

                    break;
                }
            }
            if ($column === null && preg_match('/(?:里的?|中的?|里面的?|内的?|附件的?)\s*([\x{4e00}-\x{9fa5}A-Za-z0-9]{2,10}?)(?:数据|内容|清单|名单|列表|读取.*|取出来.*|放.*|做.*|作为.*|当.*|来.*|$)/u', $rest, $m) === 1) {
                $column = $m[1];
                $weak = true;
            }
            // 「城市数据在附件里」
            if ($column === null && $at > 0 && preg_match('/([\x{4e00}-\x{9fa5}A-Za-z0-9]{2,10}?)(?:的)?(?:数据|名单|清单|信息)(?:都|就|全)?(?:在|从|用|来自)(?:了|我|上传)*$/u', substr($s, 0, $m0), $m) === 1) {
                $column = self::stripLead($m[1]);
                $weak = true;
            }
        }

        $column = $column !== null ? self::trimColumn($column) : null;

        if ($column === '' || in_array($column, self::GENERIC, true) || preg_match('/^(一些|某些|这些|那些|所有|全部|对应|相关|有|读|取|放|做)/u', (string) $column) === 1) {
            $column = null;
        }

        // weak：列名是从语气里猜的，对不上附件时可以退回去按字段名找；用户点名的列对不上就老实说没有
        return ['file' => $file, 'sheet' => $sheet, 'column' => $column, 'weak' => $weak && $column !== null];
    }

    private static function trimColumn(string $column): string
    {
        return trim((string) preg_replace('/^(的|里|中|那|这|一些|所有|全部)+|(这|那|这一|那一|的|数据|内容)+$/u', '', trim($column)));
    }

    /** 关联哪张表：「从供应商档案里选」「关联客户表」 */
    private function target(string $s): ?string
    {
        if (preg_match('/'.self::SOURCE.'|通讯录|组织架构|下拉|单选|多选/iu', $s) === 1) {
            return null;
        }
        if (preg_match('/(?:关联|引用|链接)(?:到|上|着)?\s*「?([\x{4e00}-\x{9fa5}A-Za-z0-9]{2,14}?)」?(?:这|那)?(?:张|个)?(?:表单?|里的?.*|的数据|中的?.*)?$/u', $s, $m) === 1
            || preg_match('/(?:从|在)\s*「?([\x{4e00}-\x{9fa5}A-Za-z0-9]{2,14}?)」?(?:这|那)?(?:张|个)?(?:表单?)?(?:里面?|中)(?:直接)?(?:去)?(?:选|挑|带|取|引用)/u', $s, $m) === 1) {
            return in_array($m[1], self::GENERIC, true) ? null : $m[1];
        }

        return null;
    }

    private function count(string $s): ?int
    {
        if (preg_match('/(\d{1,3}|[一二两三四五六七八九十])\s*(?:个|种|项)(?:选项|状态|等级|类型|类别|分类)/u', $s, $m) !== 1) {
            return null;
        }
        $cn = ['一' => 1, '二' => 2, '两' => 2, '三' => 3, '四' => 4, '五' => 5, '六' => 6, '七' => 7, '八' => 8, '九' => 9, '十' => 10];
        $n = $cn[$m[1]] ?? (int) $m[1];

        return $n >= 2 ? $n : null;
    }

    // ---------- 说的是哪个字段 ----------

    /**
     * @param  array{key: string, at: int, word: string}|null  $control
     * @param  list<string>  $options
     * @return list<array{form: ?string, field: string}>
     */
    private function subjects(string $s, ?array $control, ?bool $required, ?string $default, array $options, ?string $target, ?array $source): array
    {
        $before = null;
        $after = '';

        // 「城市数据在附件里」「把附件里的数据读取后放进去」：在说来源，不在说字段。「部门的选项用附件里的」「部门从附件里取」才点了名
        if ($control === null && $source !== null && $required === null && $default === null) {
            return preg_match('/^(.{2,30}?)(?:的)?(?:选项|可选项|取值|(?:都|就)?(?:从|用|取自|来自|按|参考))/u', $s, $m) === 1
                && preg_match('/数据|内容|'.self::SOURCE.'/iu', $m[1]) !== 1 ? $this->namesIn($m[1]) : [];
        }

        if ($control !== null) {
            $before = substr($s, 0, $control['at']);
            $after = substr($s, $control['at'] + strlen($control['word']));
        } elseif ($required !== null && preg_match('/(不用|不需要|不是|不必|非|取消|去掉|无需|不)?\s*(必填|必录|必须|一定|不能|不可|不允许|选填|可不填|可以不填|可空|可以空|可以为空|允许为空)/u', $s, $m, PREG_OFFSET_CAPTURE) === 1) {
            $before = substr($s, 0, $m[0][1]);
        } elseif ($default !== null && preg_match('/默认|缺省|初始/u', $s, $m, PREG_OFFSET_CAPTURE) === 1) {
            $before = substr($s, 0, $m[0][1]);
        } elseif ($target !== null && preg_match('/关联|引用|链接|从|在/u', $s, $m, PREG_OFFSET_CAPTURE) === 1) {
            $before = substr($s, 0, $m[0][1]);
        } elseif (preg_match('/(?:的)?(?:选项|可选项|取值|分为|分成|包括|下拉|数据来源)/u', $s, $m, PREG_OFFSET_CAPTURE) === 1) {
            $before = substr($s, 0, $m[0][1]);
        }

        // 「选项用附件里的部门名称做下拉」：附件后面的是列名，不是字段名，别当成主语
        if ($before !== null && preg_match('/'.self::SOURCE.'/iu', $before, $m, PREG_OFFSET_CAPTURE) === 1) {
            $head = substr($before, 0, $m[0][1]);
            $fromHead = $this->namesIn($head);

            if ($fromHead !== []) {
                return $fromHead;
            }
            $before = '';
        }

        // 「加个下拉,叫所属部门」「下拉框「部门」」「下拉选择部门」
        if ($control !== null && preg_match('/^(?:字段)?(?:,)?(?:名字|名称)?(?:叫做?|名为|是|:|来|去)?\s*「([^「」]{1,20})」/u', $after, $m) === 1
            && preg_match('/(加|新增|增加|添加|做|建|弄|来|要|用)(?:一?个|上)?(?:单选|多选)?$/u', rtrim((string) $before)) === 1) {
            return [['form' => null, 'field' => $m[1]]];
        }

        $names = $before !== null ? $this->namesIn($before) : [];

        if ($names !== []) {
            return $names;
        }

        if ($control !== null && preg_match('/^(?:框|控件|字段)?(?:名字|名称)?(?:叫做?|名为|选择?|来选)\s*([\x{4e00}-\x{9fa5}A-Za-z0-9]{2,12})/u', $after, $m) === 1) {
            $name = $this->cleanName($m[1]);

            if ($name['field'] !== '') {
                return [$name];
            }
        }

        // 动词在控件前、名字在最后：「用下拉的方式选部门」
        foreach ($this->known as $label) {
            if (str_contains($after, $label) && preg_match('/'.self::SOURCE.'/iu', $after) !== 1 && ! in_array($label, $options, true)) {
                return [['form' => null, 'field' => $label]];
            }
        }

        return [];
    }

    /**
     * 控件说法前面那一截里的字段名（可能是并列的几个）。
     *
     * @return list<array{form: ?string, field: string}>
     */
    private function namesIn(string $before): array
    {
        $before = trim($before);

        if ($before === '') {
            return [];
        }

        // 引号里的就是名字；引着的是表单名时不算
        if (preg_match_all('/「([^「」]{1,20})」/u', $before, $m) >= 1) {
            $quoted = array_values(array_filter($m[1], fn (string $q): bool => ! in_array($q, $this->forms, true) && preg_match('/\.\w{2,4}$/', $q) !== 1));

            if ($quoted !== []) {
                $form = array_values(array_intersect($m[1], $this->forms))[0] ?? null;

                return array_map(static fn (string $q): array => ['form' => $form, 'field' => trim($q)], $quoted);
            }
        }

        // 「请假那个类型」「事由那个」「巡检的时候店名」：小白用「那个」指代，前面的才是名字
        $before = (string) preg_replace('/^.*?的时候/u', '', $before);
        $before = trim((string) preg_replace('/(那个|这个)(?=[\x{4e00}-\x{9fa5}]{0,6}$)/u', '', $before));

        if ($before === '') {
            return [];
        }

        // 「做成 5 个选项的」单选：先去掉数量
        $core = (string) preg_replace('/\s*(?:\d+|[一二两三四五六七八九十几]+)\s*(?:个|种|项)(?:选项|状态|等级|类型|分类)?(?:的)?\s*$/u', '', $before);
        $core = (string) preg_replace('/(?:这个|这一个|那个|这|那)?(?:字段|栏位|栏|这一项)?(?:的)?(?:控件|字段类型|输入方式|选择方式|填写方式)?'.self::HEDGE.self::BECOME.'?(?:一?个|一下|成)?(?:的)?\s*$/u', '', $core);
        $out = [];

        foreach (preg_split('/\s*(?:、|和|与|及|以及|还有|\/)\s*/u', $core) ?: [] as $piece) {
            $name = $this->cleanName($piece);

            if ($name['field'] !== '') {
                $out[] = $name;
            }
        }

        // 并列里第一个带了表单名，后面的跟着它
        $form = null;

        foreach ($out as $i => $n) {
            $form = $n['form'] ?? $form;
            $out[$i]['form'] = $form;
        }

        return $out;
    }

    /** @return array{form: ?string, field: string} */
    private function cleanName(string $raw): array
    {
        $form = null;
        $name = Names::trim($raw, '「」,、:.-—*');

        foreach ($this->forms as $f) {
            $at = mb_strpos($name, $f);

            if ($at !== false) {
                $rest = mb_substr($name, $at + mb_strlen($f));

                // 「客户档案里的等级」→ 表单 + 字段；「客户档案」本身不是字段
                if (preg_match('/^(?:表单?|单|这张表|这个表单?)?(?:里面?|中|上|内)?(?:的|加|新增|增加|添加|要|需要|有)*(.*)$/u', $rest, $m) === 1) {
                    $form = $f;
                    $name = $m[1];

                    break;
                }
            }
        }

        if ($form === null && preg_match('/^(?:.*?(?:把|将|在|给))?([\x{4e00}-\x{9fa5}A-Za-z0-9]{2,12}?(?:表单?|单|档案|台账|登记|记录|申请|清单|资料))(?:里面?|中|上|内)(?:的|加|新增|增加|添加|要|需要)*(.+)$/u', $name, $m) === 1) {
            $form = self::stripLead($m[1]);
            $name = $m[2];
        } elseif ($form === null && preg_match('/^(?:.*?(?:把|将|在|给))?([\x{4e00}-\x{9fa5}A-Za-z0-9]{2,12}?(?:表单?|单|档案|台账|登记表|申请单?))的(.+)$/u', $name, $m) === 1) {
            $form = self::stripLead($m[1]);
            $name = $m[2];
        }

        // 「设备台账加一个设备类型」
        if ($form === null && preg_match('/^(?:在|给)?([\x{4e00}-\x{9fa5}A-Za-z0-9]{2,10}?)(?:里面?|中|上|表)?(?:再|还要?)?(?:加|新增|增加|添加)上?(?:一?个|一列|一栏)(.{2,})$/u', $name, $m) === 1 && preg_match('/^(帮|请|我|麻|再|需|可|能|想)/u', $m[1]) !== 1) {
            $form = $m[1];
            $name = $m[2];
        }

        // 已知的字段名直接认；多个都包含时取最长的（$known 已按长度排好）
        foreach ($this->known as $label) {
            if ($name === $label || (str_ends_with($name, $label) && mb_strlen(self::stripLead($name)) <= mb_strlen($label) + 1)) {
                return ['form' => $form, 'field' => $label];
            }
        }

        $name = self::stripLead($name);
        $name = Names::trim((string) preg_replace('/(?:这个|那个|这|那)?(?:字段|栏位|那一栏|这一栏|一栏|那列|这列|这一项|一项)?(?:的)?$/u', '', $name), '「」,、:.');

        // 一个没有名词的半句话（「要求 AI 把我」）、控件名、泛指，都不是字段
        if ($name === '' || in_array($name, self::GENERIC, true) || mb_strlen($name) > 14 || preg_match('/^\d+$/', $name) === 1
            || preg_match('/把|我|你|\bAI\b|^要求|下拉|单选|多选|文本框|输入框|控件|读取|放到|一些|这些|那些|怎么|什么|如果|因为|所以|但是|结果(?:是|还)|^(?:以后|目前|现在|全都|都)/ui', $name) === 1) {
            return ['form' => $form, 'field' => ''];
        }

        return ['form' => $form, 'field' => $name];
    }

    /** 去掉句首的客套和动词：「帮我加一个部门」→「部门」 */
    private static function stripLead(string $s): string
    {
        $lead = '/^(?:我们?|你们?|请(?!假|购|示|款)|麻烦|帮忙?|给我|给(?!付|排)|想要?|希望|需要|应该|明明|就是|还要?(?!款)|再|先|也|另外|其中|然后|把|将|让(?!步)|对于?(?!接|账|方|象)|关于|里面|里(?!程)|中(?!心|标|文|介)|上(?!级|报|线|传|班|次|游|市|门|架)|表单里?|表里|系统里?|页面上?|这张表|这里|那里|最好|能不能|可不可以|可以|能(?!耗|源|力)|要(?!求|点)|放到|放进|填到|填进|到(?!货|期|岗|达|访|账|场|店)|加上?(?!班|工|急|价|油)|新增|增加|添加|新建|建(?!设|筑|议|档|立)|做(?!法)|弄|搞|放(?!置|款|行|假)|设置(?!项)|有(?!效)|用(?!途|户|料|量|印|章|车|工|电|水|餐)|一个|一列|一栏|一项|几个|两个|个(?!人|数|税)|的|所有|全部|每个|现在|字段|主表|子表|明细里)+/u';
        $out = trim((string) preg_replace($lead, '', trim($s)));

        // 整个被吃光说明它本来就是名字（例如「用途」→「途」、「上级」→「级」也算吃过头）
        return mb_strlen($out) >= 2 ? $out : trim($s);
    }

    /** @return list<string> */
    private function knownIn(string $s): array
    {
        $out = [];

        foreach ($this->known as $label) {
            if (str_contains($s, $label)) {
                $out[] = $label;
                $s = str_replace($label, ' ', $s);
            }
        }

        return $out;
    }

    private function formIn(string $s): ?string
    {
        // 「供应商从供应商档案里选」里的档案是被关联的表，不是字段所在的表
        $s = (string) preg_replace('/(?:从|关联到?|引用|取自|来自|链接到?)\s*「?[\x{4e00}-\x{9fa5}A-Za-z0-9]{2,16}/u', ' ', $s);

        foreach ($this->forms as $f) {
            if (str_contains($s, $f)) {
                return $f;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $item
     * @param  array{key: string, at: int, word: string}|null  $control
     */
    private function decorate(array &$item, string $body, ?array $control): void
    {
        $item['required'] = $this->required($body);
        $item['default'] = $this->default($body);
        $item['options'] = $this->optionList($body, $control);
        $item['source'] = $item['options'] === [] && ! in_array($item['control'], ['attachment', 'image'], true) ? $this->source($body) : null;
        $item['count'] = $this->count($body);
        $item['target'] = $this->target($body);

        if ($item['target'] !== null && $item['control'] === null) {
            $item['control'] = 'relation';
        }
    }
}
