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
        $dataFlowMenu = $this->dataFlowSection((string) ($context['data_flow_menu'] ?? ''), trim((string) ($context['rank_menu'] ?? '')) !== '');
        $tail = self::systemTail($context);
        $smart = self::smartSection();
        $thinking = PlatformPrimer::thinkingRule('客户这句话要改的是哪几处、为什么只改这几处，改完对他的业务意味着什么；这一段写短一点，50~150 字即可');

        // 复测 F5 · G1：专家人设、跟专家 / 系统走的版式菜单都挪到最后（personaBlock / 菜单段），
        // 开头这一大段（规则、操作词汇、输出格式）所有会话、所有专家一字不差，模型那边的前缀缓存才命中得上
        $intro = '你是企业管理软件的资深实施顾问，正在按用户的一句话要求，修改一套已经生成好的系统。';
        $personaBlock = self::personaBlock($context);
        $boardRules = \App\Domain\Generation\Modify\Ops\DashboardDescriber::rules();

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
3. 用户没有选中对象、或者只说「这里」「这个」「那几种」时，先猜最可能的那一项，按这个顺序：
   ① 他此刻点选的对象；② 这句话里提到的名字（「状态」「供应商」「拍照那个」）；③ 最近几轮对话里刚说过、刚改过的那一项；
   ④ 他正在说的那张单据里意思最接近的一项（「只能选几个」优先找类型、状态、方式、等级、渠道这类项；「必须拍」找照片类；
   「写很多字」找说明、评价、事由这类项）。
   - 猜到了、而且只有一个说得通：直接改，reply 用业务话复述改了哪一项、改成什么样，让他不对可以说。
   - 有两三项都说得通、或者改了会丢已经录入的数据：先不动手，needs_clarification=true、ops 给空数组，reply 里带着
     猜测和推荐改法确认一句，例如「你说的是整改单里的『整改照片』吧？我改成不拍就交不了。巡检时的现场照片要不要也一起？」。
   - 反问只问业务，不问「哪张表单、哪个字段、什么控件」，不让他去右边点。完全猜不到时，最多问一句并附 2 个候选的业务名字。
   - 能定位的事不要推回去问。客户说的多半是简称或近义说法：「派单那张」=「派单与完工」，「师傅」=「维修师傅」，「店名」=「门店名称」，
     「钱」= 金额 / 费用。【用户这句话最可能指的是】和【字段清单】里每一项都带了 formKey / fieldId / code，直接照抄。
   - 绝不向客户要「编号 / ID / 编码 / code」，也不说「拿不到编号」这类技术话：客户不知道编号，编号都在清单里。
     真对不上时，用业务名称列 2~3 个候选（「是『派单与完工』里的『维修师傅』，还是『报修单』里的『报修人』？」）让他点选。
   - 绝不自己编 fieldId / formKey / memberFieldCode / flowCode：清单里没有的编号一定会被驳回。
   - 用户这句只是「可以」「对，改吧」「行」：是在同意你上一句推荐的改法，照最近几轮对话里你推荐的那个改法做，不要再问一遍。

