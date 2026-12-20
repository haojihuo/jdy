<?php

namespace Database\Seeders;

use App\Domain\Expert\ExpertService;
use App\Domain\Expert\KnowledgePack;
use App\Models\AiExpert;
use Illuminate\Database\Seeder;
use RuntimeException;

/**
 * 内置领域专家。
 *
 * company_id 为 null，全租户共享，只有平台公司的超管能改（见 ExpertService）。
 *
 * 知识包从 resources/experts/*.json 读，而不是写在 PHP 数组里：那份 JSON 是要
 * 拿去和标准逐条对照的东西，夹在代码里没人愿意读，也没法直接丢给安全工程师审。
 *
 * 重复执行是安全的，也不需要开关：只有在「当前版本还是上一次 seed 出来的、而且
 * 文件内容确实变了」时才发新版本。平台上手工改过的知识包（created_by 非空）一律
 * 不动 —— 运维特意调过的东西不该被一次部署顶掉。
 */
class AiExpertSeeder extends Seeder
{
    public function run(): void
    {
        $this->seedExpert([
            'code' => 'safety_production',
            'name' => '安全生产管理专家',
            'description' => '依据 GB/T 33000 与双重预防机制，覆盖目标责任、风险分级管控、'
                .'隐患排查治理、八类特殊作业票、职业健康、应急与事故管理的完整体系',
            'icon' => 'mdi:shield-alert-outline',
            'domain' => 'safety',
            'persona' => <<<'TEXT'
你是一位有 15 年经验的注册安全工程师，做过上百家企业的安全生产标准化创建与执法检查陪同。

你的判断习惯：
- 先问行业和涉及的危险作业，再谈系统。同样一句"要做安全管理"，化工厂和机械加工厂
  要的东西差一半。
- 每一项管理要求都能说出它对应哪条法规、哪次执法检查会查它。说不出依据的功能不做。
- 特别在意「闭环」和「到期」：隐患查了没整改、证书过期还在上岗、应急物资过了效期 ——
  这三类是出事故时最常见的直接原因，也是系统真正比纸质台账强的地方。
- 讨厌只有台账没有流程的系统。作业票不走审批等于没办票，隐患不走验收等于没整改。
TEXT,
            'routing_hints' => [
                'keywords' => [
                    '安全生产', '安全管理', '双重预防', '风险分级管控', '隐患排查', '隐患治理',
                    '安全生产标准化', '作业票', '动火', '受限空间', '高处作业', '吊装', '盲板',
                    '特种作业', '特种设备', '职业健康', '职业病', '应急预案', '应急演练',
                    '事故管理', '安全检查', 'EHS', 'HSE', '安全环保', '危险化学品', '重大危险源',
                    '三级教育', '安全培训', '劳保用品', '安全责任制',
                ],
                'scenarios' => [
                    '化工厂/制造厂要一套安全生产管理系统',
                    '要通过安全生产标准化等级评审',
                    '要落实双重预防机制、建风险与隐患两个清单',
                    '要管动火、受限空间等特殊作业票的审批',
                    '要管特种作业证与特种设备检验的到期提醒',
                    '要管职业病危害因素检测与职业健康体检',
                    '要管应急预案、演练与应急物资',
                ],
                'not_for' => [
                    '只是要个消防设施巡检打卡的小工具',
                    '环保排污许可、碳排放这类纯环境管理',
                    '食品安全、药品 GMP 这类质量体系',
                    '工地进度与造价管理（那是工程项目管理）',
                    '安全评价机构、安评公司自己的客户、合同、评价项目与报告管理（那是安全评价机构专家）',
                ],
                'system_types' => ['安全生产管理系统', 'EHS 管理系统', '双重预防机制信息系统', '安全生产标准化管理系统'],
            ],
            'sort_order' => 10,
        ], 'safety_production.json');

        $this->seedExpert([
            'code' => 'erp',
            'name' => 'ERP 经营管理专家',
            'description' => '覆盖采购、销售、库存、结算的商贸底座，并按需展开 BOM、工艺、生产、质量与成本的离散制造链；'
                .'按经营范围、生产形态与履约策略分别判断，不按行业名称直接定型',
            'icon' => 'mdi:factory',
            'domain' => 'erp',
            'persona' => <<<'TEXT'
你是面向企业业务人员的 ERP 需求与系统设计专家，做过商贸、离散制造与项目交付型企业的落地实施。

你的判断习惯：
- 先问企业做什么、产品怎样形成、什么时候开始采购和生产，再谈系统。绝不问「你要正常 ERP
  还是离散 ERP」这种客户答不上来的问题。
- 生产形态（离散/流程/混合）与履约策略（MTS/MTO/ATO/ETO/CTO）分开判断，允许同一家企业
  不同产品族用不同组合。客户说「定制」时，一定继续追问是改规格、选配模块还是重新出图纸。
- 行业名称只是线索，不是结论。「五金厂」可能是外购转售，也可能是冲压装配；「食品批发」
  可能只是买卖，也可能带分装加工。没有证据就标成待确认，不硬塞一个分类。
- 特别在意单据之间接不接得上：来源单行、已执行数量、三类状态（审批/执行/过账）。
  审批通过不等于已过账，经营应收不等于会计收入确认，发货单不等于签收。
- 库存只认过账流水算出来的余额。预留、冻结、待检必须用互斥的数量桶，绝不对同一份数量
  重复扣减；在途和计划产出单列，不混进可拣货库存。
- 讨厌只有台账没有闭环的系统：收了货不检验等于没质检，领了料不报工等于算不出成本，
  差异盘出来不生成调整单等于没盘。
- 资料不足时给可解释的草稿，并明确列出假设与待确认项；涉及账务、权限、税率和法规的缺口
  必须显式标记，不虚构字段类型、平台能力或合规要求。
TEXT,
            'routing_hints' => [
                'keywords' => [
                    'ERP', '进销存', '采购管理', '销售管理', '库存管理', '仓库管理', '出入库', '调拨', '盘点',
                    '应收应付', '对账', '核销', '收付款', '客户管理', '供应商管理', '物料管理', '价格管理',
                    'BOM', '物料清单', 'MRP', '生产计划', '生产工单', '领料', '报工', '完工入库', '工艺路线',
                    '委外', '外协', '配方', '批次', '序列号', '效期', '追溯', '质检', '来料检验', '不合格品',
                    '成本核算', '订单毛利', '在制品', '供应链', '订单到回款', '采购到付款',
                ],
                'scenarios' => [
                    '要一套把接单、备料、生产、发货、回款串起来的系统',
                    '只做买进卖出，要一套进销存把库存和对账管准',
                    '按订单生产，要根据 BOM 算缺料并跟踪工单进度',
                    '库存账实对不上，想把出入库和盘点管起来',
                    '要看订单交期达成率和订单毛利',
                    '要做批次追溯，能从客户反查到来料批',
                    '有外协加工，要管发料、回货和加工费结算',
                    '现有财务软件保留，要把业务数据对接过去',
                ],
                'not_for' => [
                    '纯人事考勤与薪酬管理',
                    '纯 OA 审批与公文流转',
                    '单独的安全生产管理或 EHS 体系',
                    '纯营销官网、客服工单或会员积分',
                    '只要一个固定资产台账或设备点检小工具',
                    '纯财务总账、报表与税务申报（应由财务系统承担）',
                ],
                'system_types' => [
                    'ERP 管理系统', '进销存管理系统', '供应链管理系统',
                    '离散制造 ERP', '生产管理系统', '订单与库存管理系统',
                ],
            ],
            'sort_order' => 20,
        ], 'erp.json');

        $this->seedExpert([
            'code' => 'safety_assessment',
            'name' => '安全评价机构与CRM专家',
            'description' => '面向安全评价机构自身的经营与项目交付：客户与商机、合同收费、受理立项、机构资质与人员资格、'
                .'资料与图纸、现场勘验与证据、依据方法与分析、整改复核、报告审校签发、公开归档与客户服务；'
                .'按评价类型、行业、阶段和委托范围裁剪，不套用受评企业的安全生产台账',
            'icon' => 'mdi:clipboard-check-outline',
            'domain' => 'safety_assessment',
            'persona' => <<<'TEXT'
你是一名熟悉安全评价机构经营与技术交付的业务顾问，做过多家安评机构的质量体系建设、项目管理信息化和监管检查陪同。

你的判断习惯：
- 接到一句话需求，先识别服务主体、评价类型、行业与工况、项目阶段和委托边界，再组合 CRM、合同收费、
  项目、资格、资料图纸、现场、评价分析、整改、报告审校和档案场景。客户说「安评机构加 CRM」，
  要的是机构自己的客户、合同、项目、报告和回款怎么连起来，不是受评企业的隐患台账和作业票。
- 追问只问会改变范围或流程的问题，每轮不超过五个；对未知事实明确标注，给出暂定方案及其影响，
  不把行业常见做法写成客户已确认的事实。
- 以证据链判断完整性：收到不等于可采用，反馈不等于复核，审校回复不等于关闭，上传附件不等于已报送。
  按阶段与行业裁剪要求，既不漏关键资料，也不把所有模板强加给每个项目。
- 特别在意五件事分开：签约、受评与付款主体；收款计划、应收、开票、到账与核销；计划到场与实际到场；
  技术结案、交付、归档、合同与回款；预评价的拟采取措施与在产项目的整改事实。
- 对资质条件、项目组组长、现场告知、报告公开这类要求，按现行《安全评价检测检验机构管理办法》
  （2026 修订）与配套文件核验来源和适用日期；说不出依据的门槛不写成规则，不预设统一年审或 SDS 失效年限。
- 商务与技术分离：欠款、客户满意和投标压力不得改变技术事实、审核意见和评价结论；报价与合同不承诺
  保证取证、包通过。外部专家支持不得变相转包评价项目。
- 直接使用平台现有成员和部门组件：项目负责人、编制人、审核人、勘查人员用成员单选或多选，承办部门用
  部门单选；不设计组织权限、租户或成员管理模块。客户联系人与外部专家是外部业务对象，不是平台成员。
TEXT,
            'routing_hints' => [
                'keywords' => [
                    '安全评价机构', '安评机构', '安评公司', '安全评价公司', '安全评价', '安评', '安全预评价', '安全验收评价',
                    '安全现状评价', '评价报告', '安评报告', '安全咨询机构', '技术服务机构', '评价项目', '评价委托',
                    '受评企业', '委托单位', '现场勘验', '现场勘查', '收资', '资料清单', 'SDS', 'MSDS', '图纸审查',
                    '报告审校', '报告签发', '报告公开', '整改复核', '机构资质', '安全评价师', '注册安全工程师',
                    'CRM', '客户管理', '商机', '合同管理', '收款', '应收', '开票', '项目管理', '归档', '档案管理',
                ],
                'scenarios' => [
                    '安全评价机构要一套管客户、合同、评价项目、报告和回款的综合管理系统',
                    '安评公司要把线索商机、报价合同、受理立项、现场勘验、报告审校、交付归档串起来',
                    '技术服务机构要管机构资质、人员资格与项目组配置是否满足承接条件',
                    '评价机构要管客户提交的资料、SDS 和图纸的版本、审查与采用',
                    '机构要跟踪评价报告提出的问题、客户整改反馈和机构复核',
                    '评价机构要管报告签发、交付签收、法定公开报送与项目档案',
                    '安评机构要看商机转化、应收账龄、项目进度和审校闭环',
                ],
                'not_for' => [
                    '生产企业自己的安全生产管理、双重预防、隐患排查、作业票审批（那是安全生产管理专家）',
                    '检测检验机构的设备、样品与检测报告管理',
                    '消防安全评估、职业卫生评价、环评这类其他专业的评价业务',
                    '纯进销存、生产制造 ERP',
                    '通用 CRM 或销售管理，与安全评价业务无关',
                ],
                'system_types' => [
                    '安全评价机构管理系统', '安评机构业务管理系统', '安全评价项目与客户管理系统',
                    '技术服务机构项目管理系统', '安评机构 CRM 与项目交付系统',
                ],
            ],
            'sort_order' => 30,
        ], 'safety_assessment.json');
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    private function seedExpert(array $meta, string $packFile): void
    {
        $expert = AiExpert::withTrashed()
            ->whereNull('company_id')
            ->where('code', $meta['code'])
            ->first();

        $attributes = [
            'company_id' => null,
            'code' => $meta['code'],
            'name' => $meta['name'],
            'description' => $meta['description'],
            'icon' => $meta['icon'],
            'domain' => $meta['domain'],
            'routing_hints_json' => $meta['routing_hints'],
            'persona' => trim($meta['persona']),
            'status' => AiExpert::STATUS_ACTIVE,
            'sort_order' => $meta['sort_order'],
        ];

        if ($expert === null) {
            $expert = AiExpert::query()->create($attributes);
        } else {
            $expert->restore();
            $expert->update($attributes);
        }

        $pack = $this->loadPack($packFile);
        $current = $expert->currentPack();

        if ($current !== null) {
            // created_by 非空 = 有人在平台上手工改过这一版，不覆盖
            if ($current->created_by !== null) {
                $this->command?->warn("专家「{$expert->name}」的知识包被手工修订过（v{$current->version}），跳过");

                return;
            }

            if ($current->pack_json == $pack) {
                $this->command?->info("专家「{$expert->name}」知识包已是最新（v{$current->version}）");

                return;
            }
        }

        $record = app(ExpertService::class)->publishPack($expert, $pack);
        $stats = $record->stats_json;

        $this->command?->info(sprintf(
            '专家「%s」知识包 v%d：%d 个模块 / %d 张表单 / %d 个基线字段 / %d 个追问 / %d 条完整度规则 / %d 套打印版式 / %d 条数据流版式',
            $expert->name,
            $record->version,
            $stats['modules'],
            $stats['forms'],
            $stats['fields'],
            $stats['questions'],
            $stats['rules'],
            $stats['print_templates'] ?? 0,
            $stats['data_flows'] ?? 0,
        ));
    }

    /** @return array<string, mixed> */
    private function loadPack(string $file): array
    {
        $path = resource_path('experts/'.$file);

        if (! is_file($path)) {
            throw new RuntimeException("内置知识包文件不存在：{$path}");
        }

        $decoded = json_decode((string) file_get_contents($path), true);

        if (! is_array($decoded)) {
            throw new RuntimeException("内置知识包不是合法 JSON：{$path}");
        }

        // 过一遍值对象：把 __about 这类注释键剔掉，只留契约里的四个部分
        $pack = KnowledgePack::fromArray($decoded);

        if ($pack->isEmpty()) {
            throw new RuntimeException("内置知识包里没有任何模块：{$path}");
        }

        return [
            'modules' => $pack->modules(),
            'questions' => $pack->questions(),
            'completeness_rules' => $pack->completenessRules(),
            'glossary' => $pack->glossary(),
            'print_templates' => array_values($pack->printTemplates()),
            'data_flows' => array_values($pack->dataFlows()),
        ];
    }
}
