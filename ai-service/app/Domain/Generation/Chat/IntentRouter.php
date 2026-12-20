<?php

namespace App\Domain\Generation\Chat;

use App\Domain\Generation\GenerationRunner;
use App\Domain\Generation\Prompt\IntentPrompt;
use App\Domain\Generation\SessionService;
use App\Domain\Generation\Turn\TurnContext;
use App\Domain\Generation\Turn\TurnNarrator;
use App\Infrastructure\DeepSeek\ChatResult;
use App\Infrastructure\DeepSeek\DeepSeekClient;
use App\Infrastructure\Llm\ModelGateway;
use App\Infrastructure\DeepSeek\DeepSeekException;
use App\Infrastructure\DeepSeek\ThinkingSplitter;
use App\Models\AiGenSession;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 一句话进来，先分流：直接改、先出方案、回答问题、还是反问。
 *
 * 模型分类是主路；模型挂了或者答非所问时退到规则。用户多半只会说业务话（「只能选几个」「别让他们打字」
 * 「老板要先看」），所以规则先把业务说法认成「要改」，单个对象的改动一律走直接改 —— 修改那一步会先猜最可能的
 * 那一项、带着推荐改法确认，系统没发布前还能撤回。只有真正牵涉好几张单据的业务调整才出方案。
 * 指代不清时按「点选的 → 话里提到的 → 上一轮刚改的 → 意思最接近的」先猜一个再请他确认，不反问控件名、字段名。
 */
class IntentRouter
{
    /** 直接改动的配置话（懂行用户的说法）。「提前」不在这里：「提前一个月告诉我」是要提醒，不是挪位置 */
    private const EDIT_VERBS = [
        '必填', '选填', '非必填', '改成', '改为', '换成', '重命名', '改名', '叫做', '改叫',
        '删掉', '删除', '去掉', '移到', '放到', '挪到', '排到', '放前面', '放后面', '放最前',
        '隐藏', '显示', '加一个字段', '加个字段', '增加字段', '新增字段', '默认值', '小数', '单位',
    ];

    /**
     * 业务说法 → 要做的改动（方案 41 · 4.2 的 22 条）。认出任何一条就算「要改」。
     * 键是改动类型，写进 reason，日志里能看出是哪条认出来的。
     */
    public const BUSINESS_SAYINGS = [
        'choice' => '只能(从.{0,8})?选|让(他们|她们|人|员工|大家|店长|督导)?(去)?选(?!人)|(别|不要|不让|不能|不用)(让)?(他们|她们|人|员工|大家)?(自己)?(打字|手打|乱写|乱填|乱打|自己写|自己打|每次都打|打一遍)|从.{1,12}(里头|里面|里边|里|中)(去)?(选|挑)|固定(成|为)?(那|这)?几(种|个|样|类)|就(那|这)几(种|个|样|类)|(别|不要)那么多|就[一二两三四五六七八九十\\d]+(个|种)就(行|够|好)|的?跟.{1,8}的分开|老写错|五花八门|选好几个|能选多个|可以多选|拉一下',
        'required' => '必须|必需|一定要|非得|不(拍|传|填|上传).{0,3}(不让|不能|交不了|提交不了)|不让提交|要必填',
        'optional' => '可以不填|不用填|不填也行|不必填',
        'default' => '默认|谁(提|填|交|报)的就是谁|自动带(出)?|带出来',
        'long_text' => '太长了?(填|写)不(完|下)|写不下|填不下|(写|填)很多字|能多写',
        'auto' => '自动(算|计算|生成|编号|合计|加总|汇总|带)|自己算|算出来|别让人手填|老算错',
        'approval' => '批一下|要.{0,6}批|(老板|经理|主管|法务|财务|店长|领导|总经理|上级|一个人).{0,4}(批|审|点头|同意|签字|过目|看一眼|先看|看下|确认)|(先|也|再|还)要?.{0,4}(批|审批|审核|点头|签字|过目)|点头|过目|复查|复核',
        'flow' => '先.{1,8}(后|再|然后).{1,10}|打回|退回|升级给|分派|派给|派单|分给',
        'add_field' => '(也|还|再)?要(记|写|填|登记|拍照?|传|上传|打分|评分|签字|留)|要能(拍|传|写|记|打分|看到|看)|打(个)?分|评分|加(一?个|上|一项|一栏)|多(一?个|一项|一栏)|拍照|留(个)?(记录|底)|登记一下|记一下',
        'remind' => '提醒|告诉我|通知|标红|到期|过期|超时|没弄好就',
        'visibility' => '只(能)?看(到)?(自己|本|派给自己)|看不到|看不见|别让.{1,6}看|(能|可以)?看(到)?全部|看全部',
        'print' => '打(印|出来)',
        'rename' => '改叫|都叫|叫成',
        'move' => '放到.{1,10}(那一?块|里|下面|下边|前面|后面|最前|最后)|挪到|放(最)?前面|放(最)?后面|往前(放|挪|排)',
        'new_form' => '记.{1,8}的地方|(加|建|弄|做)一?(个|张).{0,8}(的地方|单|台账|登记)',
        'report' => '每(个)?月.{0,8}(看看|出|统计)|统计|出个数|汇总|排名|哪个.{0,6}最多|看看哪|对一下|还剩',
        'unique' => '不能(报|填|录|交)两次|重复的?要?提示|(反复|重复).{0,8}标出来|不能重复',
        'limit' => '最多[一二两三四五六七八九十\\d]+(张|个|项|次)|不能超过',
        'validate' => '不对的?不让|格式不对|填错了?不让',
        'simplify' => '没人写|太麻烦|太多了|精简|拆小|拆成|好几轮|马上记|快速记',
        'channel' => '扫码',
        'schedule' => '第二天|晚上报|早上再',
    ];