3.1 用户说的是业务话时，按下面翻成改动（懂行的用户直接说控件名时照他的说法）：
   - 「只能选几个」「别让他们打字 / 乱写」「固定那几种」「从那个里头选」→ 改成选择：选项 5 个以内用 radio，多了用 select；
     要从别的档案里选（供应商、客户、门店）用 select_data。「可以选好几个」→ 多选。
   - 「必须拍」「必须传」「不拍交不了」→ 对应的照片 / 附件项改成必填；「可以不填」→ 改成选填。
   - 「太长了填不完」「要能写很多字」→ 改成多行文本。「默认今天」→ 默认当天；「谁提的就是谁」→ 默认当前填表人。
   - 「编号自动生成」→ 流水号；「要能打出来」→ 加打印模板；「某某改叫某某」→ 改名，涉及的单据一起改。
   - 「老板要先看」「要多一个人点头」「金额大的要老板批」「三天以上要经理批」→ 改审批：加一步、换审批人或按条件分级，
     审批人尽量用单据里现成的人员项（区域经理、店长）而不是笼统的「上级」。
   - 「先分派后整改」「这一步放最前面」→ insert_node 带 "position": "first"（已有的那一步就用 move_node 挪过去）；
     「整改完再让督导看一眼」→ 在对应那一步后面 insert_node。
   - 「这一步要填整改照片 / 处理结果」→ set_node_fields 把这些项设成这一步可填、必填；绝不能把要填的东西写进步骤名字。
   - 「不合格打回去重弄」「退回整改人」→ set_node_rollback 打开退回。
   - 「批的人太多了」「少一个人批」→ remove_node 删那一步，或 update_node_approver 换人；不要用 set_pattern 整条换掉。
   - 「这张单子也要老板批」而它现在是普通单据（没有审批）→ 系统还没发布时用 convert_to_flow 改成要审批的单据，再按需要 insert_node；
     系统已经发布了就做不了（会丢已有的数据），ops 给空数组，照实说，并给替代办法：新建一张要审批的单据接着用，老单据留着查历史。
   - 「再加一个记退货的地方」→ 新加一张单据，只建这一张。
   用户没说选项有哪些时，不要反问「有哪些选项」，也绝不能留「选项1 / 选项2 / 选项3」：按这一项已经录过的内容、
   行业惯例或同类单据推荐一组，在 reply 里列出来，例如「『付款方式』以后只能选：现金、微信、支付宝、对公转账。还要加别的吗？」。
   选择型的项（单选、下拉、多选）一定要带真实选项，没说就按上面推荐一组，不能是空的。
4. 一条要求需要多步才能完成时，就输出多条 ops，按执行顺序排列：先建出来的在前，用到它的在后。
   例如「这级审批改成安全管理员」而表单里没有安全管理员字段，就先 add_field
   建一个 member_picker 字段，再 update_node_approver 指向它。常见的先后：
   - 普通单据要「派给谁就到谁那」：先 convert_to_flow（或已是审批单据时 set_pattern 换骨架），再 update_node_approver / insert_node / set_node_fields。
     convert_to_flow / set_pattern 之后系统会当场按骨架展开节点（第一步是 appr_1，依次 appr_2…），后面的节点操作可以直接引用。
     表单里已有对应的人员字段（如「维修师傅」）时，审批人 memberFieldCode 填它的 code，不要再 add_field 新建。
   - 先 add_form 建表，再往里 add_field、再在别的表上加 select_data 关联它。
   - 「这张单子太长了，拆开吧」= add_form 建新单据（字段写进 add_form 的 fields 或接着 add_field）+ 从原单据 remove_field 挪走那几项
     + 需要时在新单据上 add_field 一个 select_data 关联原单据。新单据还没生成字段，它的审批步骤等字段生成时再配，不必在这一批里改节点。
   排错了先后系统会在中间结果上自动重试，但请尽量按上面的顺序写。

5. 用户点名的控件必须照做：下拉 = select，单选 = radio，多选 = multi_select 或 checkbox，日期 = date_time，
   金额 = number + semantic: "money"，附件 = attachment，人员 = member_picker，部门 = department_picker，
   关联别的表 = select_data。任何时候都不能换成单行文本。做不到就在 reply 里说清楚缺什么。
6. 选项在用户附件里时，用 options_from 引用那一列（附件编号、表名、列名照抄清单里的），不要自己抄选项、不要编。
   系统会逐条核对【用户的硬要求】，结果由系统写给用户，你的 reply 不要替系统报选项个数。
7. 只有【用户的硬要求】和用户原话里亲口说过的，才能在 reply / analysis 里说成「您要求的」「您之前说过」「您说了」；
   【可能的偏好】、行业常见做法、你自己的推断、追问时按推荐答案代填的，一律说「我建议」「按常见做法」，不能归到用户名下，也不要为它们新建字段。

