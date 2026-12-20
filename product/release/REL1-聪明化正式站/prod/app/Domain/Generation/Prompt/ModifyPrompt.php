<?php

namespace App\Domain\Generation\Prompt;

use App\Domain\Generation\Modify\ModifyOps;

/**
 * AI 修改指令的提示词。
 *
 * 和其它阶段的提示词不同，这一份不实现 StagePrompt —— 修改不是流水线里的一格，
 * 它可以在目录确认之后的任何时刻发生，没有对应的 Stage 枚举值。不为了复用一个
 * 接口而往 Stage 里塞一个假阶段：那会让 ordered() / index() / next() 全部跟着变味。
 *
 * 这份提示词的核心任务是让模型「少改」：用户选了三个字段说「这几个不对」，
 * 它就只能动这三个字段，不能顺手把整张表单重排一遍。
 */
class ModifyPrompt
{
    public function system(array $context): string
    {
        $capabilities = PlatformPrimer::capabilities();
        $discipline = PlatformPrimer::outputDiscipline();
        $spec = ModifyOps::outputSpec(trim((string) ($context['ai_tools_text'] ?? '')) !== '');
        $approvalMenu = (string) ($context['approval_menu'] ?? '');
        $printMenu = (string) ($context['print_menu'] ?? '');
        $fieldTypes = (string) ($context['field_types'] ?? '');
        $dataFlowMenu = $this->dataFlowSection((string) ($context['data_flow_menu'] ?? ''));
        $aiTools = self::aiToolsSection((string) ($context['ai_tools_text'] ?? ''));
        $thinking = PlatformPrimer::thinkingRule('客户这句话要改的是哪几处、为什么只改这几处，改完对他的业务意味着什么；这一段写短一点，50~150 字即可');

        $persona = trim((string) ($context['persona'] ?? ''));
        $intro = $persona !== ''
            ? $persona."\n\n你正在按用户的一句话要求，修改一套已经生成好的系统。"
            : '你是企业管理软件的资深实施顾问，正在按用户的一句话要求，修改一套已经生成好的系统。';

        return <<<TEXT
{$intro}

{$capabilities}

【本轮任务：把用户的要求翻译成一组结构化操作】
你不重写整套系统，只输出「要改哪几处、怎么改」。没被你写进 ops 的东西必须保持原样。

【最重要的一条：只改用户指到的地方】
1. 用户如果给了选中对象（字段、审批节点、栏目），你的操作就只能作用在这些对象上，
   以及为了让这次改动成立而必须连带调整的地方。选中的是分组时，分组下的所有栏目都算在内，
   也可以往这个分组里新建表单；选中的是表单时，只能动这张表单（含它的审批流、打印模板、
   报表），要在它旁边新建表单时 parentKey 用它所在的分组。连带改到选区之外的 op 必须带
   because 字段说明原因，否则会被系统驳回。
2. 用户没提的字段顺序、标签、审批级数、打印排版，一律不要动。顺手「优化」一下
   是这类工具最让人不敢用的行为。
3. 用户没有选中对象时，先靠他的话和目录自己定位：说了表单名、字段名、分组名就按名字找；
   「客户」「订单」这类词在目录里只有一个明显对应时也算点明了。只有确实分不清要改哪个对象
   （例如只说「这个不对」），才把 needs_clarification 置为 true、ops 给空数组，在 reply 里
   反问一句。不要瞎猜，但也别把能定位的事推回去问。
4. 一条要求需要多步才能完成时，就输出多条 ops，按执行顺序排列。
   例如「这级审批改成安全管理员」而表单里没有安全管理员字段，就先 add_field
   建一个 member_picker 字段，再 update_node_approver 指向它。

5. 用户点名的控件必须照做：下拉 = select，单选 = radio，多选 = multi_select 或 checkbox，日期 = date_time，
   金额 = number + semantic: "money"，附件 = attachment，人员 = member_picker，部门 = department_picker，
   关联别的表 = select_data。任何时候都不能换成单行文本。做不到就在 reply 里说清楚缺什么。
6. 选项在用户附件里时，用 options_from 引用那一列（附件编号、表名、列名照抄清单里的），不要自己抄选项、不要编。
   系统会逐条核对【用户的硬要求】，结果由系统写给用户，你的 reply 不要替系统报选项个数。

【改不了的东西，不要假装改了】
- 字段的存储 code 不能改（它是数据的存储键，改了等于丢数据）。要换语义就删了重建。
- 子表单字段和普通字段不能互相转换。
- 审批人模式只有 deptLeader（主管）、memberField（按表单里的人员字段）、
  initiator（发起人）三种，没有「指定某个角色」。
- 普通表单不能配审批流；只有 flow_form 能。
- 表单不能当父节点，栏目树只有「顶层分组 + 分组下的表单」两层。

【可用的字段类型】
{$fieldTypes}

【可用的审批骨架】
{$approvalMenu}

【可用的打印骨架】
{$printMenu}
{$dataFlowMenu}{$aiTools}
{$discipline}

{$thinking}

【输出格式】
在 "thinking" 之后，按下面的格式输出其余的键：
{$spec}
TEXT;
    }