    /** 问平台能不能做某件事（扫码、短信、提醒、定时统计、按角色看数据、自动派单）：ChatService 按 CapabilityAnswer 直接答 */
    public const CAPABILITY_QUESTION = '在问平台能不能做';

    /** W2：问的是系统里的实际数据（「这个月哪个部门隐患最多」），见 DataQuestion */
    public const DATA_QUESTION = '在问系统里的实际数据';

    /** 平台有、但对话里还改不了的几类：照样走直接改，修改那一步要老实说做不到并指路，不能拿手填项冒充 */
    public const GAPS = ['remind', 'visibility', 'report', 'unique', 'validate', 'schedule', 'channel'];

    /** 真正的「大调整」：整块业务、整套系统、牵涉好几张单据。出现才出方案 */
    private const DESIGN_SIGNALS = [
        '模块', '板块', '体系', '一套', '管起来', '管理起来', '梳理', '完善',
        '我们企业', '我们公司', '我们厂', '我们这边', '实际情况', '不符合', '整套', '整个系统',
    ];

    /** 笼统的抱怨：方向有、对象没有。先猜一个最可能的改法，请他确认 */
    private const VAGUE = '不好用|难用|不对|不一样|不是这样|简单点|简单一点|简单些|看不懂|太乱|乱了|重新弄|重做|重来|别人家|同行|再改改|别扭|不方便|不顺手|好看|丑|不行';

    public function __construct(
        // 容器里由 LlmServiceProvider 的上下文绑定注入 ModelGateway；单元测试直接传假客户端
        private readonly DeepSeekClient|ModelGateway $client,
        private readonly SessionService $sessions,
    ) {}

    /**
     * @param  array{instruction: string, selection: array<string, mixed>, selection_text: string, columns_text: string, history_text: string}  $context
     */
    public function route(AiGenSession $session, array $context): Intent
    {
        $fallback = $this->byRules($context);

        // 规则已经很有把握的情况（选中了具体对象 + 短句小改）就别再花一次往返
        if ($fallback->confidence >= 0.9) {
            return $fallback;
        }

        if (! $this->client->isConfigured()) {
            return $fallback;
        }

        $prompt = new IntentPrompt;
        $messages = [
            ['role' => 'system', 'content' => $prompt->system()],
            ['role' => 'user', 'content' => $prompt->user($context)],
        ];
        $options = $prompt->options() + ['model' => $this->client->defaultModel()];
        unset($options['max_repair_rounds']);

        try {
            $result = $this->classify($messages, $options);

            $this->sessions->addUsage($session, $result->usage, $result->model);

            $json = GenerationRunner::withoutThinking($result->json());
        } catch (DeepSeekException|Throwable $e) {
            Log::warning('ai.chat.intent_fallback', ['session_id' => $session->id, 'error' => $e->getMessage()]);

            return $fallback;
        }

        $kind = (string) ($json['intent'] ?? '');

        if (! in_array($kind, Intent::ALL, true)) {
            return $fallback;
        }

        // 复测 F24（HK24 · H24-S2）：模型把「加一条规则：X 单批下来以后生成 Y 单」判成管 AI 规则库——说的是改系统，按规则兜底走修改
        if ($kind === Intent::RULE && self::changesSystem(trim((string) ($context['instruction'] ?? '')), $context)) {
            return $fallback;
        }

        $reply = trim((string) ($json['reply'] ?? ''));
        $confidence = max(0.0, min(1.0, (float) ($json['confidence'] ?? 0.7)));
        $reason = trim((string) ($json['reason'] ?? ''));

        if ($kind === Intent::CLARIFY && $fallback->is(Intent::QUICK_EDIT) && str_starts_with($fallback->reason, '业务说法')) {
            // 话里已经有明确的改法（「只能选」「必须拍」），只是没说哪一项：交给修改那一步先猜、带推荐改法确认，不在这里空问
            return new Intent(Intent::QUICK_EDIT, $confidence, $fallback->reason.'；对象由修改那一步先猜再确认', '', 'model');
        }

        if ($kind === Intent::CLARIFY && ($reply === '' || self::technicalAsk($reply))) {
            // 反问只问业务：不让他说「哪张表单、哪个字段、什么控件」，也不让他去右边点
            $reply = $this->guessReply($context);
        }

        return new Intent($kind, $confidence, $reason, $reply, 'model');
    }

