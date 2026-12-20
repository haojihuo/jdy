<?php

namespace App\Domain\Generation\Chat;

use App\Domain\Generation\GenerationRunner;
use App\Domain\Generation\Prompt\IntentPrompt;
use App\Domain\Generation\SessionService;
use App\Domain\Generation\Turn\TurnContext;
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
 * 模型分类是主路；模型挂了或者答非所问时退到规则。规则故意写得保守 ——
 * 它只负责在「明显是小改动」时放行，其余一律送去出方案。宁可多让用户点一次同意，
 * 也不替他瞎猜着改系统。
 */
class IntentRouter
{
    /** 直接改动的动词。句子短、带这些词、还选中了对象，大概率是精确小改 */
    private const EDIT_VERBS = [
        '必填', '选填', '非必填', '改成', '改为', '换成', '重命名', '改名', '叫做',
        '删掉', '删除', '去掉', '移到', '放到', '挪到', '排到', '提前', '放前面', '放后面',
        '隐藏', '显示', '加一个字段', '加个字段', '增加字段', '新增字段', '默认值', '小数', '单位',
    ];

    /** 结构性 / 业务性的信号词。出现就该先出方案 */
    private const DESIGN_SIGNALS = [
        '模块', '栏目', '板块', '流程', '体系', '一套', '管起来', '管理起来', '完善', '补充', '梳理',
        '我们企业', '我们公司', '我们厂', '我们这边', '实际情况', '业务', '角色', '岗位', '人员',
        '负责人', '控制人', '管理员', '按金额', '分级', '多级', '联动', '关联', '对接', '不符合', '不太对',
    ];

    private const QUESTION_SIGNALS = ['吗？', '吗?', '什么意思', '是干嘛', '干什么用', '怎么用', '为什么', '是不是', '有几', '多少', '能不能', '会不会', '是什么', '哪里看', '怎么看'];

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

        $reply = trim((string) ($json['reply'] ?? ''));

        if ($kind === Intent::CLARIFY && $reply === '') {
            $reply = $fallback->reply !== '' ? $fallback->reply : '这句话我还不确定要改哪里，能说得具体一点吗？比如是哪张表单、哪个字段。';
        }

        return new Intent(
            $kind,
            max(0.0, min(1.0, (float) ($json['confidence'] ?? 0.7))),
            trim((string) ($json['reason'] ?? '')),
            $reply,
            'model',
        );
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

        if ($this->containsAny($text, self::QUESTION_SIGNALS) || str_ends_with($text, '？') || str_ends_with($text, '?')) {
            // 「能不能加个字段？」是请求不是提问 —— 带编辑动词的问句当请求处理
            if (! $this->containsAny($text, self::EDIT_VERBS)) {
                return new Intent(Intent::QUESTION, 0.75, '句子是在提问', '', 'rules');
            }
        }

        if ($length <= 6 && ! $hasSelection) {
            return new Intent(Intent::CLARIFY, 0.8, '太短且没有选中对象', '你想改哪里？可以先在右边点一下要改的表单或字段，再告诉我怎么改。', 'rules');
        }

        $hasEditVerb = $this->containsAny($text, self::EDIT_VERBS);
        $hasDesignSignal = $this->containsAny($text, self::DESIGN_SIGNALS);

        if ($precise && $hasEditVerb && $length <= 40 && ! $hasDesignSignal) {
            return new Intent(Intent::QUICK_EDIT, 0.92, '选中了具体对象且是短句小改', '', 'rules');
        }

        if ($precise && $length <= 40 && ! $hasDesignSignal) {
            return new Intent(Intent::QUICK_EDIT, 0.7, '选中了具体对象', '', 'rules');
        }

        if ($hasEditVerb && $length <= 30 && ! $hasDesignSignal) {
            return new Intent(Intent::QUICK_EDIT, 0.6, '短句带明确的改动动词', '', 'rules');
        }

        return new Intent(Intent::PROPOSAL, $hasDesignSignal ? 0.8 : 0.55, $hasDesignSignal ? '含业务/结构性信号' : '范围不明，先出方案稳妥', '', 'rules');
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
        if (str_contains($plain, '规则') && preg_match('/(生成规则|(加|新增|添加|增加|新建|定|设).{0,6}规则|(停用|启用|关掉|关闭|打开|删掉|删除|去掉|修改|改)[^，,。；;]{0,30}规则|规则[^，,。；;]{0,30}(停用|启用|关掉|关闭|打开|删掉|删除|去掉|改成|改为))/u', $plain) === 1) {
            return new Intent(Intent::RULE, 0.92, '要管生成规则', '', 'rules');
        }

        return ! empty($context['published']) && $this->looksLikeData($text, $context) ? new Intent(Intent::DATA, 0.7, '像是在改业务数据', '', 'rules') : null;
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
            || preg_match('/(记录|数据).{0,10}(删除|删掉|删了|清空|全删)/u', $text) === 1;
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