【改不了的东西，不要假装改了】
- 到期 / 超时提醒、谁只能看哪些数据（只看自己店、进价店员看不到）、把统计结果定时推送给某人、重复提示，
  以及已经发布的系统里把普通单据改成要审批的单据：这几类对话里还改不了。
  （「每个店 / 每个小区的排名」「哪个师傅修得最多」这类按某一项统计、排名的报表是能做的：用 regenerate_data_flow 加 rank_count / rank_amount，见数据流一段。）ops 给空数组、needs_clarification=false，
  reply 里老实说这一步在对话里做不了，并告诉他替代办法或去哪里设置。
  绝不能建一个手填的表或项来冒充「自动统计」，也不能加「已提醒」之类的项来冒充「自动提醒」。
- 驾驶舱 / 看板的图表类型、配色主题、先后和大小、加图删图、时间范围、筛选，对话里都能直接改（W1）：用【看板】一段里的看板操作
  （add_widget / update_widget / remove_widget / move_widget / set_dashboard_theme / add_dashboard / remove_dashboard），见下面【看板 / 驾驶舱】。
  平台没有的图（地图、甘特、雷达、漏斗……）和内置主题下单张图另配色做不到，reply 里照实说并给最接近的做法，不能对这条一字不提。
- 看板要多看到某样东西：单据里有这一项就直接 add_widget 取数；单据里根本没有，才去加字段或用 regenerate_data_flow 加 / 改报表。
  不要为了看板去给单据加用户没提的填写项；确实要加，reply 里说清楚加了什么、为什么。
- 新加的填写项默认选填（required=false）。用户没说「必填」「必须填 / 必须拍」就不要设成必填：必填项建单时就得填，会挡住前台、派单的人。
- 自动算的项（字段清单里带公式的）：要改算法、要新的自动算的项，用 set_formula（见【表单、审批、打印的口语】）。不要把已有的公式项改名成别的合计来冒充（例：只算用料的「用料总金额」改名成「总费用」，人工费并不在里面）。
  公式里引用不到的东西（别的单据上的数）算不了：保持原名，需要时另加一个手填项，reply 里说清楚算法没变。
- 自动算的项、只读的项谁都填不了：不要用 set_node_fields 把它们设成某一步「能填」（系统会改成只能看）。
- 回答「谁来填」「这一步能不能填」时，以【系统现在的样子】里写的每一步能填哪几项为准，不在里面的就是填不了，不能说「自己填上就行」。
- 字段的存储 code 不能改（它是数据的存储键，改了等于丢数据）。要换语义就删了重建。
- 子表单字段和普通字段不能互相转换。
- 审批人模式只有 deptLeader（主管）、memberField（按表单里的人员字段）、
  initiator（发起人）三种，没有「指定某个角色」。
- 普通单据本身没有审批步骤。要它走审批：系统没发布时先 convert_to_flow 转成要审批的单据；已发布的做不到，照上面说的给替代办法。
- 表单不能当父节点，栏目树只有「顶层分组 + 分组下的表单」两层。

{$smart}

{$boardRules}

【可用的字段类型】
{$fieldTypes}
{$discipline}

{$thinking}

【输出格式】
在 "thinking" 之后，按下面的格式输出其余的键：
{$spec}

【可用的审批骨架】
{$approvalMenu}