    /**
     * 跑一次分类。对话在后台回合里时用流式：模型开头那句 thinking 一个字一个字
     * 推给浏览器，用户看得见「我在想什么」；没有回合（老向导 / sync）就一次拿回。
     *
     * @param  array<int, array{role: string, content: string}>  $messages
     * @param  array<string, mixed>  $options
     *
     * @throws DeepSeekException
     */
    private function classify(array $messages, array $options): ChatResult
    {
        $turn = TurnContext::current();

        if ($turn === null) {
            return $this->client->chatJson($messages, $options);
        }

        $splitter = new ThinkingSplitter(
            static fn (string $text) => $turn->thinkingDelta($text, 'intent', '判断意图'),
            static fn (string $text) => null,
        );

        try {
            $result = $this->client->stream(
                $messages,
                static fn (string $delta) => $splitter->push($delta),
                $options + ['json' => true, 'on_tick' => GenerationRunner::tickHandler($turn)],
            );
            $turn->hint(null);

            return $result;
        } finally {
            $splitter->finish();
            $turn->flush();
        }
    }

    /**
     * 规则兜底。公开出来是为了可测 —— 模型那条路在单测里不会真的跑。
     *
     * 顺序：规则 / 数据 / 记忆 → 口头的「行吧先这样」→ 真提问 → 整块业务调整（出方案）→ 业务说法或配置话（直接改）
     * → 笼统的抱怨或很短的话（先猜再确认）→ 其余交给模型，模型不在时出方案。
     *
     * @param  array{instruction: string, selection: array<string, mixed>}  $context
     */
    public function byRules(array $context): Intent
    {
        $text = trim((string) ($context['instruction'] ?? ''));
        $selection = is_array($context['selection'] ?? null) ? $context['selection'] : [];
        $kind = (string) ($selection['kind'] ?? '');
        $hasSelection = $kind !== '';
        $precise = in_array($kind, ['field', 'flow_node', 'flow_branch', 'print'], true);
        $length = mb_strlen($text);

        // 管规则、管数据、管记忆要先于「改系统结构」判断：「把张三的状态改成离职」里也有「改成」
        $action = $this->actionHint($text, $context);
        if ($action !== null) {
            return $action;
        }

        // 上一句是我们在问「撤回会丢这些，确定撤回吗」：他回「可以 / 确定 / 行」就撤，回「不要 / 算了」就不撤，都不交给模型重改
        if (self::askedToConfirmUndo($text, (string) ($context['history_text'] ?? ''))) {
            $answer = ChatService::answerToProposal($text);

            if ($answer['verdict'] === 'accept' && $answer['rest'] === '') {
                return new Intent(Intent::UNDO, 0.95, '确认撤回', '', 'rules');
            }
            if ($answer['verdict'] === 'reject') {
                return new Intent(Intent::ACK, 0.95, '不撤回了', '好的，不撤了，系统保持现在的样子。', 'rules');
            }
        }

        // 「撤回」「改回去」「改错了，恢复」：直接回到上一版，不用模型重写一遍
        if (self::wantsUndo($text)) {
            return new Intent(Intent::UNDO, 0.95, '要撤回最近一次改动', '', 'rules');
        }

        // 上一句是我们先猜、带着推荐改法问「可以吗」，他回「可以」「对，改吧」：就按那个推荐改，修改那一步从对话里读得到是哪个改法
        $guess = self::ourGuess($text, (string) ($context['history_text'] ?? ''));
        if ($guess !== null) {
            // 我们推荐的就是「先改回去」：同意了就直接撤回
            if (preg_match('/改回(去|原来)|撤回/u', $guess) === 1) {
                return new Intent(Intent::UNDO, 0.95, '同意先把上一步改回去', '', 'rules');
            }

            return new Intent(Intent::QUICK_EDIT, 0.9, '同意上一句推荐的改法', '', 'rules');
        }

        if (self::isAcknowledgement($text)) {
            return new Intent(Intent::ACK, 0.95, '只是表示认可，桌上没有要确认的东西', '好的，就先这样。还想改哪里，直接说就行。', 'rules');
        }

        // W2：「这个月哪个部门隐患最多」问的是数，不是改系统：规则答（引到 AI 问数），不调模型
        if (DataQuestion::detect($text)) {
            return new Intent(Intent::QUESTION, 0.9, self::DATA_QUESTION, '', 'rules');
        }

        // 「业主能不能扫个码就报修？超时没派的给我发个短信提醒」：问的是平台能力，照实回答，不出方案、不交给模型分类
        // （狠测 P10：被模型判成出方案，空操作驳回两轮后整轮失败，一个字都没答）。系统里已有的名字不算（「派单与完工」）
        if (CapabilityAnswer::isQuestion($text, array_map('strval', (array) ($context['known_names'] ?? [])))) {
            return new Intent(Intent::QUESTION, 0.92, self::CAPABILITY_QUESTION, '', 'rules');
        }

        if ($this->asksQuestion($text)) {
            return new Intent(Intent::QUESTION, 0.75, '句子是在提问', '', 'rules');
        }

        $hasDesignSignal = $this->containsAny($text, self::DESIGN_SIGNALS);
        $sayings = self::businessSayings($text);
        $hasEditVerb = $this->containsAny($text, self::EDIT_VERBS) || $sayings !== [];

        if ($hasDesignSignal) {
            return new Intent(Intent::PROPOSAL, 0.8, '整块业务调整，牵涉好几张单据', '', 'rules');
        }

        if ($precise && $hasEditVerb && $length <= 40) {
            return new Intent(Intent::QUICK_EDIT, 0.92, '选中了具体对象且是短句小改', '', 'rules');
        }

        if ($hasEditVerb) {
            $reason = $sayings !== [] ? '业务说法：'.implode('、', $sayings) : '带明确的改动动词';
            $gap = array_intersect($sayings, self::GAPS) !== [];
            $clauses = count(array_filter(preg_split('/[，,。；;！!]|还有|另外/u', $text) ?: [], static fn (string $c): bool => mb_strlen(trim($c)) >= 2));
            // 说到了具体哪一项、一句只说一件事、不是平台暂时做不到的：规则就有把握，不再多问一次模型
            // 「把张三的状态改成离职」这种句式也可能是在改某条记录，留给模型再看一眼
            $recordShaped = preg_match('/[把将].{1,30}?的.{1,20}?(改成|改为|换成|设成|设为|更新为|更新成|调成)/u', $text) === 1;
            $sure = ($precise || $this->mentionsKnownName($text, $context)) && $clauses <= 1 && ! $gap && ! $recordShaped && empty($context['published']);

            return new Intent(Intent::QUICK_EDIT, $sure ? 0.9 : ($hasSelection ? 0.8 : 0.75), $reason.($gap ? '（平台这一项对话里改不了，要如实说）' : ''), '', 'rules');
        }

        if ($precise && $length <= 40) {
            return new Intent(Intent::QUICK_EDIT, 0.7, '选中了具体对象', '', 'rules');
        }

        if (preg_match('/'.self::VAGUE.'/u', $text) === 1 || ($length <= 6 && ! $hasSelection)) {
            // 先猜再确认：带着推荐改法问一句业务话，模型在的话它看得到上下文，会猜得更准
            return new Intent(Intent::CLARIFY, 0.5, '话很笼统，先猜一个最可能的改法请他确认', $this->guessReply($context), 'rules');
        }

        return new Intent(Intent::PROPOSAL, 0.55, '范围不明，先出方案稳妥', '', 'rules');
    }

