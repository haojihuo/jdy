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
 *   strength  string   hard = 用户明确点了这个字段（引号、已有字段名、「加一个 X」、「X 改成下拉」这种紧挨着的说法、清单式写法、画布上选中的）；
 *                      soft = 只是关键词命中（「逐项打勾」「自动生成」），只能当弱提示，不进核对、不强改、不能对用户说成「您要求的」（复测 F5 · S1）
 *
 * parse() 另外返回 rules：「X 提交后自动生成 Y」这类生成规则意图的原话，这类句子不再抽字段要求。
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
        // 复测 F5 · S1：光秃秃的「自动生成」不是编号 ——「X 提交后自动生成 Y」是生成规则，以前被当成「要一个自动编号字段」
        'serial' => '流水号|自动编号|自动生成(?:的)?(?:编号|单号)|(?<=编号|单号|编号」|单号」)自动生成',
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

    /** @var list<string> 目录 / 蓝本里已知的整体名字（表单、分组、模块、看板…，长的在前）：最长匹配、当整体，不拆（复测 F6 · S1） */
    private array $entities;

    /** @var array<string, list<string>> 已存在字段的原名 → 它所在的表单名（复测 F8 · S1 白名单：能确定是哪张表） */
    private array $fieldForms = [];

    /** 老会话里当前选中的那张表（画布上圈中的表单 / 字段所在的表）：没点名表时就是它 */
    private ?string $focus = null;

    /**
     * @param  list<string>  $forms
     * @param  list<string>  $known
     * @param  list<string>  $files
     * @param  list<string>  $entities  分组名、模块名等（表单名会自动并进来）
     * @param  array<string, list<string>>  $fieldForms  已有字段名 → 所在表单名
     */
    public function __construct(array $forms = [], array $known = [], array $files = [], array $entities = [], array $fieldForms = [])
    {
        $long = static function (array $names, int $min): array {
            $names = array_values(array_unique(array_filter(array_map(static fn ($n): string => self::normalize((string) $n), $names), static fn (string $n): bool => mb_strlen($n) >= $min)));
            usort($names, static fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));

            return $names;
        };

        $this->forms = $long($forms, 2);
        $this->known = $long($known, 2);
        $this->files = $long(array_map(AttachmentTables::base(...), $files), 2);
        $this->entities = $long([...$forms, ...$entities], 2);

        foreach ($fieldForms as $label => $names) {
            $label = self::normalize((string) $label);

            if ($label !== '') {
                $this->fieldForms[$label] = array_values(array_unique(array_map(static fn ($n): string => self::normalize((string) $n), (array) $names)));
            }
        }
    }

    /** 老会话里当前选中的表（没有就 null）。返回自己，方便链式调用 */
    public function focus(?string $form): self
    {
        $form = $form !== null ? self::normalize($form) : null;
        $this->focus = $form !== null && $form !== '' ? $form : null;

        return $this;
    }

    /**
     * @param  list<string>  $selected  用户在画布上选中的字段名（或上一句说到的字段）：他说「这个改成下拉」时指的就是它
     * @return array{items: list<array<string, mixed>>, unbound: list<array<string, mixed>>, by_table: bool, last: list<string>}
     */
    public function parse(string $text, array $selected = []): array
    {
        $text = self::stripPlanPrefix(self::normalize($text));
        // 复测 F12（HK12）：「加一项：Lot No.」——英文名末尾的点是句号，不是名字的一部分（带着它整句认不出名字）
        $text = (string) preg_replace('/(?<=[A-Za-z])\.(?=\s*(?:$|[,。;，；!?！？\n]))/u', '', $text);
        $items = [];
        $unbound = [];
        // 同一段话里前后句共用的语境：刚说过的字段、刚说过的附件
        $last = array_map(static fn (string $f): array => ['form' => null, 'field' => self::normalize($f), 'sel' => true], array_values(array_filter($selected, static fn (string $f): bool => trim($f) !== '')));
        $anySource = $this->source($text);

        $rules = [];

        foreach ($this->sentences($text) as $sentence) {
            if ($this->isQuestionOnly($sentence)) {
                continue;
            }

            // 复测 F5 · S1：整句是「X 之后自动生成 Y」时不走清单式写法（「:」后面的不是字段说明）
            $found = self::ruleIntent($sentence) ? [] : $this->labelled($sentence);
            $covered = $found !== [];

            if (! $covered) {
                [$found, $last, $loose, $said] = $this->sentence($sentence, $last, $anySource);
                // 「报修与维修单审批通过后,生成一张保养执行记录的草稿」：逗号把意图拆开了，整句再认一次
                $rules = [...$rules, ...($said === [] && self::ruleIntent(str_replace(',', '', $sentence)) ? [$sentence] : $said)];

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
                $item['__s'] = $sentence;
                $items[] = $item;
            }
        }

        // 复测 F6 · S1：最后一道关。前面的规则只负责「找候选」，算不算硬要求在这里按句式统一判（见 gate()）
        [$hard, $soft] = $this->gate(self::merge($items));

        return [
            'items' => $hard,
            'hints' => $soft,
            'rules' => array_values(array_unique($rules)),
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
        // 没点字段名：只有给了选项或来源才算数，光一个「打勾」「下拉」是弱提示
        $item['strength'] = $item['options'] !== [] || $item['source'] !== null ? 'hard' : 'soft';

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
            if (($item['strength'] ?? 'hard') === 'hard') {
                $merged['strength'] = 'hard';
            }
            $merged['add'] = ($merged['add'] ?? false) || ($item['add'] ?? false);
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
        return ['form' => $form, 'field' => $field, 'control' => null, 'options' => [], 'source' => null, 'target' => null, 'required' => null, 'default' => null, 'count' => null, 'append' => false, 'add' => false, 'quote' => mb_substr(trim($quote), 0, 200), 'from' => 'rules', 'strength' => 'hard'];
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
                // 复测 F5 · S1：「想做一套设备点检和保养系统:每天开机前操作工按点检表逐项打勾…」不是「字段:说明」
                if (mb_strlen(trim($hit[2])) > 30 || ! self::plausibleField($this->cleanName($hit[1])['field'])) {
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

        if ($field === '' || ! self::plausibleField($field)) {
            return null;
        }

        $item = self::blank($field, $form, Names::trim($quote, '、,:'));
        $item['__lab'] = true;  // 清单式「字段名(说明)」「字段名:说明」本身就是点名
        $control = $this->control($body, true);
        $item['control'] = $control['key'] ?? null;
        $this->decorate($item, $body, $control);
        $item['strength'] = self::weakControl($control) && $item['options'] === [] && $item['source'] === null ? 'soft' : 'hard';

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
        $said = [];
        $ruled = false;
        // 复测 F7 · S1：整句是生成规则（「终检及批决定审批通过后，批结论是隔离或者退回的，自动生成…」）时，
        // 里面的「批结论是隔离或者退回的」是规则的条件，不是字段要求
        $ruleSentence = self::ruleIntent(str_replace(',', '', $s));
        $conditioned = false;   // 前面已经有一个条件从句：后面的「上传扫描件」说的是那种情况要传

        // 一句话里说好几件事：「部门做成下拉,选项用附件里的,状态改成单选」
        foreach ($this->clauses($s) as $clause) {
            // 复测 F5 · S1：「客诉与退回单提交后自动生成不合格与围堵单草稿」是生成规则，不是「要两个自动编号字段」。
            // 紧跟在后面的「带客户、物料…」是这条规则要带的内容，也不抽字段
            if (self::ruleIntent($clause)) {
                $said[] = $clause;
                $ruled = true;
                $last = [];

                continue;
            }
            if ($ruled && preg_match('/^(?:并|并且|同时|然后|再)?(?:把|将)?(?:带上?|带过去|带出|带到|复制|填上?)/u', $clause) === 1) {
                continue;
            }
            $ruled = false;
            $explicit = $this->explicitNames($clause);

            // 复测 F7 · S1：条件从句（「如果检验不合格」「偏差超标时」「批结论是隔离或者退回的」）和生成规则句里的条件，不产生字段
            $control = $this->control($clause, false);

            // 复测 F8 · S1：「返工次数字段」「水压读数字段」里的「数字」长在名字里，不是控件
            foreach ($control !== null ? $explicit : [] as $name) {
                for ($at = strpos($clause, $name); $at !== false; $at = strpos($clause, $name, $at + 1)) {
                    if ($control['at'] >= $at && $control['at'] < $at + strlen($name)) {
                        $control = null;

                        break 2;
                    }
                }
            }

            // 复测 F8 · S1：条件从句里引号引着的（「批结论」是隔离或者退回的）也是条件的主语，不是要加的字段
            if (self::conditionalClause($clause) || ($explicit === [] && $ruleSentence && $control === null)) {
                $last = [];
                $conditioned = true;

                continue;
            }
            $required = $this->required($clause);
            $default = $this->default($clause);

            // 「把部门下拉删掉」「下拉里去掉作废」是在减东西，不能理解成「要一个部门下拉」
            if ($required === null && $default === null && preg_match('/删掉|删除|删了|删去|去掉|移除|拿掉|砍掉|取消|不需要|不要了|不用了/u', $clause) === 1) {
                $last = [];

                continue;
            }

            $options = $this->optionList($clause, $control);
            $append = $options !== [] && preg_match('/(?:再|里面?|中)?(?:加上?|增加|添加|补充|新增|补上)(?:一?个|几个|上)?(?:选项)?(?:为|是|:)?\s*「?'.preg_quote($options[0], '/').'/u', $clause) === 1;
            // 复测 F14（HK14 · N1）：「选项要有 A 和 B」= 选项里要包含它们（已有的选项留着），不是整个换掉
            $append = $append || ($options !== [] && preg_match('/(?:选项|可选项)(?:里|中)?(?:要|得|需要|必须|还要)(?:有|包括|包含)/u', $clause) === 1);
            $source = $this->source($clause);
            $target = $this->target($clause);
            $count = $this->count($clause);

            // 「改成附件上传」里的附件是控件，不是资料来源；光提到附件、没说要拿它的数据也不算
            if ($source !== null && (in_array($control['key'] ?? null, ['attachment', 'image'], true)
                || ($control === null && preg_match('/(选项|可选|取值|从|来自|用|取|读|放|填|导|按|在|数据|内容)/u', $clause) !== 1))) {
                $source = null;
            }

            // 复测 F8 · S1：「加一个叫8D报告的附件」「加一个附件叫8D报告」「加个到货照片」：这里的附件 / 照片是控件，不是资料来源
            $kind = $explicit !== [] && $control === null ? self::namedKind($clause, $explicit) : null;

            if ($kind !== null) {
                $source = null;
            }

            if ($control === null && $required === null && $default === null && $options === [] && $target === null && $source === null && $explicit !== []) {
                // 复测 F7 · S1：「『复检结论』加到终检及批决定里」「加一个叫复核人的」：明确起了名、没说控件，也是硬要求（字段要有）
                $next = [];
                // 「客诉与退回单和不合格与围堵单都加一个「责任部门」」：几张表都要
                $forms = preg_match('/都|各|分别/u', $clause) === 1 ? $this->formsIn($clause) : [];
                // 系统里还没有这张表（或没有目录）时，按字面认「在 X 单里…」的表名
                $forms = count($forms) > 1 ? $forms : [$form ?? $this->cleanName($clause)['form']];

                foreach ($explicit as $name) {
                    foreach ($forms as $f) {
                        $item = self::blank($name, $f, $clause);
                        $item['add'] = self::adds($clause);
                        // 复测 F14（HK14 · N1）：一句点了几个名字（「一项「故障照片」和一项「停机时长（小时）」」），类型逐个推，不能一个照片带着全句都成图片
                        $item['control'] = count($explicit) > 1 ? self::namedKind($clause, [$name]) : $kind;
                        $items[] = $item;
                        $next[] = ['form' => $f, 'field' => $name, 'control' => null, 'strength' => 'hard', 'sel' => false];
                    }
                }
                $last = $next;

                continue;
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

            // 复测 F8 · S1：这一小句里有明确起的名字（「加一个叫COA编号的下拉」），主语就是它，不是碰巧长在表名里的已有字段
            if ($explicit !== []) {
                $keep = array_values(array_filter($named, static fn (array $n): bool => in_array($n['field'], $explicit, true)));
                $named = $keep !== [] ? $keep : array_map(fn (string $e): array => ['form' => $form ?? $this->cleanName($clause)['form'], 'field' => $e], $explicit);
            }
            $key = $control['key'] ?? null;
            $named = $this->byKind($named, $conditioned ? '如果,'.$clause : $clause, $key, $required);
            // 复测 F5 · S1：半句话当不了字段名（「退回单提交后」「一套设备点检和保养系统」）
            $named = array_values(array_filter($named, static fn (array $n): bool => self::plausibleField((string) $n['field'])));
            $strength = $named !== [] ? $this->strength($clause, $named, $control, $required, $default, $options, $source, $target) : null;

            if ($named === []) {
                // 没点名就是接着说上一个字段。换控件要有「改成 / 用 / 可以」这类话头，免得把「要能上传附件」安到部门头上
                $continues = $key === null || preg_match('/^(?:'.self::HEDGE.self::BECOME.'|这个|那个|它|控件|类型)/u', $clause) === 1 || mb_strlen($clause) <= mb_strlen($control['word']) + 3 || $source !== null || $options !== [];

                if ($key !== null && in_array($key, ['attachment', 'image'], true) && preg_match('/改|换|变|设/u', $clause) !== 1) {
                    $continues = false;
                }
                $named = array_map(static fn (array $n): array => $n + ['carried' => true], $continues ? $last : []);
                // 接着说上一个字段：上一个是点了名的（或画布上选中的）才算点名
                $strength = $named !== [] && ($named[0]['strength'] ?? 'hard') === 'hard' ? 'hard' : 'soft';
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
                $item['strength'] = $strength ?? 'soft';
                $item['__sel'] = (bool) ($subject['sel'] ?? false);
                $item['add'] = self::adds($clause);
                $item['__carried'] = (bool) ($subject['carried'] ?? false);

                if ($target !== null && $item['control'] === null) {
                    $item['control'] = 'relation';
                }
                $items[] = $item;
                $next[] = ['form' => $item['form'], 'field' => $item['field'], 'control' => $item['control'] ?? $was, 'strength' => $item['strength'], 'sel' => $item['__sel']];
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

            return [[$item], [['form' => $form, 'field' => $item['field']]], false, $said];
        }

        return [$items, $last, $loose && $items === [], $said];
    }

    // ---------- 复测 F5 · S1：硬要求只认用户点了名的 ----------

    /** 「X 提交后 / 审批通过后 / 勾了异常就自动生成 Y」：生成规则意图（CapabilityGaps 的「自动生成」说法 + 「…之后自动生成」） */
    public static function ruleIntent(string $s): bool
    {
        if (preg_match('/自动(?:生成|新建|创建|产生|开|出|转|下推)(?:一张|一个|张|个|一条|条|一份)?[^,。;]{0,14}?(?:单|(?<!报)表|记录|草稿|措施|任务|工单|计划)(?!号|码|编号|头)/u', $s) === 1) {
            return true;
        }

        // 复测 F17（HK17 · S-B1）：不带「自动」的说法——「质检不合格的，回头给开一张返工单」「验收不合格就开张退货单」
        if (\App\Domain\Generation\DocRules\RuleTrigger::says($s)) {
            return true;
        }

        // 复测 F7 · G4：「偏差关闭后自动生成一条纠正预防措施」——关闭 / 结案 / 归档也是触发时机
        return preg_match('/(?:提交|审批|批完|通过|走完|完成|完了|做完|办完|修完|改完|结束|确认|勾了|选了|发现|关闭|关单|结案|归档|闭环|处理完)[^,。;]{0,8}?(?:就|后|之后|以后|了|时)[^,。;]{0,4}?(?:自动)?(?:生成|新建|新开|创建|产生|转成?|下推)/u', $s) === 1;
    }

    /** 字段名像不像一个字段：半句话、系统名、「…之后」都不是 */
    public static function plausibleField(string $field): bool
    {
        $field = trim($field);

        if ($field === '') {
            return true;    // 没点名的另有处理
        }

        return mb_strlen($field) <= 12
            && preg_match('/系统|一套|整套|功能范围|这套|模块|如果|的时候|每天|每次|开机前|逐项|操作工按|(?:提交|审批|批完|通过|完成|结束|确认|生成|发现|修好|做完|填完)了?(?:之?后|以后|时|之前|前)$/u', $field) !== 1;
    }

    // ---------- 复测 F6 · S1：硬要求的最后一道关 ----------

    /** 状态 / 情形词：「不合格的拍照」「有问题的要拍照」说的是「哪种情况要拍」，不是一个叫「不合格」的字段 */
    private const CONDITION_WORDS = '/^(?:不合格|合格|有问题|问题|没问题|异常|有异常|不正常|正常|不良|坏的?|坏了|损坏|破损|超标|超期|过期|到期|快到期|快过期|有缺陷|缺陷|报废|返工|让步(?:接收|放行)?|拒收|退回|退货|客诉|投诉)(?:的|品|件|批)?$/u';

    /** 「X 的拍照 / 签字 / 附件」：属于 X 的一张照片、一份附件，不是把 X 改成什么控件 */
    private const BELONGS = '的(?:要|得|需要|必须)?(?:拍照|拍|照片|图片|相片|附件|文件|扫描件|签字|签名|手签|留证|存证)';

    /** 句首的客套、动词：「帮我」「再」「把」 */
    private const LEAD = '(?:帮我|帮忙|麻烦|请|我们?|我?想|我?要|需要|还要?|再|先|另外|然后|最后|也|把|将|给|放到|放进|填到|填进)*';

    /** 点名一个新字段的完整句式：「加一个（叫）X（的）字段 / 复选框…」「加个复选框叫 X」 */
    private const ADD = '(?:加|新增|增加|添加|补|补上|建|再加|多加|加上)(?:上)?(?:一个|一项|一列|一栏|一个新的|个|项|列|栏)';

    /**
     * 每条候选在这里定成 hard / soft / 丢掉。只有句式完整的明确点名才算 hard：
     *  - 「X」『X』“X”（normalize 后都是「」）、已有字段名、画布上选中的；
     *  - 「加一个（叫）X（的）字段 / 复选框 / 下拉…」「加个复选框叫 X」；
     *  - X 是这一小句的主语（句首，前面只能是客套、「把」、表单名 +「的 / 里的」、并列的别的字段名），
     *    紧跟着控件 / 必填 / 默认 / 选项 / 来源 / 关联这类说法，中间只隔虚词（「状态改成下拉」「严重度选项改成…」）。
     * 已知的表名、分组、模块名的碎片（「在不合格」「围堵单里」「客诉」）、状态词（「不合格」）、「X 的拍照」里的 X：整条丢掉，连弱提示都不给。
     *
     * @param  list<array<string, mixed>>  $items
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>}
     */
    private function gate(array $items): array
    {
        $hard = [];
        $soft = [];

        foreach ($items as $item) {
            $field = trim((string) ($item['field'] ?? ''));
            $said = (string) ($item['__s'] ?? $item['quote']);
            // 复测 F8 · S1（白名单）：画布上选中的 / 上一句说到的，只有它是系统里真有的字段原名（第 ④ 种）才算点名；
            // 上一句随口说到的「水压低于0.2MPa」不能借「它」「这个」混进来
            $sel = (bool) ($item['__sel'] ?? false) && in_array($field, $this->known, true);
            unset($item['__s'], $item['__sel'], $item['__carried'], $item['__lab']);
            $item['bind'] = false;

            if ($field === '') {
                continue;
            }

            // 复测 F13（HK13 轻微 11）：「入库单加一项「冷链温度」」切出的碎片「入库单加一」——以「加 / 加一 / 加个」收尾的是半截动作，不是名字，提示也不出
            if (! $sel && preg_match('/(?:加|添|补)(?:一|个|一个|一项|一栏|一列)$/u', $field) === 1) {
                continue;
            }
            // 复测 F15（HK15 · B-G1）：「得有一项「A」」「还要有一项「B」」「需要有个「C」」切出的碎片「得有一」「还要有一」——
            // 要有 / 得有 / 需要有 / 必须有 / 还要有 / 加上 + 一 / 个 / 一项 收尾的是半截话头，不是名字，提示也不出
            if (! $sel && preg_match('/^(?:.{0,6}?)(?:(?:要|得|需|需要|须|必须|还要|还得|也要|也得|应该|应当|最好)有|加上|添上|补上|增加|新增|添加)(?:一|个|一个|一项|一栏|一列|两项|几项)?$/u', $field) === 1) {
                continue;
            }

            // 复测 F11 · S1：「在职状态加一个选项「培训中」」是给已有的选择项加选项——选项值、「在职状态加一个选」这类碎片都不是字段
            if (! $sel && self::optionAdd($said, $field)) {
                continue;
            }

            // 复测 F11 · S1：「加一个 <修饰语>的<拍照 / 照片 / 附件 / 签字…>项」——修饰语（「机油不足」「漏油时」「刹车片磨损严重」）永远不作字段名，
            // 不进硬要求；整句当场景，名字交给模型按业务起。客户自己用引号起的名（加一栏「机油不足照片」）不算
            if (! $sel && self::modifiedMedia($field, $said)) {
                $soft[] = self::sceneHint($item, (string) $item['quote'], true);

                continue;
            }

            // 复测 F7 · S1：条件 / 判定片段（「偏差超标时」「检验不合格」「让步放行的批次」）永远不是字段名（第二道防线）
            if (! $sel && self::conditional($field)) {
                // 复测 F10 · S1：「加一个水压低于0.2MPa的拍照项」——门槛短语当不了名字；整句当场景，名字交给模型按业务起（「水压异常照片」）
                if ($item['control'] !== null || self::threshold($field)) {
                    $soft[] = self::threshold($field) ? self::sceneHint($item, (string) $item['quote'], true) : self::sceneHint($item, $field);
                }

                continue;
            }

            $verdict = $sel ? 'hard' : $this->naming($field, $said);

            if ($verdict === 'drop') {
                continue;
            }

            // 复测 F8 · S1（白名单）：硬要求必须同时有 ① 明确起的名字（四种起名方式之一）② 确定的表。缺一样就不是硬要求
            if ($verdict === 'hard') {
                $form = $this->tableFor($item, $field);

                if ($form !== null && ($item['strength'] ?? 'hard') === 'hard') {
                    $item['form'] = $form;
                    $hard[] = $item;

                    continue;
                }
                // 名字是客户明确起的，但说不清在哪张表（或只是「打勾」这种口头词）：带名字的弱提示，最多落到一张表
                $item['strength'] = 'soft';
                $item['named'] = true;
                $item['form'] = $form;
                $soft[] = $item;

                continue;
            }

            // 白名单之外：不产生字段名。最多留一条「原话 + 想要的控件」的场景提示，加不加、加在哪、叫什么由模型判断
            if ($item['control'] !== null) {
                $soft[] = self::sceneHint($item, (string) $item['quote'], true);
            }
        }

        return [$hard, $soft];
    }

    /**
     * 复测 F8 · S1（白名单第 ② 样）：这条要求落在哪张表。只认三种来源：
     *  句子里点名的表；老会话里当前选中的表；已存在字段所在的那一张表（只在一张表里有时）。都没有就是 null。
     */
    private function tableFor(array $item, string $field): ?string
    {
        $named = trim((string) ($item['form'] ?? ''));

        if ($named !== '') {
            // 「终检及批决定」被「及」拆成「批决定」：已知表名里包含它的就用完整的那个
            if (! in_array($named, $this->forms, true)) {
                $whole = array_values(array_filter($this->forms, static fn (string $f): bool => str_contains($f, $named)));

                return count($whole) === 1 ? $whole[0] : $named;
            }

            return $named;
        }

        $homes = $this->fieldForms[$field] ?? [];

        if ($this->focus !== null && ($homes === [] || in_array($this->focus, $homes, true))) {
            return $this->focus;
        }

        return count($homes) === 1 ? $homes[0] : null;
    }

    /**
     * 复测 F7 · S1（原则）：程序只能从客户「明确起名」的说法里得到字段名。明确起名只有四种：
     *  ① 引号「X」『X』"X"（normalize 后都是「」）；② 「加一个 / 加个 / 增加 / 新增（一个）叫 X 的…」；
     *  ③ 「X 字段 / X 这一项 / X 这一栏 / X 这一列」；④ 已存在字段的原名（画布上选中的同理）。
     * 其余一律 soft（弱提示，不进硬要求、不进修复环、不说「按你的要求」）；条件 / 判定片段在 gate() 里已先拦掉。
     *
     * @return 'hard'|'soft'|'drop'
     */
    public function naming(string $field, string $said, bool $labelled = false): string
    {
        if (self::conditional($field)) {
            return 'drop';
        }

        // 复测 F8 · S1：已有字段名只长在表名里（「故障类型清单里…」里的故障类型）不算说到了它
        $known = in_array($field, $this->known, true) && $this->outsideNames($field, $said);

        if (self::namedIn($field, $said) || $known) {
            // 已有字段名被当成别人的修饰语（「供应商及物料的资质证照」里的供应商）不算点它
            return $known && ! self::namedIn($field, $said) && $this->possessive($field, $said) ? 'soft' : 'hard';
        }
        if (in_array($field, $this->known, true)) {
            return 'drop';
        }

        // 不是字段名：已知整体名字的碎片、状态词、「X 的拍照」，连弱提示都不给
        $f = preg_quote($field, '/');
        $head = str_contains($field, '的') ? mb_substr($field, 0, (int) mb_strpos($field, '的')) : '';

        if ($this->fragment($field) || preg_match(self::CONDITION_WORDS, $field) === 1 || preg_match('/'.$f.self::BELONGS.'/u', $said) === 1
            || ($head !== '' && (preg_match(self::CONDITION_WORDS, $head) === 1 || $this->fragment($head)))) {
            return 'drop';
        }

        // 「客户的联系电话」这类带「的」的短语：没起名、又不是已有字段，只当弱提示
        if ($head !== '') {
            return 'soft';
        }

        // 复测 F8 · S1（白名单）：主语句式（「部门做成下拉」）、清单式「姓名(文本,必填)」、「水压低于0.2MPa要拍照」：
        // 客户没有用四种方式起名，一律不产生字段名（以前的 bind 档已删）
        return 'soft';
    }



    /**
     * 这句话是不是用 ①②③ 三种句式明确起了 X 这个名字（④ 已有字段名另判）。
     */
    public static function namedIn(string $field, string $said): bool
    {
        $f = preg_quote($field, '/');

        // 复测 F15（HK15 · B-G1）：「要有「A」「B」两项」——话里在列「几项」（没说选项 / 下拉），挨着的引号是几个字段名，不是一串选项
        if (str_contains($said, '「'.$field.'」') && self::itemListing($said) && preg_match('/(?:要|得|需|需要|须|必须|还要|还得|也要|应该)有|加/u', $said) === 1) {
            return true;
        }
        // ① 引号。引着的一串选项（「选项改成「致命」「严重」」）不算起名
        // 复测 F14（HK14 · N1）：「故障类型选项要有「机械」和「电气」」——「选项」后面引着的是选项值，用「和 / 或」连着也一样
        if (str_contains($said, '「'.$field.'」') && preg_match('/(?:选项|可选项|取值|分为|分成|包括|有|改成|:)[^,。;]{0,6}「'.$f.'」\s*[、「]|」\s*、?\s*「'.$f.'」|(?:选项|可选项|可选值|取值)[^,。;]{0,40}?「'.$f.'」/u', $said) !== 1) {
            return true;
        }
        // 复测 F14（HK14 · N1）：「X 选项要有「A」和「B」」「X 的选项包括「A」「B」」——X 是点了名的那一项（给它加选项，不是加字段 A、B）
        if (preg_match('/(?:^|[,。;:的里中把将给在])'.$f.'(?:的)?(?:选项|可选项|可选值)(?:里|中)?(?:要|得|需要|必须|还要)?(?:有|包括|包含|是|为|改成|改为|加上?|增加|添加)\s*「/u', $said) === 1) {
            return true;
        }
        // ② 「加一个 / 加个 / 增加 / 新增（一个）… 叫 X」「加一个叫 X 的…」
        if (preg_match('/'.self::ADD.'[^,。;]{0,10}?(?:叫做?|名为|名叫|名字叫|名字是|名称是|名称为|命名为)\s*'.$f.'(?![\x{4e00}-\x{9fa5}A-Za-z0-9])/u', $said) === 1
            || preg_match('/'.self::ADD.'[^,。;]{0,10}?(?:叫做?|名为|名叫|名字叫|名字是|名称是|名称为|命名为)\s*'.$f.'的/u', $said) === 1) {
            return true;
        }

        // 复测 F10：「加一项：超期原因」——冒号后面整段就是名字
        if (preg_match('/'.self::ADD.'\s*:\s*'.$f.'(?=$|[,。;!?(\s])/u', $said) === 1) {
            return true;
        }

        // 复测 F10：「加一个回访录音附件」——附件 / 扫描件是控件，前面整段是名字
        if (preg_match('/'.self::ADD.'(?:新的)?'.$f.'(?:附件|扫描件)(?=$|[,。;!?\s])/u', $said) === 1) {
            return true;
        }

        // ③' 「加一个 X（的）字段 / 单选 / 下拉 / 日期…」：X 紧跟在「加一个」后面，控件词顶替了「字段」二字
        if (preg_match('/'.self::ADD.'(?:新的)?'.$f.'(?:的)?(?:字段|填写项|项(?!目)|栏|列|'.self::controlWords().')/u', $said) === 1) {
            return true;
        }

        // ③'' 「加个到货照片」「加一个PPAP文件附件」：名字以照片 / 附件结尾（或后面紧跟着附件 / 照片），紧跟在「加一个」后面、在小句末尾
        if ((preg_match('/(?:照片|图片|相片|附件|扫描件)$/u', $field) === 1 && preg_match('/'.self::ADD.'(?:新的)?'.$f.'(?=$|[,。;!?\s])/u', $said) === 1)
            || (preg_match(self::DOC_NOUN, $field) === 1 && preg_match('/'.self::ADD.'(?:新的)?'.$f.'(?:附件|照片|图片|扫描件)(?=$|[,。;!?\s])/u', $said) === 1)) {
            return true;
        }

        // ③ 「X 字段 / X 这一项 / X 这一栏 / X 这一列 / X 这个字段」，X 前面是边界（句首、的、里、把、加一个…）
        // 「Serial No.字段」：英文缩写带的点不挡名字
        return preg_match('/(?:^|[,。;:的里中把将给在]|'.self::ADD.'|\s)'.$f.'\.?\s*(?:这个|这一)?(?:字段|项(?!目)|栏|列)(?![\x{4e00}-\x{9fa5}])|(?:^|[,。;:的里中把将给在]|'.self::ADD.'|\s)'.$f.'\.?\s*(?:这个|这一)?(?:字段)/u', $said) === 1;
    }

    /** 把句子里比它长、又包含它的表名 / 分组名盖掉以后，X 还出现不出现 */
    private function outsideNames(string $field, string $said): bool
    {
        foreach ($this->entities as $name) {
            if (mb_strlen($name) > mb_strlen($field) && str_contains($name, $field)) {
                $said = str_replace($name, '□', $said);
            }
        }

        return str_contains($said, $field);
    }

    /** 「供应商及物料的资质证照」「供应商的营业执照」：X 后面跟着「的 + 名词」，X 是修饰语 */
    private function possessive(string $field, string $said): bool
    {
        $f = preg_quote($field, '/');

        // 「批结论的选项」「状态的默认值」说的是这一项自己的属性，不是修饰语
        return preg_match('/'.$f.'(?:(?:、|和|与|及|以及|\/)[\x{4e00}-\x{9fa5}A-Za-z0-9]{1,12}?)*的(?!时候|选项|可选|取值|类型|控件|默认|名字|名称|说明|提示|格式|位置|顺序|标题|必填|选填|宽度|字数|长度|下拉|单选|多选)[\x{4e00}-\x{9fa5}]{2,}/u', $said) === 1;
    }

    /** 这一小句是不是在「加」东西（明确起名 + 加 = 字段必须有，没有就递回给模型） */
    private static function adds(string $clause): bool
    {
        // 复测 F14（HK14 · N1）：「要有一项「X」」「得有「A」和「B」两项」也是要这一项（不是选项）
        return preg_match('/'.self::ADD.'|加到|加进|加在|加上|放到|放进/u', $clause) === 1
            || (self::itemListing($clause) && preg_match('/(?:要|得|需要|必须|还要|还得|应该)有/u', $clause) === 1);
    }

    /**
     * 这一小句里用 ①②③ 明确起的名字（不管有没有说控件）。
     *
     * @return list<string>
     */
    private function explicitNames(string $clause): array
    {
        $out = [];
        $bare = [...array_keys(self::BARE), '图片', '照片', '附件', '签名', '签字', '下拉', '单选', '多选', '复选框', '文本', '日期', '这', '那'];
        $ok = function (string $name) use ($clause, $bare): bool {
            return $name !== '' && mb_strlen($name) <= 14 && ! in_array($name, $bare, true) && ! in_array($name, self::GENERIC, true)
                && ! in_array($name, $this->forms, true) && ! in_array($name, $this->entities, true) && preg_match('/\.\w{2,4}$/', $name) !== 1
                && ! self::conditional($name) && self::namedIn($name, $clause);
        };

        // ① 引号。附件里的表名 / 列名（「仓库信息」表的「仓库名」取）不是起名
        if (preg_match_all('/「([^「」]{1,20})」/u', $clause, $m) >= 1) {
            foreach ($m[1] as $q) {
                if (preg_match('/「'.preg_quote($q, '/').'」\s*(?:这一?列|那一?列|列|工作表|sheet|页签|表(?!单)|取|里的?数据)/iu', $clause) === 1) {
                    continue;
                }
                if ($ok(trim($q))) {
                    $out[] = trim($q);
                }
            }
        }
        // ② 加一个…叫 X（复测 F10：英文名中间的空格、点不截断——「叫Lot No的文本」是 Lot No，不是 Lot）
        if (preg_match_all('/'.self::ADD.'[^,。;]{0,10}?(?:叫做?|名为|名叫|名字叫|名字是|名称是|名称为|命名为)\s*('.self::NAME.'{1,12}?)(?=的|字段|$|[,。;:(]|\s(?![A-Za-z0-9]))/u', $clause, $m) >= 1) {
            foreach ($m[1] as $n) {
                if ($ok($n)) {
                    $out[] = $n;
                }
            }
        }
        // 复测 F10：「加一项：超期原因」
        // 复测 F12（HK12）：「加一项：Lot No.」末尾的点不进名字，也不挡住认名字
        if (preg_match_all('/'.self::ADD.'\s*:\s*('.self::NAME.'{1,14}?)\.?(?=$|[,。;!?(])/u', $clause, $m) >= 1) {
            foreach ($m[1] as $n) {
                $n = trim($n);
                if (! in_array($n, $out, true) && $ok($n)) {
                    $out[] = $n;
                }
            }
        }
        // ③'' 「加个到货照片」「加一个合格证附件」：控件词长在名字里，整串就是名字
        if (preg_match_all('/'.self::ADD.'(?:新的)?([\x{4e00}-\x{9fa5}A-Za-z0-9]{1,10}?)(照片|图片|相片|附件|扫描件)(?=$|[,。;!?\s])/u', $clause, $m, PREG_SET_ORDER) >= 1) {
            foreach ($m as $hit) {
                // 「加一个PPAP文件附件」叫 PPAP文件；「加个到货照片」叫 到货照片；
                // 复测 F10：「加一个回访录音附件」叫 回访录音（附件 / 扫描件是控件，不并进名字；照片类照旧整串）
                $n = preg_match(self::DOC_NOUN, $hit[1]) === 1 || (in_array($hit[2], ['附件', '扫描件'], true) && mb_strlen($hit[1]) >= 2) ? $hit[1] : $hit[1].$hit[2];
                $n = preg_match('/的|叫|名为|名叫/u', $n) === 1 ? '' : $this->cleanName($n)['field'];

                if ($n !== '' && ! in_array($n, $out, true) && $ok($n)) {
                    $out[] = $n;
                }
            }
        }
        // ③ X 字段 / X 这一项 / X 这一栏（复测 F10：「Serial No.字段」）
        if (preg_match_all('/('.self::NAME.'{2,16}?)\.?\s*(?:这个|这一)?(?:字段|项|栏|列)(?![\x{4e00}-\x{9fa5}])/u', $clause, $m) >= 1) {
            foreach ($m[1] as $raw) {
                $n = $this->cleanName($raw)['field'];

                if ($n !== '' && ! in_array($n, $out, true) && $ok($n)) {
                    $out[] = $n;
                }
            }
        }

        return array_values(array_unique($out));
    }

    /** 复测 F10：名字里的一个字——汉字、字母、数字，以及英文词之间的空格 / 点 / 连字符（Serial No、Lot No、A-1） */
    private const NAME = '(?:[\x{4e00}-\x{9fa5}A-Za-z0-9]|(?<=[A-Za-z0-9])[ .\-](?=[A-Za-z0-9]))';

    /** 本身就是文件 / 图的名字：后面再跟「附件」「照片」是控件，不并进名字 */
    private const DOC_NOUN = '/(?:文件|报告|证书|证明|附件|照片|图片|相片|图|扫描件|合同|发票|COA|PPAP)$/u';

    /** 名字后面 / 前面紧跟的类别词：「叫8D报告的附件」「附件叫8D报告」「到货照片」→ 附件 / 图片控件 */
    private static function namedKind(string $clause, array $names): ?string
    {
        foreach ($names as $name) {
            $n = preg_quote($name, '/');

            if (preg_match('/'.$n.'」?\s*(?:的|这个|这一?项)?\s*(附件|文件|扫描件|照片|图片|相片)(?:字段|控件|项|栏)?(?=$|[,。;!?\s])|(附件|文件|扫描件|照片|图片|相片)(?:字段)?\s*,?\s*(?:叫做?|名为|名叫)\s*「?'.$n.'/u', $clause, $m) === 1) {
                $word = ($m[1] ?? '') !== '' ? $m[1] : (string) ($m[2] ?? '');

                return in_array($word, ['照片', '图片', '相片'], true) ? 'image' : (in_array($word, ['附件', '文件', '扫描件'], true) ? 'attachment' : null);
            }
            if (preg_match('/(?:照片|图片|相片)$/u', $name) === 1) {
                return 'image';
            }
            if (preg_match('/(?:附件|扫描件)$/u', $name) === 1) {
                return 'attachment';
            }
        }

        // 复测 F14（HK14 · N1）：只点了名、没说控件——一句只点了一个名字时按名字推断（时长（小时）→ 数字）；多个名字的在 sentence() 里逐个推
        return count($names) === 1 ? self::kindByName((string) $names[0]) : null;
    }

    /** 整个小句就是一个条件：「如果检验不合格」「偏差超标时」「批结论是隔离或者退回的」 */
    private static function conditionalClause(string $clause): bool
    {
        $clause = trim($clause);

        return preg_match('/^(?:如果|若是?|假如|假若|一旦|凡是|只要|要是|万一|当(?!前|日|天|月|年|期|班))/u', $clause) === 1
            || preg_match('/(?:时|时候|之时|的话)$/u', $clause) === 1
            || preg_match('/(?:是|为|选了)[^,。;]{1,12}(?:或者?|还是)[^,。;]{1,12}的$/u', $clause) === 1
            || preg_match('/的(?:批次|单子|单据|那些|情况)$/u', $clause) === 1
            || (preg_match('/的$/u', $clause) === 1 && preg_match('/(?:'.self::VERDICT.')|(?:是|为)[^,。;]{1,10}的$/u', $clause) === 1);
    }

    /** 判定词：带着它的片段说的是「哪种情况」，不是一个字段 */
    private const VERDICT = '不合格|不达标|超标|超差|超限|超温|超期|超时|逾期|过期|快到期|快过期|拒收|退回|退货|隔离|异常|失准|偏离|偏高|偏低|报废|返工|返修|让步|不良|破损|损坏|崩缺|崩刃|有问题|没问题|有缺陷|不正常|不通过|未通过|没通过|不符合|驳回';

    /** 字段名常见的「名词尾巴」：带判定词但以它结尾的是正经名字（「不合格原因」「隔离区」「退回数量」） */
    private const NOUN_TAIL = '原因|说明|描述|情况|内容|明细|备注|意见|结论|结果|判定|类型|类别|分类|等级|级别|程度|状态|方式|措施|方案|编号|单号|号|日期|时间|时长|天数|小时数|次数|数量|数|重量|金额|费用|率|比例|照片|图片|相片|附件|文件|扫描件|证明|报告|记录|单|表|人|员|部门|区|库位|位置|标识|标签|项目|批次号|代码|依据|期限|范围';

    /**
     * 条件从句 / 判定片段（复测 F7 · S1）：「偏差超标时」「来料不合格时」「检验不合格」「让步放行的批次」
     * 「如果超差」「批结论是隔离或者退回的」——永远不能成为字段名。
     */
    public static function conditional(string $name): bool
    {
        $name = trim(Names::trim($name, '「」,、:.'));

        // 「是否超期」「有无异常」是正经的是非字段
        if ($name === '' || preg_match('/^(?:是否|有无|有没有)/u', $name) === 1) {
            return false;
        }
        // 复测 F10 · S1：门槛 / 阈值短语（「水压低于0.2MPa」「漏水面积大于1平方米的拍照」「温度超过40度」）是条件，不是名字；
        // 以名词尾巴结尾的照旧是名字（「超过3天原因」「低于标准原因」）
        if (self::threshold($name) && (preg_match('/(?:'.self::NOUN_TAIL.')$/u', $name) !== 1
            || (str_contains($name, '的') && self::threshold(mb_substr($name, 0, (int) mb_strrpos($name, '的')))))) {
            // 「水压低于0.2MPa的照片」：门槛 + 的 + 名词，名词前面那段还是条件
            return true;
        }
        // 「…时 / …的时候 / …的话 / …之后」
        if (preg_match('/(?:时|时候|之时|的话|之后|以后)$/u', $name) === 1 && preg_match('/(?:工时|计时|定时|实时|同时|准时|及时|临时|课时|学时|用时|耗时|历时|时长|小时)$/u', $name) !== 1) {
            return true;
        }
        // F8：「整改完」「维修好了」「检验完毕」「整改完成后」「到期前」：说的是什么时候，不是一项
        if (mb_strlen($name) >= 3 && (preg_match('/(?:完|好|完了|好了|完毕)$/u', $name) === 1 && preg_match('/(?:完好|良好|友好|爱好|喜好|偏好)$/u', $name) !== 1
            || preg_match('/(?:完|好|毕|成|束)(?:后|前)$|(?:之前|以前)$/u', $name) === 1)) {
            return true;
        }
        // 「如果 / 若 / 当 / 一旦 / 凡是 / 只要…」开头
        if (preg_match('/^(?:如果|若是?|假如|假若|一旦|凡是|只要|要是|万一|当(?!前|日|天|月|年|期|班|地|面|事))/u', $name) === 1) {
            return true;
        }
        // 「…的批次 / …的单子 / …的批 / …的那些」「是 A 或 B 的」
        if (preg_match('/的(?:批次|单子|单据|批|件|品|货|物料|产品|那些|那种|情况)?$/u', $name) === 1 || preg_match('/(?:是|为|选了)[^,。;]{1,12}(?:或者?|还是)[^,。;]{1,12}$/u', $name) === 1) {
            return true;
        }

        // 含判定词、又不以名词尾巴结尾：「检验不合格」「温湿度超标」「让步放行」
        return preg_match('/(?:'.self::VERDICT.')/u', $name) === 1 && preg_match('/(?:'.self::NOUN_TAIL.')$/u', $name) !== 1;
    }

    /** 「加一个选项「培训中」」「选项里加上培训中」「增加「培训中」这个选项」 */
    private const OPTION_ADD = '/(?:加|增加|添加|新增|多加|补|加上)(?:一个|个|上|一项|一些|几个)?(?:新的)?(?:选项|可选项|下拉选项|可选值)|(?:选项|可选项|下拉)(?:里|中|上|里面)?(?:再)?(?:加|增加|添加|新增|多|补)|[」”"](?:这个|这几个|这些|作为|当)?(?:选项|可选项)/u';

    /** 复测 F11 · S1：这句话在给已有的选择项加选项，这个「名字」是选项值或者切碎的片段 */
    public static function optionAdd(string $said, string $field): bool
    {
        if (preg_match(self::OPTION_ADD, $said) !== 1) {
            return false;
        }
        $quoted = preg_match_all('/[「『“"]([^」』”"]{1,20})[」』”"]/u', $said, $m) > 0 ? array_map('trim', $m[1]) : [];

        return in_array(trim($field), $quoted, true) || preg_match('/选项?$|加|增加|添加|选项/u', $field) === 1
            || preg_match('/(?:(?:加|增加|添加|新增|加上|补上)(?:一个|个)?(?:选项|可选项)|(?:选项|可选项)(?:里|中|里面)?(?:再)?(?:加|增加|添加|新增|加上|补上)(?:一个|个)?)[「『“"]?'.preg_quote(trim($field), '/').'/u', $said) === 1;
    }

    /** 复测 F11 · S1：「机油不足的拍照」「漏油时的拍照」「刹车片磨损严重的照片」：修饰语 + 的 + 拍照 / 照片 / 附件 / 签字…（客户没用引号起名） */
    public static function modifiedMedia(string $field, string $said): bool
    {
        $field = trim($field);
        $media = '(?:拍照|照片|图片|相片|附件|签字|签名|录音|视频|文件|扫描件|截图|影像|凭证)';
        // 复测 F12（HK12）：「加一个规格不清楚的拍照」（不带「项」）——控件词被切掉后名字成了「规格不清楚」，看原话里它后面紧跟「的拍照」
        if (preg_match('/^(.{2,}?)的'.$media.'(?:项|栏|一栏)?$/u', $field) !== 1
            // 「加一个叫8D报告的附件」「叫水压照片的图片」是起了名字，不算
            && (mb_strlen($field) < 2 || preg_match('/(?<!叫|叫做|名为|名叫|命名为|称为)'.preg_quote($field, '/').'的'.$media.'/u', $said) !== 1
                || preg_match('/(?:叫|叫做|名为|名叫|命名为|称为)\s*「?'.preg_quote($field, '/').'/u', $said) === 1)) {
            return false;
        }

        return preg_match('/[「『“"]'.preg_quote($field, '/').'[」』”"]/u', $said) !== 1;
    }

    /** 复测 F10 · S1：带比较词 + 数字的门槛（低于0.2MPa、大于1平方米、≥40、3天以上） */
    public static function threshold(string $name): bool
    {
        return preg_match('/(?:低于|高于|大于|小于|超过|超出|不足|少于|多于|不到|不满|达到|等于|≥|≤|>=|<=|>|<)\s*[-+]?[0-9.一二两三四五六七八九十百千万半]+|[0-9.]+\s*[^\s,。;]{0,4}(?:以上|以下|以内|之内|开外)/u', $name) === 1;
    }

    /** 条件片段 → 没有名字的弱提示（场景 + 想要的控件） */
    private static function sceneHint(array $item, string $fragment, bool $whole = false): array
    {
        // 复测 F8 · S1：白名单之外的整句只当场景（原话），不切出「名字」——切出来的碎片（「扭矩不够的要重新打并」）会被当名字用
        if ($whole) {
            $item['field'] = '';
            $item['scene'] = mb_substr(trim(Names::trim($fragment, ',、:;。')), 0, 40);
            $item['strength'] = 'soft';
            $item['form'] = $item['form'] !== null && str_contains((string) $item['quote'], (string) $item['form']) ? $item['form'] : null;

            return $item;
        }
        $scene = trim((string) preg_replace('/^(?:如果|若是?|假如|假若|一旦|凡是|只要|要是|万一|当)|(?:的时候|时候|之时|时|的话|之后|以后|之前|以前|了)$|的(?:批次|单子|单据|批|件|品|货|那些|那种|情况)?$/u', '', $fragment));
        $item['field'] = '';
        $item['scene'] = $scene !== '' ? $scene : $fragment;
        $item['strength'] = 'soft';
        $item['form'] = $item['form'] !== null && str_contains((string) $item['quote'], (string) $item['form']) ? $item['form'] : null;

        return $item;
    }

    /** 控件说法（正则片段） */
    private static function controlWords(): string
    {
        static $words = null;

        return $words ??= implode('|', [...array_values(self::CONTROLS), ...array_keys(self::BARE), '签字', '签名', '图片', '照片']);
    }

    /**
     * 已知整体名字被「与 / 和」拆开后的一截（「在不合格」「围堵单里」「客诉」「退回单」）。
     * 整个名字本身不算碎片：表单「供应商」和字段「供应商」同名很常见。
     */
    private function fragment(string $field): bool
    {
        $core = trim((string) preg_replace('/^(?:在|给|把|将|往|到|从)+|(?:里面?|中|上|内|的|这张|那张)+$/u', '', $field));

        if ($core === '') {
            return true;
        }

        foreach ($this->entities as $entity) {
            if (preg_match('/与|和|及|以及|还有|、|\//u', $entity) !== 1) {
                continue;
            }
            foreach (preg_split('/\s*(?:与|和|及|以及|还有|、|\/)\s*/u', $entity) ?: [] as $piece) {
                $piece = trim($piece);

                if ($piece !== '' && ($piece === $core || ($core !== $field && str_starts_with($entity, $core)))) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * 把已知的整体名字（长的先）换成占位符，拆完再换回来。
     *
     * @return array{0: string, 1: array<string, string>}
     */
    private function protect(string $text): array
    {
        $masks = [];
        $names = [...$this->entities, ...array_filter($this->known, static fn (string $k): bool => preg_match('/与|和|及|或|\//u', $k) === 1)];
        usort($names, static fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));

        foreach ($names as $name) {
            if (! preg_match('/与|和|及|以及|还有|、|\//u', $name) || ! str_contains($text, $name)) {
                continue;
            }
            $token = 'ⓔ'.count($masks).'ⓔ';
            $masks[$token] = $name;
            $text = str_replace($name, $token, $text);
        }

        return [$text, $masks];
    }

    /** 只凭一个口头词认出来的控件：「打勾」「打钩」不等于要一个复选框字段 */
    private static function weakControl(?array $control): bool
    {
        return $control !== null && $control['key'] === 'checkbox' && preg_match('/打勾|打钩/u', (string) $control['word']) === 1;
    }

    /**
     * 这一句点没点名：引号里的、已有的字段名、「加一个 X」「X 叫…」、给了选项 / 来源 / 关联表、
     * 或者字段名紧挨着控件 / 必填 / 默认这类说法（中间只有「要用」「改成」「都是」这种虚词）才算 hard。
     *
     * @param  list<array<string, mixed>>  $named
     */
    private function strength(string $clause, array $named, ?array $control, ?bool $required, ?string $default, array $options, ?array $source, ?string $target): string
    {
        $field = (string) $named[count($named) - 1]['field'];
        $explicit = str_contains($clause, '「'.$field.'」') || in_array($field, $this->known, true)
            || (str_contains($clause, $field) && preg_match('/(?:加|新增|增加|添加|补上?|新建|建)上?(?:一?个|一列|一栏|一项|几个)|字段|这一?栏|这一?列|填写项|叫做?|名为|名字是/u', $clause) === 1);

        if (self::weakControl($control)) {
            return $explicit || $options !== [] ? 'hard' : 'soft';
        }
        if ($explicit || $options !== [] || $source !== null || $target !== null) {
            return 'hard';
        }

        // 锚点：控件说法 / 必填 / 默认 在句子里的位置
        $anchors = [];

        if ($control !== null) {
            $anchors[] = $control['at'];
        }
        if (($required !== null || $default !== null) && preg_match('/必填|必录|必须|一定|不能为?空|不可为空|选填|可不填|可以不填|可空|可以为?空|允许为空|不用必填|不需要必填|不必|默认|缺省|初始|谁(?:提|填|交|报)/u', $clause, $m, PREG_OFFSET_CAPTURE) === 1) {
            $anchors[] = $m[0][1];
        }

        foreach ($anchors as $at) {
            $head = substr($clause, 0, $at);
            $end = strrpos($head, $field);

            if ($end === false) {
                continue;
            }
            $gap = substr($head, $end + strlen($field));

            // 「紧急程度做成 5 个选项的单选」：数量也算虚词
            $gap = (string) preg_replace('/\s*(?:\d+|[一二两三四五六七八九十几]+)\s*(?:个|种|项|档|级)(?:选项|状态|等级|类型|分类)?/u', '', $gap);

            if (mb_strlen($gap) <= 8 && preg_match('/^(?:\s|:|的|这个|那个|字段|控件|类型|'.self::HEDGE.'|'.self::BECOME.'|一?个|一下|成|上|能|只|可以|不用|不需要|不必|不要)*$/u', $gap) === 1) {
                return 'hard';
            }
        }

        return 'soft';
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
        // 复测 F7 · S1：「留样拒收的时候，上传扫描件」：说的是哪种情况要传，不是把已有的「附件」字段改成什么
        if ($named === [] && preg_match('/(?:'.self::VERDICT.')|时[,，]?|的时候|如果|若|一旦|的批次|的单子/u', $clause) === 1) {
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
        // 复测 F6 · S1：「编号按日期」「单号按年月」说的是编号规则，不是要一个日期字段
        $masked = (string) preg_replace_callback('/(?<=编号|单号|流水号|编码)(?:要|就|都)?(?:按|用|带|加上?|包含|含)(?:照)?(?:日期|年月日?|时间|年份|月份)/u', static fn (array $m): string => str_repeat(' ', strlen($m[0])), $masked);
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

        // 「加一个日期叫到货日期」「加一个叫复核人的人员字段」：光秃秃的类别词紧跟着起名，也是控件
        if ($best === null && preg_match('/(?:一?个|一项|一列)(?:新的)?(日期|时间|金额|附件|文件|图片|照片|人员|成员|部门|数字|文本|多行)(?:字段|控件|类型)?\s*,?\s*(?:叫做?|名为|名叫)/u', $masked, $m, PREG_OFFSET_CAPTURE) === 1
            || preg_match('/(?:叫做?|名为|名叫)[^,]{1,12}?的(日期|时间|金额|附件|文件|图片|照片|人员|成员|部门|数字|文本|多行)(?:字段|控件|类型|项)/u', $masked, $m, PREG_OFFSET_CAPTURE) === 1) {
            return ['key' => self::BARE[$m[1][0]], 'at' => $m[1][1], 'word' => $m[1][0]];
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
        // 「放行」「隔离」「退回」：挨着的几个引号也是在列选项
        $s = str_replace('」「', '」、「', $s);

        if (preg_match('/(?:选项|可选项|可选值|取值|分类|状态|等级|类型|类别|级别)?(?:就?(?:有|是|为)|包括|包含|分别(?:是|为)|分为|分成|:|=|(?<=选项)(?:改成|改为|换成|设为))+\s*([^:]{2,200})$/u', $s, $m) === 1 && preg_match('/[、\/|]|和|或/u', $m[1]) === 1) {
            $tail = $m[1];
        } elseif (preg_match('/\(([^()]{2,200})\)/u', $s, $m) === 1 && preg_match('/[、\/|,]/u', $m[1]) === 1
            // 复测 F14（HK14 · N1）：「预计用量（g/mL）」括号里是单位，不是选项
            && preg_match('/^\s*'.self::UNIT.'(?:\s*\/\s*'.self::UNIT.')+\s*$/iu', $m[1]) !== 1) {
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
        // 复测 F14（HK14 · N1）：「要有一项「故障照片」和一项「停机时长（小时）」」「要有「A」和「B」两项」在列字段，不在列选项。
        // 话里明说了「选项 / 下拉 / 单选 / 可选」时才可能是选项
        if (self::itemListing($s)) {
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
        $items = array_values(array_filter(array_map(static fn (string $i): string => Names::trim($i, '「」'), TableExtractor::splitList((string) preg_replace('/\s*(?:和|或者?|以及|还有)\s*/u', '、', $tail))), static fn (string $i): bool => $i !== ''));

        // 一长串里有动词，是句子不是选项
        foreach ($items as $item) {
            if (preg_match('/(改成|做成|需要|可以|附件|系统|应该)/u', $item) === 1) {
                return [];
            }
            // 复测 F14（HK14 · N1）：选项值绝不能是原话碎片（「一项「故障照片」「要有…」）
            if (self::fragmentOption($item)) {
                return [];
            }
        }

        return count($items) >= 2 && count($items) <= 60 ? $items : [];
    }

    /** 计量 / 金额 / 时间单位（括号里的单位不是选项） */
    public const UNIT = '(?:小时|分钟|分|秒|天|日|周|月|年|元|万元|千元|克|g|千克|公斤|kg|吨|t|斤|升|L|ml|mL|毫升|米|m|cm|mm|公里|km|个|件|次|台|箱|瓶|%|℃|度|MPa|kPa)';

    /** 选项值里带了原话碎片：引号、「一项 / 一个 / 要有 / 得有」这类话头 */
    public static function fragmentOption(string $value): bool
    {
        return preg_match('/[「」]|^(?:一|两|二|三|几)?(?:项|栏|列|个字段)|(?:一项|一栏|一列|一个字段|要有|得有|需要有|必须有|还要有|要加|再加|加一)/u', $value) === 1;
    }

    /**
     * 复测 F14（HK14 · N1）：这一小句在列「几项（字段）」——「要有一项「A」和一项「B」」「要有「A」和「B」两项」「加一项「A」和一项「B」」。
     * 话里说了选项 / 下拉 / 单选 / 多选 / 可选 / 取值的不算（那是在列选项）。
     */
    public static function itemListing(string $clause): bool
    {
        if (preg_match('/选项|可选|下拉|单选|多选|取值|分为|分成/u', $clause) === 1) {
            return false;
        }

        return preg_match('/(?:一|两|二|三|四|五|几|\d)?(?:项|栏|列|个字段)\s*「[^「」]{1,20}」/u', $clause) === 1
            || preg_match('/「[^「」]{1,20}」\s*(?:这|共|一共)?(?:两|二|三|四|五|几|\d+)(?:项|栏|列|个字段)/u', $clause) === 1;
    }

    /**
     * 复测 F14（HK14 · N1）：点名字段只给了名字、没说控件时，按名字推断类型。
     * 照片 / 图片 → 图片；附件 / 扫描件 → 附件；时长（小时）、费用（元）、数量、次数… → 数字。推不出就 null（交给模型）。
     */
    public static function kindByName(string $name, bool $broad = false): ?string
    {
        $name = trim($name);

        return match (true) {
            preg_match('/(?:照片|图片|相片|截图)$/u', $name) === 1 => 'image',
            preg_match('/(?:附件|扫描件)$/u', $name) === 1 => 'attachment',
            preg_match('/\(\s*'.self::UNIT.'(?:\s*\/\s*'.self::UNIT.')*\s*\)$/iu', $name) === 1 => 'number',
            preg_match('/(?:时长|天数)$/u', $name) === 1 => 'number',
            // 宽的一档只在核对时用（模型把「维修费用」做成了下拉这种）；解析原话时不按「次数 / 数量」推（「返工次数字段」由模型定）
            $broad && preg_match('/(?:次数|数量|件数|台数|工时|重量|金额|费用|单价|总价|合计)$/u', $name) === 1 => 'number',
            default => null,
        };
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
        // 复测 F10：「巡检结果为异常时漏水现场照片必填」——「…时」前面是条件，后面才是名字
        $before = (string) preg_replace('/^[^,。;]{2,24}?(?<![工计定实同准及临课学用耗历小])(?:时候|时)(?=[\x{4e00}-\x{9fa5}A-Za-z0-9「]{2,})/u', '', $before);
        $before = trim((string) preg_replace('/(那个|这个)(?=[\x{4e00}-\x{9fa5}]{0,6}$)/u', '', $before));

        if ($before === '') {
            return [];
        }

        // 「做成 5 个选项的」单选：先去掉数量
        $core = (string) preg_replace('/\s*(?:\d+|[一二两三四五六七八九十几]+)\s*(?:个|种|项)(?:选项|状态|等级|类型|分类)?(?:的)?\s*$/u', '', $before);
        $core = (string) preg_replace('/(?:这个|这一个|那个|这|那)?(?:字段|栏位|栏|这一项)?(?:的)?(?:控件|字段类型|输入方式|选择方式|填写方式)?'.self::HEDGE.self::BECOME.'?(?:一?个|一下|成)?(?:的)?\s*$/u', '', $core);
        $out = [];
        // 复测 F6 · S1：「不合格与围堵单」「客诉与退回单」「物料或产品」是一个整体，先按已知名字最长匹配盖住再按「与 / 和」拆
        [$core, $masks] = $this->protect($core);

        $pieces = preg_split('/\s*(?:、|和|与|及|以及|还有|\/)\s*/u', $core) ?: [];

        // 复测 F7 · S1：「供应商及物料的资质证照」「检验不合格和让步放行的批次」：最后一截带「的 + 名词」时，
        // 前面几截是它的修饰语，整串是一个说法，不能拆出「供应商」「检验不合格」当字段
        // 「送外与回厂对账单及批次档案的批次号」：前面几截都是表名，说的是每张表里的同一个字段
        if (count($pieces) > 1) {
            $last = $this->cleanName(strtr((string) end($pieces), $masks));
            $heads = array_map(static fn (string $p): string => trim(strtr($p, $masks)), array_slice($pieces, 0, -1));

            if ($last['form'] !== null && $last['field'] !== '' && array_diff($heads, $this->forms) === []) {
                return array_map(static fn (string $f): array => ['form' => $f, 'field' => $last['field']], [...$heads, $last['form']]);
            }
        }
        if (count($pieces) > 1 && preg_match('/的(?!时候)[\x{4e00}-\x{9fa5}]+$/u', (string) end($pieces)) === 1
            && array_filter(array_slice($pieces, 0, -1), static fn (string $p): bool => str_contains($p, '的')) === []) {
            $pieces = [$core];
        }

        foreach ($pieces as $piece) {
            $name = $this->cleanName(strtr($piece, $masks));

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
        // 复测 F6 · S1：表名拿掉以后剩下的「里加一个」「上」不是名字
        if (preg_match('/^[在里中上内加增添新建一个项列栏的再还要]+$/u', $name) === 1) {
            return ['form' => $form, 'field' => ''];
        }

        if ($name === '' || in_array($name, self::GENERIC, true) || mb_strlen($name) > 14 || preg_match('/^\d+$/', $name) === 1
            || preg_match('/把|我|你|\bAI\b|^要求|下拉|单选|多选|文本框|输入框|控件|读取|放到|一些|这些|那些|怎么|什么|如果|因为|所以|但是|结果(?:是|还)|^(?:以后|目前|现在|全都|都)/ui', $name) === 1) {
            return ['form' => $form, 'field' => ''];
        }

        return ['form' => $form, 'field' => $name];
    }

    /** 去掉句首的客套和动词：「帮我加一个部门」→「部门」 */
    private static function stripLead(string $s): string
    {
        $lead = '/^(?:叫做?(?!号)|名为|名叫|我们?|你们?|请(?!假|购|示|款)|麻烦|帮忙?|给我|给(?!付|排)|想要?|希望|需要|应该|明明|就是|还要?(?!款)|再|先|也|另外|其中|然后|把|将|让(?!步)|对于?(?!接|账|方|象)|关于|里面|里(?!程)|中(?!心|标|文|介)|上(?!级|报|线|传|班|次|游|市|门|架)|表单里?|表里|系统里?|页面上?|这张表|这里|那里|最好|能不能|可不可以|可以|能(?!耗|源|力)|要(?!求|点)|放到|放进|填到|填进|到(?!货|期|岗|达|访|账|场|店)|加上?(?!班|工|急|价|油)|新增|增加|添加|新建|建(?!设|筑|议|档|立)|做(?!法)|弄|搞|放(?!置|款|行|假)|设置(?!项)|有(?!效)|用(?!途|户|料|量|印|章|车|工|电|水|餐)|一个|一列|一栏|一项|几个|两个|个(?!人|数|税)|的|所有|全部|每个|现在|字段|主表|子表|明细里)+/u';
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

    /** @return list<string> 一句话里提到的所有表单（按出现先后，长名字优先、不重叠） */
    private function formsIn(string $s): array
    {
        $hits = [];

        foreach ($this->forms as $f) {
            $at = mb_strpos($s, $f);

            if ($at !== false) {
                $hits[$at] = $f;
                $s = str_replace($f, str_repeat('□', mb_strlen($f)), $s);
            }
        }
        ksort($hits);

        return array_values($hits);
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
