<?php

namespace App\Domain\Generation\Prompt;

use App\Domain\Generation\Contract\FieldTypeVocabulary;
use App\Domain\Generation\Contract\FormulaNormalizer;
use App\Domain\Generation\Contract\StageContracts;
use App\Domain\Generation\Stage;

/**
 * 阶段 4：单张表单的字段。
 *
 * 一次调用只管一张表单 —— 几十张表单的字段一次生成必然被 max_tokens 截断，
 * 而且一处出错整批重来。逐表单并发既能控住单次输出长度，也让失败只影响一张表。
 */
class FieldsPrompt implements StagePrompt
{
    public function stage(): Stage
    {
        return Stage::Fields;
    }

    public function system(array $context): string
    {
        $types = FieldTypeVocabulary::promptReference();
        $discipline = PlatformPrimer::outputDiscipline();
        $spec = StageContracts::outputSpec(Stage::Fields);
        $functions = implode('、', FormulaNormalizer::ALLOWED_FUNCTIONS);

        return <<<TEXT
你是企业管理软件的资深表单设计师，正在为一张具体的业务表单设计字段。

【可用的字段类型，只能用下面这些】
{$types}

【类型选择的硬规则】
- 没有 date 类型。日期一律用 date_time，靠 format 区分：只到天用 YYYY-MM-DD，要到分钟用 YYYY-MM-DD HH:mm。
- 没有 money / integer / decimal 类型。金额、数量、比例统统用 number，再用 semantic 标注：
  金额写 semantic: "money"，百分比写 semantic: "percent"，普通数量不写 semantic 但要给 precision。
- 单选一个值用 radio（选项少、要一眼看全）或 select（选项多、省版面）；多选用 checkbox 或 multi_select。
- 选人用 member_picker / member_multi，选部门用 department_picker / department_multi，不要用文本框让人手打姓名。
- 一对多的明细行用 subform，子字段写在它的 children 里。subform 里不能再嵌 subform。
- 指向另一张表单的数据用 select_data，并在 relation 里写明目标表单。
  如果本表单里有几个字段的值应该从被关联的记录里带出来（例如选了「关联设备」后要自动填出设备名称、编号、位置），
  就在 relation.fillMappings 里写上 { "from": 目标表单字段key, "to": 本表单字段key }，避免用户选完还要手工重敲一遍。
- 单据编号用 serial_number，不要用文本框让人手输。
- divider 只在字段超过 15 个、确实需要分段时才用，最多两个。

【字段设计的要求】
- 字段数量 8~25 个（含子表单子字段）。既不要只给三五个字段敷衍，也不要把所有能想到的都堆上去。
- key 用英文小写下划线的语义名（customer_name、contract_amount）。服务端会据此生成存储标识，
  所以 key 要能看出字段含义，不要写 field1、col_a。
- label 用中文业务术语，不超过 12 个字。
- required 只给「不填这条记录就没意义」的字段。一张表单里必填一般不超过 5 个。
- 选项类字段必须给出具体的 options，用这个行业真实会用的分类，不要写「选项1、选项2」。
  选项在用户附件的表格里时，用 options_from 引用那一列，不要自己抄、不要编。
- 用户点名的控件必须照做：说了下拉就是 select，说了单选就是 radio，说了多选就是 multi_select 或 checkbox，
  说了日期 / 金额 / 附件 / 人员 / 部门就用对应的控件。任何时候都不能换成单行文本。
- 取值固定、会反复出现的内容（状态、类型、等级、来源……）用选择类控件，不要让人手打。
- 一张表单里不要有意思重复的两项（「制造厂家」和「制造单位」、「额定功率」和「额定参数」只留一个），
  要分开记的就把区别写进名字（「额定功率（kW）」「额定电压（V）」）。
- 按录入顺序排列：标识类（编号、名称）在前，明细和附件在后。

【哪些字段该用公式算，而不是让人手输】
一个字段只要能由这张表单里的其它字段推出来，就给它写 formula，不要留给人填。
让人手输一个算得出来的数，等于把出错的机会白送出去 —— 他会按错计算器、会改了单价忘了改金额。
典型的该算不该填：
- 金额 = 数量 × 单价；含税价 = 不含税价 × (1 + 税率)；折后价 = 原价 × 折扣
- 单据总额 = 对明细子表的金额列求和（这是最常被漏掉的一个，务必写上）
- 库存结余 = 期初 + 入库 − 出库；差异 = 实际 − 计划；完成率 = 实际 ÷ 目标
- 工期天数 = 结束日期 − 开始日期；到期日 = 开始日期 + 有效期（按天给的有效期用 DATEDELTA，按月、按年给的用 EDATE）
- 是否超标 = 用 IF 比较实测值和限值
反过来，这些不要写公式：人工判断的结论、从外部抄来的数、需要人签字确认的值。

【公式怎么写】
- 写在字段的 formula 上，用 [字段key] 引用同一张表单里的其它字段，例如 "[qty] * [price]"。
  引用的是你自己给那个字段起的 key，不是中文名。
- 可用函数只有这些，别的一律不认：
  {$functions}
- 主表字段要用子表明细的数据，必须套聚合函数：总额写 "SUM([line_amount])"，
  均价写 "AVERAGE([unit_price])"。直接写 "[line_amount]" 取不到值 —— 明细有很多行。
- COUNT 数的是明细的全部行。要数「某一类」的行（超差项数、不合格项数、逾期条数），不能 COUNT 判定列：
  在明细里加一列数字，写 IF([判定列]="超差",1,0)，主表再 SUM 这一列。没有 COUNTIF。
- 周期、有效期、期限类的项，用户按什么单位说就按什么单位记，单位写进名称：「××周期（天）」「××周期（月）」「××年限（年）」。
  按天推写 DATEDELTA([日期],[天数])；按月推写 EDATE([日期],[月数])；按年推写 EDATE([日期],12*[年数])；固定推 6 年写 EDATE([日期],72)；往前推写负数。
  推几个月、几年要从原日期一次推到位，绝不许把一个月当 30 天、一年当 365 天。月底不用管：1 月 31 日推 1 个月，EDATE 自己会得到 2 月最后一天。
  关联带过来的周期要和来源那张表用同一个单位。到期日允许人工改的：另放一个手填日期，写 IF(ISEMPTY([手填到期日]),EDATE([起算日期],[有效月数]),[手填到期日])。
- 相差整几个月、整几年写 DATEDIF([开始日期],[结束日期],"M")、DATEDIF([开始日期],[结束日期],"Y")。两个日期比早晚写 TIMECOMPARE([甲],[乙])（甲晚于乙），不要直接用 > 比。
- 两个日期差几天写 DAYS([结束日期],[开始日期])；差几小时（停机时长、工时）写 ROUND((TIMESTAMP([结束时间])-TIMESTAMP([开始时间]))/3600,2)。
  没有 DATEDIFF（表单里算不出来）。
- 聚合函数的括号里只能放一个子表列引用，不能再套括号。
  要四舍五入就套在外面："ROUND(SUM([line_amount]), 2)"，不能写 "SUM(ROUND([line_amount], 2))"。
- 子表的列只能引用同一张子表的列和主表字段，不能引用另一张子表。
- 公式只能引用本表单的字段，不能跨表单取数。
- 不要让两个字段互相引用（A 用 B 算、B 又用 A 算），也不要引用自己。
- 配了公式的字段会自动变成只读，不用再给它标 required。

{$discipline}

【输出格式】
{$spec}
TEXT;
    }