    /** @return list<string> 话里认出来的业务说法（改动类型） */
    public static function businessSayings(string $text): array
    {
        $out = [];

        foreach (self::BUSINESS_SAYINGS as $type => $pattern) {
            if (preg_match('/'.$pattern.'/u', $text) === 1) {
                $out[] = $type;
            }
        }

        return $out;
    }

    /** 最近一句 AI 话是在请他确认（「……可以吗？」「对吗？」），他这句话是点头 */
    public static function answersOurGuess(string $text, string $history): bool
    {
        return self::ourGuess($text, $history) !== null;
    }

    /**
     * 「撤回」「改回去」「退回上一步」「改错了，恢复」。说的是功能（「让他们能撤回」「撤回按钮」）或在问（「能撤回吗」）不算。
     */
    public static function wantsUndo(string $text): bool
    {
        $text = trim($text);

        if ($text === '' || mb_strlen($text) > 30) {
            return false;
        }
        if (preg_match('/(能|可以|可不可以|允许|让.{0,8}|不让.{0,8}|支持)(撤回|撤销|退回)|(撤回|撤销|退回)(功能|按钮|申请|权限|单子|审批|整改)|吗[？?]?\s*$/u', $text) === 1) {
            return false;
        }

        // 「撤错了」「刚才那个还原」「恢复回去」也走这里：刚撤回过时，ModifyService::undoLastChange 认出是要把撤回再恢复（复测 D4 · N6）
        return preg_match('/(撤回|撤销|撤错|改回去|改回来|改回原来|换回去|变回去|退回上一步|回到上一步|回到刚才|回到之前|恢复原样|恢复原来|恢复回去|恢复过来|还原)|(改错|弄错|改坏|弄坏|不对).{0,4}恢复|恢复[吧啊一下]*[。！!]?\s*$/u', $text) === 1;
    }

