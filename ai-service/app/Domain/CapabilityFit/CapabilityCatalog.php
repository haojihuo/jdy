<?php

namespace App\Domain\CapabilityFit;

/**
 * 平台标准能力的真实边界（契约 17 · A8 的判断依据）。
 *
 * 这份清单是照代码读出来的，不是照宣传口径写的（来源：study/07、08、09，page-service/docs/sdk.md，
 * ai-service 的 PageBuilder / DataFlowBuilder / ApprovalFlowBuilder / PrintTemplateBuilder）。
 * 能力变了（例如表单支持了 Excel 导入、自定义页面能写数据了）要同步改这里，否则匹配会一直判错。
 */
final class CapabilityCatalog
{
    public const FORM = 'form';

    public const FLOW_FORM = 'flow_form';

    public const DASHBOARD = 'dashboard';

    public const AGGREGATE = 'aggregate';

    public const PRINT = 'print';

    public const DATA_FACTORY = 'data_factory';

    /** 平台自带（账号、组织、角色、数据权限、站内消息），不用生成 */
    public const BUILTIN = 'builtin';

    public const CUSTOM_PAGE = 'custom_page';

    /** 平台（含自定义页面）都做不到 */
    public const UNSUPPORTED = 'unsupported';

    /** 标准能力（不含 custom_page / unsupported） */
    public const STANDARD = [self::FORM, self::FLOW_FORM, self::DASHBOARD, self::AGGREGATE, self::PRINT, self::DATA_FACTORY, self::BUILTIN];

    public const ALL = [self::FORM, self::FLOW_FORM, self::DASHBOARD, self::AGGREGATE, self::PRINT, self::DATA_FACTORY, self::BUILTIN, self::CUSTOM_PAGE, self::UNSUPPORTED];

    /** @return array<string, string> */
    public static function labels(): array
    {
        return [
            self::FORM => '表单',
            self::FLOW_FORM => '流程表单',
            self::DASHBOARD => '仪表盘（看板）',
            self::AGGREGATE => '聚合页',
            self::PRINT => '打印模板',
            self::DATA_FACTORY => '数据工厂',
            self::BUILTIN => '平台自带',
            self::CUSTOM_PAGE => '自定义页面',
            self::UNSUPPORTED => '平台做不到',
        ];
    }

    public static function label(string $solution): string
    {
        return self::labels()[$solution] ?? $solution;
    }