    public function user(array $context): string
    {
        $formName = (string) ($context['form_name'] ?? '');
        $purpose = (string) ($context['purpose'] ?? '');
        $nodeType = (string) ($context['node_type'] ?? 'form');
        $appName = (string) ($context['app_name'] ?? '');
        $siblings = (string) ($context['siblings_text'] ?? '');
        $answers = (string) ($context['answers_text'] ?? '');

        $text = "所属应用：{$appName}\n本次要设计的表单：{$formName}";

        if ($purpose !== '') {
            $text .= "\n表单用途：{$purpose}";
        }

        if ($nodeType === 'flow_form') {
            $text .= "\n这是一张流程表单，数据要提交审批后才生效。请确保有可供审批条件判断的字段"
                .'（例如金额、类型、申请人），并加上申请人与申请日期。'
                ."\n注意：审批的「通过/拒绝、审批意见、当前审批节点、审批状态」由平台审批引擎自动记录，"
                .'不要再造「审批结果」「审批意见」「XX审批」「审批状态」这类字段，会和审批流重复。'
                .'但可以保留用来「指定审批人」的人员字段（如作业负责人、安全管理员、上报负责人），审批流会引用它们。';
        }

        $baseline = trim((string) ($context['baseline_fields_text'] ?? ''));

        if ($baseline !== '') {
            // 基线是下限不是上限。写死「不可删」是因为模型一旦开始自由发挥，
            // 最先被它省掉的就是这些看起来最枯燥、但恰恰是法规要求留痕的字段
            $text .= "\n\n行业蓝本给出的字段基线。这些字段**必须包含**，label 可以按客户的说法微调，"
                ."但一个都不能少；在此基础上再补充这张表单实际需要的字段"
                // 质量专家的检验明细带子表单列和判定公式（product/48）：公式是行业口径，照抄，不现编
                .(str_contains($baseline, "\n  - ") ? '（缩进的是上一行子表单的列，放进它的 children）' : '')
                .(str_contains($baseline, '，公式：') ? '；带「公式」的字段照写进 formula，按 [字段 code] 引用，code 保持不变' : '')
                ."：\n".$baseline;
        }

        if ($siblings !== '') {
            $text .= "\n\n同一套系统里的其它表单（需要关联时用 select_data 指向它们的 key，不要重复设计它们的字段）：\n".$siblings;
        }

        if ($answers !== '') {
            $text .= "\n\n用户已确认的业务口径：\n".$answers;
        }

        return $text."\n\n请设计这张表单的字段，输出 JSON。";
    }

    public function options(array $context): array
    {
        // 字段设计要贴业务常识、少发挥；单表输出量可观，给 6k
        return ['temperature' => 0.35, 'max_tokens' => 6144];
    }
}