    /**
     * 我们上一条话是撤回前的确认（ModifyService::undoLastChange 的 needs_confirm，带「确定撤回」）。
     * 那条话有好几行，只有第一行带「AI：」，所以往回看到上一句用户的话为止。
     */
    public static function askedToConfirmUndo(string $text, string $history): bool
    {
        $reply = self::lastAiReply($text, $history);

        return $reply !== null && str_contains($reply, '确定撤回');
    }

    /**
     * 他这句话之前，AI 真正回给他的最后一条话（整条，多行也算一条）；上一条是用户自己说的就返回 null。
     *
     * 对话历史里 AI 一侧还混着状态行（「正在分析您的修改意见」「还需要您说得更具体一点」）和思考过程，
     * 本回合刚写的那条状态行还排在最后面（复测 R14：认不出上一句在问「撤回吗」，交给模型重改）。
     * 所以：先找到他这句话，只看它前面的；再跳过状态行。
     */
    public static function lastAiReply(string $text, string $history): ?string
    {
        $messages = self::messagesIn($history);
        $said = trim($text);

        // 控制器先把这句话记进了对话：从这句往前看，它后面的（本回合的状态行、思考）都不算
        for ($i = count($messages) - 1; $i >= 0; $i--) {
            if ($messages[$i]['role'] === 'user' && $messages[$i]['text'] === $said) {
                $messages = array_slice($messages, 0, $i);
                break;
            }
        }

        for ($i = count($messages) - 1; $i >= 0; $i--) {
            if ($messages[$i]['role'] === 'user') {
                return null;
            }
            if (! self::isStatusLine($messages[$i]['text'])) {
                return $messages[$i]['text'];
            }
        }

        return null;
    }

    /** @return list<array{role: string, text: string}> 「用户：」「AI：」开头算一条新消息，没前缀的行接在上一条后面 */
    private static function messagesIn(string $history): array
    {
        $messages = [];

        foreach (preg_split('/\n/u', $history) ?: [] as $line) {
            $line = trim($line);

            if ($line === '') {
                continue;
            }
            if (str_starts_with($line, '用户：') || str_starts_with($line, 'AI：')) {
                $messages[] = ['role' => str_starts_with($line, '用户：') ? 'user' : 'ai', 'text' => trim(mb_substr($line, 3))];

                continue;
            }
            if ($messages !== []) {
                $messages[count($messages) - 1]['text'] .= "\n".$line;
            }
        }

        return $messages;
    }

    /** 回合的状态行（TurnNarrator 里的固定说法和「已回答」这类收尾）不是 AI 对他说的话 */
    private static function isStatusLine(string $text): bool
    {
        static $known = null;

        if ($known === null) {
            $known = [];
            foreach ((new \ReflectionClass(TurnNarrator::class))->getConstants() as $value) {
                if (is_string($value) && $value !== '') {
                    $known[$value] = true;
                }
            }
            foreach (TurnNarrator::DONE_KINDS as $kind) {
                $known[TurnNarrator::chatDoneStatus($kind)] = true;
            }
            foreach (TurnNarrator::DONE_HINTS as $hint) {
                $known[TurnNarrator::chatDoneStatus('', $hint)] = true;
            }
        }

        return isset($known[trim($text)]) || preg_match('/^正在.{1,30}(…|\.\.\.)?$/u', trim($text)) === 1;
    }

    /** 他是在同意我们上一句的推荐改法时，返回我们那一句；否则 null */
    private static function ourGuess(string $text, string $history): ?string
    {
        if ($history === '' || ChatService::answerToProposal($text) !== ['verdict' => 'accept', 'rest' => '']) {
            return null;
        }
        $reply = self::lastAiReply($text, $history);

        return $reply !== null && preg_match('/(可以吗|对吗|行吗|好吗|要不要|是不是|改吗|撤回吗)[？?]?\s*$/u', $reply) === 1 ? $reply : null;
    }

    /** 「行吧先这样」「好的就这样」：桌上没方案时只是表个态 */
    public static function isAcknowledgement(string $text): bool
    {
        $said = preg_replace('/[\s\p{P}\p{S}]+/u', '', $text) ?? '';

        return preg_match('/^(行吧|好吧|好的?|行|嗯+|哦|ok|可以|那)*(先这样|就这样|先这么着|没问题了?|可以了|挺好的?|不错|差不多了|就这么办|就这么着)(吧|了|啦|呀|啊)*$/iu', $said) === 1;
    }