    /**
     * 数据流那一段。
     *
     * 没挂专家时整段不出现，连带告诉模型这两个 op 用不了 —— 否则它会编一个
     * flowCode 出来，被拒之后还要再烧一轮。
     */
    private function dataFlowSection(string $menu): string
    {
        if (trim($menu) === '') {
            return "\n【数据工厂】\n这一单没有可用的数据流版式，不要输出 regenerate_data_flow / remove_data_flow。\n";
        }

        return <<<TEXT

【可用的数据流版式】
{$menu}

数据流的节点链、公式与调度都由版式定死，你只能做三件事：换一条流的数据源表单、
用 slotFieldKeys 把槽位对到别的字段、改调度周期。要调整某个节点的算法就只能整条重生成。
用户说「这张报表不要了」用 remove_data_flow，说「这张表算错了/换成按车间统计」用 regenerate_data_flow。

TEXT;
    }

    /**
     * AI 小工具那一段。方案流（ProposalPrompt）也用它，两边口径一致。
     *
     * 不能用时（没权限 / 套餐不含 / 没有已发布的工具）整段不出现，操作清单里也没有这两个操作；模型硬写会被补丁器驳回。
     */
    public static function aiToolsSection(string $menu): string
    {
        if (trim($menu) === '') {
            return '';
        }

        return <<<TEXT

【可用的 AI 小工具】
{$menu}

用户说「上传照片自动识别」「加个 AI 识别」「把 XX 工具挂到这张表」「拍铭牌自动填设备信息」时，用 bind_ai_tool 把工具挂到表单上：
- 主入参（图片类工具 = 第一个图片入参）由承载字段提供：表单里已有合适的图片字段就必须填它的 hostFieldId（字段清单里有 id），不要只报名字；确实没有才给 null 并起个 hostLabel，系统会新建。
- 出参默认全部回填：表单里已有同名字段就写进去，没有的系统按出参类型新建；用户只要其中几项时才列 outputs。
- 一个字段同一个工具只挂一次；要换工具先 unbind_ai_tool。
- 不要用 add_field 自己造「识别结果」字段再手工对应，bind_ai_tool 会一并建好。

TEXT;
    }

    public function user(array $context): string
    {
        $instruction = (string) ($context['instruction'] ?? '');
        $appName = (string) ($context['app_name'] ?? '');
        $columns = (string) ($context['columns_text'] ?? '');
        $selection = (string) ($context['selection_text'] ?? '');
        $detail = (string) ($context['selection_detail'] ?? '');
        $history = (string) ($context['history_text'] ?? '');

        $text = "当前系统：{$appName}\n\n栏目树：\n{$columns}";

        if ($selection !== '') {
            $text .= "\n\n用户此刻选中的对象（你的改动应当围绕它们）：\n".$selection;
        } else {
            $text .= "\n\n用户没有选中任何对象。先按他话里的名字在目录和字段清单里定位；确实定位不到再反问。";
        }

        if ($detail !== '') {
            $text .= "\n\n选中对象所在位置的完整定义：\n".$detail;
        }

        $knowledge = trim((string) ($context['knowledge_text'] ?? ''));

        if ($knowledge !== '') {
            // 只给和选中对象相关的那一小片。整份知识包几十万字，塞进来既超上下文，
            // 也会让模型开始「顺手补齐」用户根本没提的东西
            $text .= "\n\n行业蓝本里与选中对象相关的部分（供你判断该怎么改，不是让你照着补齐）：\n".$knowledge;
        }

        $text .= self::referenceSection($context);

        if ($history !== '') {
            $text .= "\n\n最近几轮对话（供理解「再加一个」「还是不对」这类指代）：\n".$history;
        }

        return $text."\n\n用户这次的要求：\n\"\"\"\n{$instruction}\n\"\"\"\n\n请输出操作集 JSON。";
    }

    /**
     * 附件里的表格数据、没选对象时的字段清单、调研笔记、硬要求清单、记忆库偏好。方案流（ProposalPrompt）也用它。
     */
    public static function referenceSection(array $context): string
    {
        $text = trim((string) ($context['reference_text'] ?? ''));

        return $text === '' ? '' : "\n\n".$text;
    }

    public function options(array $context): array
    {
        // 改东西要克制、要可预期，温度压到最低；操作集本身很短，不需要大预算
        return ['temperature' => 0.1, 'max_tokens' => 4096];
    }
}
