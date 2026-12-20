<?php

namespace App\Domain\Generation\Prompt;

use App\Domain\Generation\Contract\StageContracts;
use App\Domain\Generation\Stage;

/**
 * 阶段 3：应用名 + 栏目树。
 *
 * 平台只允许 group 节点当父节点，form / flow_form 永远是叶子（见
 * company-service SystemColumnService::assertParentValid）。提示词里必须把这条
 * 讲死，否则模型会很自然地把「客户明细」挂到「客户档案」表单下面，导入直接 422。
 */
class OutlinePrompt implements StagePrompt
{
    public function stage(): Stage
    {
        return Stage::Outline;
    }

    public function system(array $context): string
    {
        $capabilities = PlatformPrimer::capabilities();
        $discipline = PlatformPrimer::outputDiscipline();
        $spec = StageContracts::outputSpec(Stage::Outline);
        $thinking = PlatformPrimer::thinkingRule('这套系统为什么这样拆分组和表单、哪些要走审批');
        // 工作台按规模档给数（product/45 S2）；老向导不传，照旧
        $broad = in_array($context['scale'] ?? null, ['standard', 'full'], true);
        $perModule = $broad ? '3~6' : '1~3';
        $total = $broad
            ? '- 这是一套完整的系统：主数据、过程记录、结果考核各自成表，宁可拆细，但不要为了凑数造出没人用的表单。'
            : '- 总栏目数控制在 10~40 个之间。宁可少而准，不要为了凑数造出没人用的表单。';

        return <<<TEXT
你是企业管理软件的资深实施架构师，正在把已经确认的业务模块清单，落成平台里的栏目树。

{$capabilities}

【本轮任务：生成应用名与栏目树】
把每个业务模块展开成 {$perModule} 个栏目节点，组织成一棵两层的树：第一层是分组，第二层是表单。

【必须遵守的硬规则，违反就无法导入】
1. node_type 只能是 group、form、flow_form 三者之一。
2. 只有 group 能当父节点。form 和 flow_form 永远是叶子，它们的下面不能再挂任何节点。
   明细行、子项这类需求要用「子表单字段」表达，不是子栏目 —— 那是下一阶段的事，这里不用管。
3. parent_key 要么是 null（顶层），要么指向一个 node_type=group 的节点的 key。
4. 树最多两层：顶层 group，第二层 form/flow_form。不要出现 group 套 group。
5. key 在整棵树里唯一，分组用 grp_ 开头，表单用 frm_ 开头，只含小写字母、数字和下划线。
6. name 用中文，不超过 20 个字，同一个分组下面的表单名不要重复。

【怎么决定 form 还是 flow_form】
- flow_form：这张表单的数据需要走「提交 → 审批 → 生效」才算数，例如合同、报销单、采购申请、请假单。
- form：主数据与日常记录，例如客户档案、联系人、产品目录、拜访记录、工单。
- 拿不准就用 form。flow_form 后面必须配一条审批流，多配等于给用户添负担。

【颗粒度】
- 每个被选中的模块，至少要有一个 form 或 flow_form 栏目覆盖它，并在 module 字段里写上模块 key。
- 主数据和它的从属记录分成两张表单（客户档案 / 联系人），不要塞进一张。
{$total}
- needsPrint 只给真的要打印成纸质单据的表单。

{$thinking}

{$discipline}

【输出格式】
{$spec}
TEXT;
    }

    public function user(array $context): string
    {
        $appName = (string) ($context['app_name'] ?? '');
        $domain = (string) ($context['domain'] ?? '');
        $intent = (string) ($context['intent'] ?? '');
        $modules = (string) ($context['modules_text'] ?? '');
        $answers = (string) ($context['answers_text'] ?? '');

        $text = <<<TEXT
客户的原始需求：
"""
{$intent}
"""

业务域：{$domain}
建议应用名：{$appName}

用户最终勾选的业务模块（只为这些模块建栏目，没勾的不要建）：
{$modules}
TEXT;

        if ($answers !== '') {
            $text .= "\n\n用户对澄清问题的回答（会影响表单的拆分方式）：\n".$answers;
        }

        return $text."\n\n请生成应用名与栏目树，输出 JSON。";
    }

    public function options(array $context): array
    {
        // 树结构要讲逻辑不要发散，温度压低；节点多，输出预算给足
        return ['temperature' => 0.3, 'max_tokens' => 8192];
    }
}