    /**
     * 是在问，不是在提要求。
     *
     * 「能不能让他们只能选」「可不可以自动算」句首像问句，其实是在提要求；
     * 「简历那个能直接传吗」「能一次导进去吗」句尾带「吗」，是在问能不能做。
     */
    private function asksQuestion(string $text): bool
    {
        $t = \App\Support\Text::rtrim($text, " \t。！!～~");
        $endsAsk = preg_match('/(吗|嘛|么)[？?]?$/u', $t) === 1;
        $asking = preg_match('/什么意思|是干嘛|干什么用|怎么用|为什么|是什么|在哪(里|儿)?|哪里看|怎么看|怎么弄|怎么设置|有几|有哪些|有没有|是不是|会不会|多少[钱个天人]?[？?]?$/u', $t) === 1;
        $request = preg_match('/能不能|可不可以|能否|可否|麻烦|帮我|请你?|给我/u', $t) === 1;

        if ($endsAsk) {
            // 「能把金额改成必填吗」「可以让他们只能选吗」是客气的要求；「简历那个能直接传吗」是在问能不能
            return ! ($this->containsAny($t, self::EDIT_VERBS) || array_diff(self::businessSayings($t), [...self::GAPS, 'simplify']) !== []);
        }
        if ($asking) {
            // 「每个月看看各部门花了多少」：看看、统计、要，是要一张统计，不是在问
            return ! ($request || preg_match('/看看|统计|要|让|出个|对一下/u', $t) === 1);
        }

        return preg_match('/[？?]$/u', $t) === 1 && ! $request && $this->containsAny($t, self::EDIT_VERBS) === false && self::businessSayings($t) === [];
    }

    /** 话里点到了系统里已有的单据名或填写项 */
    private function mentionsKnownName(string $text, array $context): bool
    {
        foreach ((array) ($context['known_names'] ?? []) as $name) {
            $name = trim((string) $name);
            if (mb_strlen($name) >= 2 && str_contains($text, $name)) {
                return true;
            }
        }

        return false;
    }

    /** 反问里带了技术词，或者让人去右边点 */
    public static function technicalAsk(string $reply): bool
    {
        return preg_match('/表单|字段|控件|右边|点一下|节点|审批流|下拉框|驾驶舱|数据隔离|说得具体|具体一点/u', $reply) === 1;
    }

    /**
     * 笼统的话：按「上一轮刚改的 → 正在看的单据里最可能的」先猜一个，带推荐改法，一句话请他确认。
     * 只用业务话，不提表单、字段、控件，也不让他去右边点。
     *
     * @param  array<string, mixed>  $context
     */
    public function guessReply(array $context): string
    {
        $text = trim((string) ($context['instruction'] ?? ''));
        $forms = self::formNames((string) ($context['columns_text'] ?? ''));
        $recent = self::recentChange((string) ($context['history_text'] ?? ''));
        $form = $forms[0] ?? '';
        $named = $form !== '' ? '「'.$form.'」' : '这几张单子';

        foreach ($forms as $f) {
            if (str_contains($text, $f)) {
                $named = '「'.$f.'」';
                break;
            }
        }

        return match (true) {
            $recent !== '' && preg_match('/不对|不一样|不是这样|不行|还是/u', $text) === 1 => '是刚才那一步（'.$recent.'）不对吧？我可以先把这一步撤回、回到改之前的样子，你再说想要什么样，我接着改。先改回去，可以吗？',
            preg_match('/看不懂/u', $text) === 1 => '我猜是名字太专业、员工不知道该填什么。我建议把'.$named.'里每一项换成大家平时的叫法，再加一句填写说明和例子。按这个改，可以吗？',
            preg_match('/好看|丑|乱/u', $text) === 1 => '我建议把'.$named.'的内容分成几块：基本信息、检查明细、处理结果，常填的放前面，不常填的收起来，手机上看着也清楚。这样改，可以吗？',
            preg_match('/别扭|手机/u', $text) === 1 => '我猜是手机上'.$named.'一页太长、要一直往下划。我建议把内容分成几块，不常填的收起来，能自动带的不用再填。这样改，可以吗？',
            preg_match('/重新|重做|重来/u', $text) === 1 => '是整套推倒重来，还是只把'.$named.'重新理一遍？我建议先只理'.$named.'：去掉用不上的项、按填写先后排好顺序。先这样，可以吗？',
            preg_match('/别人家|同行/u', $text) === 1 => '我按同行常见的做法把'.$named.'过一遍：补上常用的项、去掉用不上的、该审批的加上审批。按这个来，可以吗？',
            preg_match('/不好用|难用|简单|麻烦|不方便|不顺手/u', $text) === 1 => '我猜是'.$named.'要填的东西太多。我建议：不常用的项改成可以不填，日期和填表人自动带出来，再给每项加一句填写说明。先按这个改，可以吗？',
            count($forms) >= 2 => '你最想先改哪一块：「'.$forms[0].'」还是「'.$forms[1].'」？说一句想要的样子就行，比如「填的东西少一点」「要老板先看」。',
            default => '你是觉得哪里用着不顺？比如填起来太麻烦、审批太慢，还是看数据不方便？说一句，我先按最常见的做法改一版给你看。',
        };
    }

