<?php

namespace Database\Seeders;

use App\Models\SurveyTemplate;
use App\Survey\QuestionType;
use App\Survey\SchemaNormalizer;
use Illuminate\Database\Seeder;

/**
 * 内置模板（company_id = 0）。按 key 幂等：已存在的只更新内容，不改 use_count。
 */
class TemplateSeeder extends Seeder
{
    public function run(): void
    {
        $normalizer = new SchemaNormalizer;
        foreach ($this->templates() as $key => $t) {
            $schema = $normalizer->normalizeSchema($t['schema']);
            $settings = $normalizer->normalizeSettings($t['settings'] ?? []);
            SurveyTemplate::query()->updateOrCreate(
                ['key' => $key],
                [
                    'company_id' => 0,
                    'name' => $t['name'],
                    'category' => $t['category'],
                    'description' => $t['description'],
                    'color' => $schema['theme']['color'],
                    'schema' => $schema,
                    'settings' => $settings,
                    'question_count' => count(array_filter($schema['questions'], fn ($q) => QuestionType::isAnswerable($q['type']))),
                    'creator_id' => 0,
                ],
            );
        }
    }

    // ---------- 小工具 ----------

    /** @param  list<string>  $labels */
    private static function opts(array $labels, ?string $otherLabel = null): array
    {
        $out = [];
        foreach ($labels as $i => $l) {
            $out[] = ['id' => 'o'.($i + 1), 'label' => $l];
        }
        if ($otherLabel !== null) {
            $out[] = ['id' => 'other', 'label' => $otherLabel, 'allowInput' => true];
        }

        return $out;
    }

    /** @param  list<string>  $labels */
    private static function rows(array $labels): array
    {
        $out = [];
        foreach ($labels as $i => $l) {
            $out[] = ['id' => 'r'.($i + 1), 'label' => $l];
        }

        return $out;
    }

    private static function q(string $id, string $type, string $title, array $extra = []): array
    {
        return ['id' => $id, 'type' => $type, 'title' => $title, 'required' => true] + $extra;
    }