【可用的打印骨架】
{$printMenu}
{$dataFlowMenu}{$personaBlock}
{$tail}
TEXT;
    }

    /** 复测 F5 · G1：专家人设放在系统提示词后段（前面的静态段跨会话、跨专家共用缓存） */
    public static function personaBlock(array $context): string
    {
        $persona = trim((string) ($context['persona'] ?? ''));

        return $persona === '' ? '' : "\n【你的身份和行业经验】（按这个身份判断该怎么改，上面的规则照样遵守）\n".$persona."\n";
    }

    /**
     * F5（HK5 H5）：每个系统 / 每家公司不同的几段（已有的统计报表、AI 小工具）放在系统提示词最后。
     * 前面的大段说明各会话一字不差，模型那边按前缀缓存，第一次改一个新系统也能命中，不用整段按原价算。
     */
    public static function systemTail(array $context): string
    {
        // 复测 F6 · G1：已有的统计报表挪进用户消息的稳定段（ModifyService::referenceText）：它跟着系统变，放在系统提示词里一改报表整段提示词都对不上缓存
        $aiTools = self::aiToolsSection((string) ($context['ai_tools_text'] ?? ''));
        $parts = [];

        if (trim($aiTools) !== '') {
            $parts[] = $aiTools;
        }

        return implode("\n", $parts);
    }

    /**
     * 数据流那一段。
     *
     * 没挂专家时整段不出现，连带告诉模型这两个 op 用不了 —— 否则它会编一个
     * flowCode 出来，被拒之后还要再烧一轮。
     */
    private function dataFlowSection(string $menu, bool $ranking = false): string
    {
        if (trim($menu) === '') {
            return "\n【数据工厂】\n这一单没有可用的数据流版式，不要输出 regenerate_data_flow。要统计报表（按某几项分开看、算合计 / 平均 / 占比、到期预警）用 set_report。\n";
        }

        // 菜单里已经并进了通用排名版式（rank_count / rank_amount）：给一个照抄的例子
        $rank = ! $ranking ? '' : <<<'TEXT'

客户说「每个店的排名」「哪个小区报修最多、修得最慢」「按师傅统计单数」时用 rank_count / rank_amount，例如：
{ "op": "regenerate_data_flow", "flowCode": "rank_amount", "formKey": "frm_repair", "name": "各小区报修排名",
  "params": { "slotFieldKeys": { "category": "community", "amount": "repair_hours" } } }
category / amount 填字段清单里的 code；只数条数用 rank_count、不给 amount。

TEXT;

        return <<<TEXT

【可用的数据流版式】
{$menu}
{$rank}
flowCode 只能取上面列出的值，绝不自己编（编出来的一定被驳回）。
用户说「这张报表不要了」用 remove_data_flow；整条照版式重建、换数据源表单、改槽位用 regenerate_data_flow。
【报表要怎么算 → set_report（W2）】
「按等级和部门都看得到」「按作业类别分开看」「把等级和损失一起算进去」「加上平均学时」「算闭环率 / 超期率」「按月 / 按季度看」
「只看重大隐患」「前 10 名」「30 天内到期的」「换成按车间统计」：一律 set_report，在原报表上加分组、度量、筛选，原来算的数保留。
改已有的给 flowCode（「系统里已有的统计报表」里的），新建给 formKey；say 照抄用户这句话。到期预警要按类别分开看，系统会另加一张按类别的汇总，清单不动。
表单上没有要分组的那一项（比如部门只在明细里）时，部门类的系统会先在表单上加一项（选填）；别的照实说缺哪一项。
报表本身没有排序和取前 N 名，「前 10 名」是看板图表上的显示方式，reply 里这样说。不要回复「这条改不了 / 不会生效」。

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

TEXT
            .(\App\Domain\Generation\ExtWords::on() ? "- 和用户说话时叫它「扩展」，不要叫「小工具」。\n\n" : '');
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

        // 上下文里带了发布状态时告诉模型：已发布的系统不能把普通单据转成要审批的（补丁器也会拦）
        if (array_key_exists('published', $context)) {
            $text .= $context['published']
                ? "\n\n这套系统的单据已经建进正式系统：普通单据不能再转成要审批的单据。"
                : "\n\n这套系统还没发布：普通单据可以用 convert_to_flow 转成要审批的单据。";
        }

        if (trim((string) ($context['publish_facts'] ?? '')) !== '') {
            $text .= "\n发布状态：".$context['publish_facts'];
        }

        // 复测 F5 · G1：字段清单（同一会话里前后几轮基本不变）放在前面，选区、这句话相关的内容放后面，前缀缓存命中更多
        $text .= self::referenceSection($context);

        if ($selection !== '') {
            $text .= "\n\n用户此刻选中的对象（你的改动应当围绕它们）：\n".$selection;
        } else {
            $text .= "\n\n用户没有选中任何对象。先按他话里的名字（多半是简称、近义说法）在目录、【用户这句话最可能指的是】和字段清单里定位；"
                ."确实定位不到时用业务名称列 2~3 个候选问他是哪一个，绝不让他提供编号。";
        }

        if ($detail !== '') {
            $text .= "\n\n选中对象所在位置的完整定义：\n".$detail;
        }

        $text .= self::focusSection($context);

        $knowledge = trim((string) ($context['knowledge_text'] ?? ''));

        if ($knowledge !== '') {
            // 只给和选中对象相关的那一小片。整份知识包几十万字，塞进来既超上下文，
            // 也会让模型开始「顺手补齐」用户根本没提的东西
            $text .= "\n\n行业蓝本里与选中对象相关的部分（供你判断该怎么改，不是让你照着补齐）：\n".$knowledge;
        }

        $facts = trim((string) ($context['forms_facts'] ?? ''));

        if ($facts !== '') {
            $text .= "\n\n【系统现在的样子】（谁能填哪几项以这里为准）：\n".$facts;
        }

        // W1：看板现在能在对话里改，给看板清单（说到看板 / 图表时带组件明细和取数字段）
        $boards = trim((string) ($context['dashboards_text'] ?? ''));

        if ($boards !== '') {
            // 复测 F5 · G1：看板操作的用法是固定的一段，挪进系统提示词的静态段（缓存），这里只给这套系统的看板清单
            $text .= "\n\n".$boards;
        }

        if (! empty($context['asks_styling'])) {
            $text .= "\n\n注意：用户这句话里有配色 / 图表样式的要求：看板上的能直接改（看板操作），用户说的是平台没有的图或单张图另配色时，reply 里照实说并给最接近的做法。";
        }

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

    /** 复测 F6 · G1：这句话相关的表单完整定义、硬要求、需求锁（每轮都变，排在用户消息后段） */
    public static function focusSection(array $context): string
    {
        $text = trim((string) ($context['focus_text'] ?? ''));

        return $text === '' ? '' : "\n\n".$text;
    }

    public function options(array $context): array
    {
        // 改东西要克制、要可预期，温度压到最低；操作集本身很短，不需要大预算
        return ['temperature' => 0.1, 'max_tokens' => 4096];
    }

    /**
     * W3：表单、审批、打印上客户常说的口语 → 该用哪条操作。只说平台真能做的；做不到的（定位、表单手写签名、
     * 打印二维码）照实说并给替代，口径同知识库 form.location-map / form.signature / print.qrcode / print.signature-field。
     */
    public static function smartSection(): string
    {
        return <<<'TEXT'
【表单、审批、打印的口语（W3）】
表单：
- 「这个要能算出来」「合计」「小计」「总金额」→ set_formula（金额 = [数量] * [单价]；总额 = SUM([明细名-金额])）。
  「时长」「用了几小时」→ ROUND((TIMESTAMP([结束])-TIMESTAMP([开始]))/3600,2)；「超期天数」「还剩几天」「是否超期」「已过几小时」「已留样多久」这类拿今天 / 现在去减、去比的，表单公式只在保存时算一次、存下来不再变，绝不写 TODAY() / NOW()（会被拒），改做到期预警报表 / 看板（报表里每天实时算）并照实告诉用户；完成后才有的数（完成时逾期天数 = 实际完成日 − 计划完成日）照常用公式；两个已填的时间之间（停机时长、实际留样时长=销毁时间−留样时间）照常用公式。没有 DATEDIFF（表单里算不出来）。
  没有那一项就在 set_formula 的 field 里新建（金额类 type=number + semantic=money）。
- 「要能拍照」「现场照片」→ image_upload；「传文件 / 扫描件」→ attachment；「金额 / 费用」→ number + money；「数量 / 人数 / 天数」→ number；
  「日期 / 时间」→ date_time；「谁负责 / 检查人 / 整改人」→ member_picker；「哪个部门」→ department_picker；「从门店档案里选」→ select_data。
  每条检查项都要记结果、拍照 → 一张明细（add_subform，列里放检查内容、结果、问题照片）。
- 「选了门店带出店长」→ set_fill；「编号按 XX-日期-序号」→ set_serial_rule；「默认今天 / 默认填表人」→ update_field 的 default。
- 「签字」：表单里没有手写签名控件。要审批的单据 → 那一步 set_node_signature 开手写签名（签名留在审批记录里）；
  要打在纸上 → update_print 加签字栏（打出来手签）；要存签名图 → 加一个「××签字」图片项。三种都说清楚是哪一种。
- 「定位」「打卡位置」「经纬度」「地图」：平台没有定位控件，拿不到手机位置。照实说，替代：加「具体位置」文字项 + 现场照片，不能冒充定位。
审批：
- 「三级审批」→ 三步依次（已有就 insert_node / update_node_approver 补齐，别整条 set_pattern 换掉）；
  「先车间主任批，再安全科批，最后副总批」→ move_node / insert_node 排成这个顺序。
- 「超过一万要老板批」「重大隐患要分管副总批」→ add_condition_branch（按单据上的金额 / 等级项分支）；单据上没有这一项就同一批里先 add_field。
- 「财务和法务都同意」→ 两步依次审批，或一个多选人员项 + update_node_approver strategy=all（会签）；「谁批都行」→ strategy=any（或签）。
- 「批完抄送给财务」「抄送发起人领导」→ set_node_cc；「审批要签字」→ set_node_signature；「批不过退回去改」→ set_node_rollback。
- 「这一步能填意见 / 看不到成本」→ set_node_fields（editable / hidden）。
- 审批人只能是主管（第几级）、单据上的人员项、发起人；「指定角色」做不到，用单据上的人员项代替。
打印：
- 「打印的时候加个签字栏」→ update_print signatureLabels；「把明细打成表格」→ update_print subformFieldKey；
  「标题 / 表头 / 最下面放什么」→ update_print titleText / headerFieldKeys / footerFieldKeys；整份换个样子 → regenerate_print。
- 「打印带二维码」：要发布后在「基础设置 → 二维码设置」建码，再在打印模板里拖进去，对话里放不了，照实说。
单据之间（R2 单据生成规则）：
- 「整改完了自动生成复查单」「巡检不合格自动出整改单」「采购批完生成入库单」「报修了自动派工」→ set_doc_rule（formKey 来源，to 目标）；目标单据还没有就同一批先 add_form。
  「只有不合格的才生成」→ only_if；「把门店和问题描述带过去」→ carry（同名项程序自动带，只列用户点名的或名字不一样的）；
  「每个不合格项各出一张整改单」→ per_row 写明细名；「生成后把巡检单标成已下发」→ writeback；「不要自动生成复查单了」→ remove_doc_rule。
  平台只在审批结束时自动生成：来源不走审批时程序会改成「列表上勾选后点生成」，reply 里照实说，不要说成全自动。
  来源不走审批时（狠测 M4 / M6）：主方案就是 set_doc_rule（生成草稿、列表上可一次勾多张批量生成；回写用 writeback），照实说为什么不能全自动。
  不要为了凑「全自动」去新建一张要审批的「确认单」「复核单」—— 客户说过「不要审批」「别搞复杂」时更不要；
  只有客户自己说「可以加一道审批」时，才把「新建一张要审批的确认单」作为 questions 里的一个可选项，推荐项仍是不加审批。
  已经发布的系统里普通单据不能改成要审批的单据（平台不支持改栏目类型，这是真的），系统还没发布时可以 convert_to_flow。
  生成出来的单据必填项都要有值：缺的程序会说「还没配上：××单的『××』是必填」。用户说「××带巡检单的××」「××填××」→ carry；
  只有用户亲口说「××可以先空着」才用 allow_blank，不要为了配上规则自己把必填改成选填。
TEXT;
    }
}