    /** @return list<string> 目录里的单据名（columns_text 里 form / flow_form 那几行） */
    private static function formNames(string $columns): array
    {
        preg_match_all('/^\s*-\s*(?:[^：\n]*：)?([^\[\n]+?)\s*\[(?:form|flow_form)\]/mu', $columns, $m);

        return array_values(array_unique(array_map('trim', $m[1] ?? [])));
    }

    /** 上一轮 AI 刚改过什么：取历史里最后一句 AI 话的前半句 */
    private static function recentChange(string $history): string
    {
        $last = '';

        foreach (preg_split('/\n/u', $history) ?: [] as $line) {
            if (str_starts_with($line, 'AI：') && preg_match('/「[^」]{1,20}」/u', $line) === 1 && ! self::isStatusLine(mb_substr($line, 3))) {
                $last = $line;
            }
        }
        if ($last === '') {
            return '';
        }
        $said = trim(mb_substr($last, 3));
        $said = preg_split('/[。！!；;]/u', $said)[0] ?? $said;

        return mb_strlen($said) > 40 ? mb_substr($said, 0, 40).'…' : $said;
    }

    /**
     * 按说法认「规则 / 数据 / 记忆」。说得很明白的（「记住……」「加一条规则」「清除演示数据」）直接定；
     * 像是在改数据的只给中等把握，交给模型再判一次。这几类都只出确认卡，认错了也不会动任何东西。
     *
     * @param  array<string, mixed>  $context  published: 系统是否已发布；known_names: 表单名和字段名
     */
    public function actionHint(string $text, array $context = []): ?Intent
    {
        if ($text === '' || $this->asksOnly($text)) {
            return null;
        }
        if (preg_match('/^(请|麻烦|帮我|你|给我|要|，|,|\s)*(记住|牢记|记下来)/u', $text) === 1
            || preg_match('/(忘掉|忘记|删掉|删除|清掉).{0,12}(记忆|记住的)/u', $text) === 1) {
            return new Intent(Intent::MEMORY, 0.95, '要记住或忘掉一条偏好', '', 'rules');
        }
        if (preg_match('/(演示|示例|模拟|测试|样例)(用的)?数据/u', $text) === 1
            && preg_match('/生成|造|填|加|灌|来一?批|弄|清|删|去掉/u', $text) === 1
            && preg_match('/字段|表单|栏目|模块|看板|报表/u', $text) !== 1) {
            return new Intent(Intent::DATA, 0.92, '要生成或清除演示数据', '', 'rules');
        }
        // 「审批规则」「编号规则」是系统设计的一部分，不是给 AI 定的生成规则
        $plain = preg_replace('/(编号|流水号?|校验|验证|审批|流程|计算|打分|评分|评级|提醒|通知|分配|派单|排班|考勤|结算|提成|计价|折扣|价格|业务|填写|权限|数据)规则/u', '', $text) ?? $text;
        // R2：「单据生成规则」「整改完自动生成复查单的规则」是系统里一张单生成另一张（改系统），也不是给 AI 定的生成规则
        $plain = preg_replace('/(单据|表单的?)生成规则/u', '', $plain) ?? $plain;
        if (preg_match('/自动(生成|出|建|开)[^，,。；;]{0,10}(单|单据|记录|台账)/u', $plain) === 1) {
            $plain = str_replace('规则', '', $plain);
        }
        // 复测 F24（HK24 · H24-S2）：「再加一条规则：X 单批下来以后生成一张 Y 单」说的是系统里一张单生成另一张（改系统），不是给 AI 定的规则
        if (self::changesSystem($text, $context)) {
            $plain = str_replace('规则', '', $plain);
        }
        if (str_contains($plain, '规则') && preg_match('/(生成规则|(加|新增|添加|增加|新建|定|设).{0,6}规则|(停用|启用|关掉|关闭|打开|删掉|删除|去掉|修改|改)[^，,。；;]{0,30}规则|规则[^，,。；;]{0,30}(停用|启用|关掉|关闭|打开|删掉|删除|去掉|改成|改为))/u', $plain) === 1) {
            return new Intent(Intent::RULE, 0.92, '要管生成规则', '', 'rules');
        }

        return ! empty($context['published']) && $this->looksLikeData($text, $context) ? new Intent(Intent::DATA, 0.7, '像是在改业务数据', '', 'rules') : null;
    }