    /** @return array<string, array<string, mixed>> */
    private function templates(): array
    {
        $agree = ['非常不满意', '不满意', '一般', '满意', '非常满意'];

        return [
            'csat' => [
                'name' => '客户满意度调查',
                'category' => 'customer',
                'description' => '服务 / 产品满意度、NPS 推荐度与改进建议，适合售后回访与季度调研。',
                'schema' => [
                    'title' => '客户满意度调查',
                    'description' => '感谢您选择我们的产品与服务。本问卷约需 2 分钟，您的反馈将直接用于改进服务质量。',
                    'theme' => ['color' => '#2f6fed'],
                    'questions' => [
                        self::q('q1', QuestionType::RADIO, '您使用我们的产品 / 服务多久了？', ['options' => self::opts(['不到 3 个月', '3～12 个月', '1～3 年', '3 年以上'])]),
                        self::q('q2', QuestionType::MATRIX_RADIO, '请对以下方面进行评价', ['rows' => self::rows(['产品质量', '服务态度', '响应速度', '价格合理性']), 'options' => self::opts($agree)]),
                        self::q('q3', QuestionType::NPS, '您有多大可能把我们推荐给朋友或同事？'),
                        self::q('q4', QuestionType::RATING, '请为本次服务打个总分', ['props' => ['max' => 5, 'icon' => 'star', 'lowLabel' => '很差', 'highLabel' => '很棒']]),
                        self::q('q5', QuestionType::CHECKBOX, '您最希望我们改进哪些方面？（可多选）', ['required' => false, 'options' => self::opts(['产品功能', '售后服务', '交付速度', '价格', '沟通效率'], '其他'), 'props' => ['max' => 3]]),
                        self::q('q6', QuestionType::TEXTAREA, '还有什么想对我们说的？', ['required' => false, 'props' => ['placeholder' => '任何建议或吐槽都欢迎', 'maxLength' => 500]]),
                    ],
                    'ending' => ['message' => '感谢您的宝贵反馈，我们会认真对待每一条建议！'],
                ],
                'settings' => ['limit_per' => 'device'],
            ],

            'event' => [
                'name' => '活动报名表',
                'category' => 'event',
                'description' => '姓名 / 手机 / 场次 / 用餐与交通需求，报名人数可设上限。',
                'schema' => [
                    'title' => '活动报名',
                    'description' => '请填写以下信息完成报名，我们将在活动前一天通过短信提醒您。',
                    'theme' => ['color' => '#f0642e'],
                    'questions' => [
                        self::q('q1', QuestionType::CONTACT, '您的联系方式', ['props' => ['fields' => ['name', 'phone', 'company']]]),
                        self::q('q2', QuestionType::RADIO, '您计划参加哪一场？', ['options' => self::opts(['上午场（9:00–12:00）', '下午场（14:00–17:00）', '全天'])]),
                        self::q('q3', QuestionType::RADIO, '是否需要安排午餐？', ['options' => self::opts(['需要（荤）', '需要（素）', '不需要'])]),
                        self::q('q4', QuestionType::CHECKBOX, '您最感兴趣的环节（可多选）', ['required' => false, 'options' => self::opts(['主题演讲', '案例分享', '圆桌讨论', '自由交流'])]),
                        self::q('q5', QuestionType::TEXT, '随行人数（不含本人）', ['required' => false, 'props' => ['format' => 'number', 'min' => 0, 'max' => 10, 'placeholder' => '0']]),
                        self::q('q6', QuestionType::TEXTAREA, '其他需求或备注', ['required' => false, 'props' => ['maxLength' => 300]]),
                    ],
                    'ending' => ['message' => '报名成功！期待与您相见。'],
                ],
                'settings' => ['limit_per' => 'device', 'max_responses' => 200],
            ],

            'employee' => [
                'name' => '员工敬业度调研',
                'category' => 'hr',
                'description' => '匿名调研：工作体验、团队协作、成长机会、管理反馈，适合季度 / 年度 HR 调研。',
                'schema' => [
                    'title' => '员工敬业度调研',
                    'description' => '本次调研完全匿名，不收集任何可识别身份的信息，请放心填写真实想法。',
                    'theme' => ['color' => '#0ea5a4'],
                    'questions' => [
                        self::q('q1', QuestionType::SELECT, '您所在的部门', ['options' => self::opts(['研发', '产品', '市场', '销售', '运营', '职能支持'], '其他')]),
                        self::q('q2', QuestionType::RADIO, '您在公司的工作年限', ['options' => self::opts(['1 年以内', '1～3 年', '3～5 年', '5 年以上'])]),
                        ['id' => 'pb1', 'type' => QuestionType::PAGEBREAK, 'title' => ''],
                        self::q('q3', QuestionType::MATRIX_RADIO, '请对以下描述表达您的认同程度', [
                            'rows' => self::rows(['我清楚自己的工作目标', '我能获得完成工作所需的资源', '我的意见在团队里会被倾听', '我有机会在工作中学习成长', '我对公司的未来有信心']),
                            'options' => self::opts(['非常不同意', '不同意', '中立', '同意', '非常同意']),
                        ]),
                        self::q('q4', QuestionType::RATING, '整体而言，您对目前的工作满意度', ['props' => ['max' => 10, 'icon' => 'number', 'lowLabel' => '非常不满', 'highLabel' => '非常满意']]),
                        self::q('q5', QuestionType::SORT, '以下哪些因素对您最重要？请拖动排序', ['rows' => self::rows(['薪酬福利', '成长空间', '团队氛围', '工作生活平衡', '工作意义'])]),
                        self::q('q6', QuestionType::TEXTAREA, '如果可以改变一件事，您希望是什么？', ['required' => false, 'props' => ['maxLength' => 500]]),
                    ],
                    'ending' => ['message' => '感谢您的坦诚！调研结果将在汇总后向全员公布。'],
                ],
                'settings' => ['access' => 'login', 'limit_per' => 'user', 'collect_meta' => false],
            ],

            'product' => [
                'name' => '产品使用反馈',
                'category' => 'product',
                'description' => '使用频率、核心功能评分、遇到的问题（带截图上传）与需求建议。',
                'schema' => [
                    'title' => '产品使用反馈',
                    'description' => '您的使用体验是我们迭代的方向。遇到的问题可以直接上传截图。',
                    'theme' => ['color' => '#7c3aed'],
                    'questions' => [
                        self::q('q1', QuestionType::RADIO, '您使用本产品的频率', ['options' => self::opts(['每天', '每周几次', '每月几次', '很少使用'])]),
                        self::q('q2', QuestionType::CHECKBOX, '您主要使用哪些功能？（可多选）', ['options' => self::opts(['数据看板', '表单填报', '审批流程', '报表导出', '移动端'], '其他')]),
                        self::q('q3', QuestionType::MATRIX_RADIO, '请为以下方面打分', ['rows' => self::rows(['易用性', '稳定性', '响应速度', '界面美观']), 'options' => self::opts(['1 分', '2 分', '3 分', '4 分', '5 分'])]),
                        self::q('q4', QuestionType::RADIO, '最近一个月是否遇到过问题？', ['options' => self::opts(['是', '否']), 'logic' => ['jumps' => [['optionId' => 'o2', 'to' => 'q7']]]]),
                        self::q('q5', QuestionType::TEXTAREA, '请描述您遇到的问题', ['props' => ['placeholder' => '什么操作、出现了什么现象', 'maxLength' => 1000]]),
                        self::q('q6', QuestionType::FILE, '相关截图（可选）', ['required' => false, 'props' => ['maxCount' => 3, 'maxSizeMb' => 5, 'accept' => 'image']]),
                        self::q('q7', QuestionType::NPS, '您向同行推荐本产品的可能性'),
                        self::q('q8', QuestionType::TEXTAREA, '您最希望我们新增或改进的功能', ['required' => false, 'props' => ['maxLength' => 500]]),
                    ],
                    'ending' => ['message' => '已收到您的反馈，产品团队会逐条查看。'],
                ],
                'settings' => ['limit_per' => 'none'],
            ],

            'safety' => [
                'name' => '安全培训考试',
                'category' => 'training',
                'description' => '考试模式：限时 15 分钟、自动判分、交卷后显示成绩与解析；含单选 / 多选 / 判断 / 填空，按员工登录限考一次。',
                'schema' => [
                    'title' => '安全生产培训考试',
                    'description' => "请根据本次培训内容独立作答。\n开始后计时 15 分钟，到时自动交卷；60 分及格。",
                    'theme' => ['color' => '#dc2626'],
                    'exam' => ['enabled' => true, 'timeLimit' => 15, 'passScore' => 60, 'reveal' => 'answers'],
                    'questions' => [
                        self::q('q1', QuestionType::CONTACT, '请填写您的姓名', ['props' => ['fields' => ['name']]]),
                        self::q('q2', QuestionType::RADIO, '发现电气设备起火，首先应当：', ['options' => self::opts(['用水扑救', '切断电源后用干粉灭火器扑救', '立即逃离不作处理', '用湿毛巾覆盖']),
                            'exam' => ['score' => 20, 'answer' => 'o2', 'explanation' => '带电设备起火严禁用水，应先断电，再用干粉或二氧化碳灭火器扑救。']]),
                        self::q('q3', QuestionType::CHECKBOX, '进入受限空间作业前必须做到（多选）：', ['options' => self::opts(['办理作业许可', '气体检测合格', '设专人监护', '佩戴防护用品', '可以单人进入']),
                            'exam' => ['score' => 20, 'answer' => ['o1', 'o2', 'o3', 'o4'], 'partial' => true, 'explanation' => '受限空间作业必须「先通风、再检测、后作业」，并设专人监护，严禁单人进入。少选得一半分。']]),
                        self::q('q4', QuestionType::RADIO, '安全帽的有效使用期（塑料材质）一般不超过：', ['options' => self::opts(['1 年', '2 年', '30 个月', '5 年']),
                            'exam' => ['score' => 20, 'answer' => 'o3', 'explanation' => '塑料安全帽有效期一般不超过 30 个月（两年半）。']]),
                        self::q('q5', QuestionType::JUDGE, '「三违」指的是违章指挥、违章作业和违反劳动纪律。', ['options' => self::opts(['正确', '错误']),
                            'exam' => ['score' => 20, 'answer' => 'o1']]),
                        self::q('q6', QuestionType::BLANK, '火警电话是＿＿，急救电话是＿＿。', ['rows' => self::rows(['火警电话', '急救电话']), 'props' => ['placeholder' => '填写号码'],
                            'exam' => ['score' => 20, 'answer' => ['r1' => ['119'], 'r2' => ['120']], 'partial' => true]]),
                        self::q('q7', QuestionType::TEXTAREA, '您还希望增加哪些培训内容？', ['required' => false, 'props' => ['maxLength' => 300]]),
                    ],
                    'ending' => ['message' => '试卷已提交，感谢参与。安全无小事！'],
                ],
                'settings' => ['access' => 'login', 'limit_per' => 'user'],
            ],

            'onboarding' => [
                'name' => '新员工入职登记',
                'category' => 'hr',
                'description' => '入职信息采集：多项填空、数字、量表、手写签名确认，适合 HR 入职当天扫码填写。',
                'schema' => [
                    'title' => '新员工入职登记表',
                    'description' => '欢迎加入！请如实填写以下信息，提交后由人事部门存档。',
                    'theme' => ['color' => '#2f6fed'],
                    'questions' => [
                        self::q('q1', QuestionType::CONTACT, '基本信息', ['props' => ['fields' => ['name', 'phone', 'email']]]),
                        self::q('q2', QuestionType::SELECT, '入职部门', ['options' => self::opts(['研发', '产品', '销售', '市场', '人事行政', '财务'], '其他')]),
                        self::q('q3', QuestionType::NUMBER, '相关工作年限', ['props' => ['min' => 0, 'max' => 50, 'step' => 1, 'unit' => '年']]),
                        self::q('q4', QuestionType::BLANK, '紧急联系人', ['rows' => self::rows(['姓名', '关系', '电话'])]),
                        self::q('q5', QuestionType::SCALE, '我对公司的规章制度已经有清楚的了解', ['options' => self::opts(['非常不同意', '不同意', '一般', '同意', '非常同意'])]),
                        self::q('q6', QuestionType::SIGNATURE, '本人确认以上信息真实有效（请手写签名）', ['props' => ['hint' => '在框内手写签名']]),
                    ],
                    'ending' => ['message' => '登记完成，祝您工作愉快！'],
                ],
                'settings' => ['limit_per' => 'device'],
            ],

            'opinion' => [
                'name' => '意见征集表',
                'category' => 'general',
                'description' => '通用意见征集：类别、具体建议、紧急程度、是否愿意被回访。',
                'schema' => [
                    'title' => '意见征集',
                    'description' => '欢迎提出您的意见与建议，我们会逐条查看并反馈处理结果。',
                    'theme' => ['color' => '#16a34a'],
                    'questions' => [
                        self::q('q1', QuestionType::SELECT, '意见类别', ['options' => self::opts(['制度流程', '工作环境', '福利待遇', '信息系统', '对外服务'], '其他')]),
                        self::q('q2', QuestionType::TEXTAREA, '您的具体意见或建议', ['props' => ['placeholder' => '请尽量描述具体场景和期望的改变', 'maxLength' => 2000]]),
                        self::q('q3', QuestionType::SLIDER, '您认为这件事的紧急程度', ['props' => ['min' => 0, 'max' => 10, 'step' => 1, 'unit' => '分']]),
                        self::q('q4', QuestionType::DATE, '您大约是什么时候遇到相关情况的？', ['required' => false]),
                        self::q('q5', QuestionType::RADIO, '是否愿意接受我们的回访？', ['options' => self::opts(['愿意', '不愿意']), 'logic' => ['jumps' => [['optionId' => 'o2', 'to' => '__end']]]]),
                        self::q('q6', QuestionType::CONTACT, '请留下联系方式', ['props' => ['fields' => ['name', 'phone']], 'logic' => ['show' => ['qid' => 'q5', 'values' => ['o1']]]]),
                    ],
                    'ending' => ['message' => '已收到，感谢您的建议！'],
                ],
                'settings' => ['limit_per' => 'none'],
            ],
        ];
    }
}