    /** 给能力匹配提示词的能力清单 */
    public static function text(): string
    {
        return \App\Domain\Generation\ExtFacts::say(<<<'TEXT'
【平台标准能力清单（判断依据，以这里为准，不要凭印象）】
1. form 表单：录入 + 列表查询 + 增删改查。22 种字段（单行/多行文本、数字、日期时间、日期范围、单选、复选、下拉、下拉多选、成员单选/多选、部门单选/多选、子表单（一对多明细，不能再嵌套）、选择数据（从另一张表单选一条并回填字段）、查询、附件、图片、富文本、分割线、流水号、多标签页）。字段必填与格式校验；字段公式只能引用同一张表单的字段（四则、条件、文本/日期函数、子表行求和/平均）。列表可按字段筛选、排序。数据可见范围按「仅添加 / 本人 / 本部门 / 全部」给人或部门。单行 / 多行文本可开「语音输入」（对话里能开，电脑端网页填表时说话转文字）。
   做不到：流程表单和子表的 Excel 导入（普通表单基础版起可以导入导出）、对外公开填报链接（分享链接目前只是演示级，换设备打不开）、跨表单公式、字段值变化自动触发动作。
2. flow_form 流程表单：表单的全部能力 + 提交后走审批流。审批流：审批节点串行、按字段值条件分支；每个节点审批人可以是指定成员、部门负责人等；会签 / 或签 / 依次审批；抄送；节点上字段可编辑 / 只读 / 隐藏；同意、拒绝、退回（可选退回节点）、转交、加签；手写签名；审批人为空自动通过或暂停。
   审批消息平台自动发（不用配）：轮到谁处理就给谁发站内信，通过 / 驳回 / 退回 / 催办通知相关的人，企业接了微信服务号的同时推微信。「告知确认」「下发办理」节点可设限时，超时提醒。
   做不到：「审批」节点本身的超时提醒、短信 / 邮件通知、把审批结果跨表加减到别的表单（如扣库存）；回写原单据见 7 的单据生成规则。
3. dashboard 仪表盘（看板 / 驾驶舱 / 大屏）：60 列栅格自由摆放，11 种组件——文本、时钟、计数器、指标卡、柱状图、折线图、饼图、排行榜、明细表、进度条、筛选器（筛选器能联动其他组件）；数据源可以是表单或数据工厂的输出表；指标聚合 求和/平均/最大/最小/计数/去重计数/最早/最晚，可算占比、环比、同比；可定时自动刷新。仪表盘只读。
   做不到：地图、甘特图、日历排程、拖拽交互、在看板上点按钮改数据或发起流程、自写脚本样式。
4. aggregate 聚合页：把一张数据工厂输出表以表格展示，选展示列，按条件给行 / 列标颜色（如逾期标红）。只读、只有表格。
5. print 打印模板：类 Excel 网格排版，绑定表头字段、子表明细区域（可分页、表头重复）、公式、二维码、图片、水印；A4/A3/A5/B5/自定义纸张；单条打印、批量导出。
6. data_factory 数据工厂（数据流）：从表单 / 外部数据库 / 上传文件取数，做关联（多表 join）、合并、分组汇总、清洗（选列、改名、计算字段公式）、行筛选、去重，结果输出成一张表，可定时（每 5 分钟～每周）重算。跨表单汇总、预警清单（如证书到期、逾期未整改）都靠它算，结果再给仪表盘 / 聚合页看。
   做不到：把结果写回表单、触发通知或审批（要提醒用 7 的消息推送）。
7. builtin 平台自带：用户账号与登录、部门与组织架构、角色与管理员权限、数据可见范围、站内消息；消息推送（基础版起）还能按表单日期到期提醒、新单据提交时提醒、定时通知，发站内信或微信服务号。这些不要做成表单。
   单据生成规则（基础版起，平台自带，判 builtin，不要做成自定义页面）：要审批的单据审批结束（通过，也可设成被退回）时自动生成下游单据，按条件生成、同名的项带过去；生成 / 通过 / 退回时可回写来源单据（及更上游单据）主表的只读项（写固定值、目标单据的某一项、当前时间、个数）。不走审批的单据在列表上勾选后点「生成」。这些在 AI 对话里就能配。做不到：跨表加减（扣库存、累计数量）。
   AI 小工具（各版本可用，判 builtin）：给图片 / 附件 / 文本项挂小工具，拍照识别证书、设备铭牌、表格照片、图片里的文字并填到指定项（对话里能挂，小工具要先在「AI小工具设置」从模板建好并发布）；电脑端网页表单可用，识别结果要人核对；发票、营业执照、身份证等专用识别模板未开通。
   二维码（基础设置 → 二维码设置，发布后手动建）：入口码扫码填单；「查看数据」码一物一码看某条记录详情（如证书、设备清单），可批量下载打印；扫码人要登录本企业账号并有查看权限。AI 对话里不能代建码。
8. custom_page 自定义页面（页面 AI 生成的独立页面，跑在隔离沙箱里）：能读本系统的表单字段（主表，不含子表列）和数据工厂输出表，按参数筛选、排序、分页，可按「当前访问者」过滤，界面自由排版（卡片、多 Tab、看板、时间轴、复杂筛选、组合视图、交互式明细）。
   这一期只读：不能新增 / 修改 / 删除数据，不能调外部接口，不能联网。
9. 平台和自定义页面都做不到（unsupported）：对接第三方系统、短信 / 邮件通知、自定义后台脚本或定时任务（数据工厂的定时重算、消息推送的定时通知和日期提醒除外）、移动端专属交互、在自定义页面里写数据、跨表加减（扣库存等）。（拍照识别 OCR 不算做不到，用 7 的 AI 小工具）
TEXT);
    }
}