    /**
     * 复测 F24（HK24 · H24-S2）：这句「规则」说的是改系统——话里有「生成 / 出 / 开 + 单据名」，或者点到了目录里的单据名——不是给 AI 定的规则。
     * 明说了是给 AI 的（「以后 AI 都要」「记住」「规则库」「以后生成系统 / 表单都…」）的仍进规则库。
     *
     * @param  array<string, mixed>  $context
     */
    public static function changesSystem(string $text, array $context = []): bool
    {
        if (preg_match('/规则库|企业(?:AI)?规则|AI规则|(?:以后|今后|往后|每次)[^，,。；;]{0,4}(?:AI|ai|你|您)[^，,。；;]{0,4}(?:都|一律|统一|要|得)|(?:以后|今后|往后|每次)(?:生成|建|做|搭)(?:系统|表单|单据)|记住|给AI|给ai/u', $text) === 1) {
            return false;
        }
        if (preg_match('/(?:生成|新建|创建|出|开|建|补|下推|转)(?:一张|一份|一条|一个|张|份|条|个)?[\x{4e00}-\x{9fa5}]{1,10}?(?:单|单据|(?<!报)(?<!统计)(?<!汇总)表(?!单)|记录|台账)(?![号码头据位])/u', $text) === 1
            && preg_match('/(?:生成|出|开|建)(?:一张|一份|张|份)?(?:表单|单据)(?:都|一律|统一|要|得)/u', $text) !== 1) {
            return true;
        }
        if (empty($context['published'])) {
            return false;
        }
        foreach ((array) ($context['known_names'] ?? []) as $name) {
            $name = trim((string) $name);
            if (mb_strlen($name) >= 3 && preg_match('/(?:单|单据|表|记录|台账|档案|清单)$/u', $name) === 1 && str_contains($text, $name)) {
                return true;
            }
        }

        return false;
    }

    /** 说的是某条记录的内容，而不是表单长什么样 */
    private function looksLikeData(string $text, array $context): bool
    {
        $structure = '/字段|选项|必填|选填|默认|小数|单位|类型|标题|名称|名字|控件|下拉|单选|多选|复选|隐藏|显示|位置|顺序|排序|宽度|格式|审批|流程|节点|分支|模板|看板|图表|报表|页面|栏目|模块|表单|目录|提示|颜色|样式|文本框|只读/u';

        if (preg_match('/[把将](.{1,30}?)的(.{1,20}?)(改成|改为|换成|设成|设为|更新为|更新成|调成|调整为)(.{1,40})$/u', $text, $m) === 1) {
            if (preg_match($structure, $m[2].$m[4]) === 1) {
                return false;
            }
            // 「把客户档案的电话改成手机号」：前面是表单或字段的名字，说的是改结构
            $target = trim($m[1]);
            foreach ((array) ($context['known_names'] ?? []) as $name) {
                $name = trim((string) $name);
                if ($name !== '' && ($name === $target || str_ends_with($target, $name))) {
                    return false;
                }
            }

            return true;
        }
        if (preg_match($structure, $text) === 1) {
            return false;
        }

        return preg_match('/(新增|添加|录入|登记|增加|加|录)(一|两|二|三|几|\d+)?\s*(条|笔)/u', $text) === 1
            || preg_match('/(删除|删掉|删了|去掉|清掉|清空|作废).{0,20}(记录|数据|那条|这条|那笔|这笔)/u', $text) === 1
            || preg_match('/(记录|数据).{0,10}(删除|删掉|删了|清空|全删)/u', $text) === 1
            // 「上礼拜那几张单子金额都填错了」：说的是已经录进去的单子，不是改系统
            || preg_match('/(那几张|这几张|那张|这张|那几笔|那笔|上礼拜|上周|昨天|前天|上个月).{0,12}(填错|写错|录错|搞错|弄错|错了)/u', $text) === 1;
    }

    /** 只是在问，没有让做事 */
    private function asksOnly(string $text): bool
    {
        return preg_match('/[？?]$/u', $text) === 1 && preg_match('/能不能|可以|可不可以|能否|帮我|请/u', $text) !== 1
            || preg_match('/(是什么|有哪些|怎么用|什么意思|是干嘛|为什么|在哪)/u', $text) === 1;
    }

    /** @param array<int, string> $needles */
    private function containsAny(string $text, array $needles): bool
    {
        foreach ($needles as $needle) {
            if (str_contains($text, $needle)) {
                return true;
            }
        }

        return false;
    }
}
