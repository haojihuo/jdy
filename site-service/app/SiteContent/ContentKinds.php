<?php

namespace App\SiteContent;

/**
 * 开通官网时一键创建的 5 张表单（契约 28 S5「内容开通」）：新闻 / 案例 / 项目公示 / 资质证书 / 官网线索。
 *
 * 字段 id = code（f_*，固定、可预期），这样：
 *   - 区块 source.map 的建议值（slot_map）直接可用（S1-接口 §2：map 的值 = 表单字段 id；键同时给 S2 区块 item_fields 的名字，如公示的 name）；
 *   - 留言表单 lead_form.map（name phone company email need message source）直接可用；
 *   - 「已发布」筛选统一用 f_publish = 是（source.filter）。
 * 表单定义文档的形状与 ai-service FormDocumentFactory / FieldDefaults 一致（POST /api/v1/forms/designer/definitions 现有接口）。
 */
final class ContentKinds
{
    public const KEYS = ['news', 'cases', 'disclosure', 'certs', 'leads'];

    private const TYPE_LABELS = [
        'input_text' => '单行文本', 'textarea' => '多行文本', 'date_time' => '日期时间', 'select' => '下拉框', 'radio' => '单选按钮组',
        'image_upload' => '图片', 'attachment' => '附件', 'rich_text' => '富文本',
    ];

    private const SPANS = [
        'input_text' => '1/3', 'textarea' => 'full', 'date_time' => '1/3', 'select' => '1/3', 'radio' => '1/3',
        'image_upload' => '1/3', 'attachment' => '1/3', 'rich_text' => 'full',
    ];

    /** @return array<string, array{title: string, form: string, fields: list<array<string, mixed>>, section: string, slot_map: array<string, string>, filter: list<array<string, string>>, sort: array<string, string>|null}> */
    public static function all(): array
    {
        $publish = ['f_publish', '是否发布', 'radio', false, ['options' => ['是', '否'], 'default' => '是']];

        return [
            'news' => [
                'title' => '新闻',
                'form' => '官网新闻',
                'fields' => self::fields([
                    ['f_title', '标题', 'input_text', true, ['max' => 100]],
                    ['f_date', '发布日期', 'date_time', false, []],
                    ['f_category', '分类', 'select', false, ['options' => ['公司新闻', '行业资讯', '通知公告']]],
                    ['f_cover', '封面图', 'image_upload', false, ['max_count' => 1]],
                    ['f_summary', '摘要', 'textarea', false, []],
                    ['f_body', '正文', 'rich_text', false, []],
                    $publish,
                ]),
                'section' => 'news_list',
                'slot_map' => ['title' => 'f_title', 'date' => 'f_date', 'category' => 'f_category', 'image' => 'f_cover', 'summary' => 'f_summary', 'body' => 'f_body'],
                'filter' => [['field' => 'f_publish', 'op' => 'eq', 'value' => '是']],
                'sort' => ['field' => 'f_date', 'order' => 'desc'],
            ],
            'cases' => [
                'title' => '案例',
                'form' => '官网案例',
                'fields' => self::fields([
                    ['f_title', '案例名称', 'input_text', true, ['max' => 100]],
                    ['f_client', '客户名称', 'input_text', false, ['max' => 100]],
                    ['f_category', '服务类别', 'input_text', false, ['max' => 50]],
                    ['f_date', '完成时间', 'date_time', false, []],
                    ['f_cover', '封面图', 'image_upload', false, ['max_count' => 1]],
                    ['f_logo', '客户 logo', 'image_upload', false, ['max_count' => 1]],
                    ['f_summary', '简介', 'textarea', false, []],
                    ['f_body', '详情', 'rich_text', false, []],
                    $publish,
                ]),
                'section' => 'case_wall',
                'slot_map' => ['title' => 'f_title', 'client' => 'f_client', 'category' => 'f_category', 'tag' => 'f_category', 'date' => 'f_date', 'image' => 'f_cover', 'logo' => 'f_logo', 'summary' => 'f_summary', 'body' => 'f_body'],
                'filter' => [['field' => 'f_publish', 'op' => 'eq', 'value' => '是']],
                'sort' => ['field' => 'f_date', 'order' => 'desc'],
            ],
            'disclosure' => [
                'title' => '项目公示',
                'form' => '官网项目公示',
                'fields' => self::fields([
                    ['f_title', '项目名称', 'input_text', true, ['max' => 100]],
                    ['f_client', '委托单位', 'input_text', false, ['max' => 100]],
                    ['f_category', '服务类别', 'input_text', false, ['max' => 50]],
                    ['f_date', '完成时间', 'date_time', false, []],
                    ['f_report_no', '报告编号', 'input_text', false, ['max' => 50]],
                    ['f_file', '公示文件', 'attachment', false, ['max_count' => 3]],
                    $publish,
                ]),
                'section' => 'disclosure',
                'slot_map' => ['name' => 'f_title', 'title' => 'f_title', 'client' => 'f_client', 'category' => 'f_category', 'date' => 'f_date', 'report_no' => 'f_report_no', 'file' => 'f_file'],
                'filter' => [['field' => 'f_publish', 'op' => 'eq', 'value' => '是']],
                'sort' => ['field' => 'f_date', 'order' => 'desc'],
            ],
            'certs' => [
                'title' => '资质证书',
                'form' => '官网资质证书',
                'fields' => self::fields([
                    ['f_title', '证书名称', 'input_text', true, ['max' => 100]],
                    ['f_cert_no', '证书编号', 'input_text', false, ['max' => 64]],
                    ['f_issuer', '发证机关', 'input_text', false, ['max' => 100]],
                    ['f_date', '发证日期', 'date_time', false, []],
                    ['f_expire', '有效期至', 'date_time', false, []],
                    ['f_image', '证书图片', 'image_upload', false, ['max_count' => 1]],
                    $publish,
                ]),
                'section' => 'certificates',
                'slot_map' => ['title' => 'f_title', 'number' => 'f_cert_no', 'issuer' => 'f_issuer', 'date' => 'f_date', 'image' => 'f_image'],
                'filter' => [['field' => 'f_publish', 'op' => 'eq', 'value' => '是']],
                'sort' => ['field' => 'f_date', 'order' => 'desc'],
            ],
            'leads' => [
                'title' => '官网线索',
                'form' => '官网线索',
                'fields' => self::fields([
                    ['f_name', '姓名', 'input_text', false, ['max' => 50]],
                    ['f_phone', '电话', 'input_text', false, ['max' => 30]],
                    ['f_company', '公司', 'input_text', false, ['max' => 100]],
                    ['f_email', '邮箱', 'input_text', false, ['max' => 100]],
                    ['f_need', '需求', 'textarea', false, []],
                    ['f_message', '留言', 'textarea', false, []],
                    ['f_source', '来源', 'input_text', false, ['max' => 100, 'default' => '官网']],
                    ['f_status', '跟进状态', 'select', false, ['options' => ['新线索', '跟进中', '已转化', '无效'], 'default' => '新线索']],
                ]),
                // 留言表单（S1 lead_form.map）
                'section' => 'lead_form',
                'slot_map' => ['name' => 'f_name', 'phone' => 'f_phone', 'company' => 'f_company', 'email' => 'f_email', 'need' => 'f_need', 'message' => 'f_message', 'source' => 'f_source'],
                'filter' => [],
                'sort' => null,
            ],
        ];
    }

    public static function title(string $kind): string
    {
        return self::all()[$kind]['title'] ?? $kind;
    }

    /** POST /api/v1/forms/designer/definitions 的 schema 文档（{formSchema, fieldSchema, runtimeState}） */
    public static function document(string $kind): array
    {
        $k = self::all()[$kind];

        return [
            'formSchema' => [
                'title' => $k['form'],
                'layoutMode' => 'triple',
                'hiddenFieldPolicy' => 'recompute_on_hidden',
                'frontendCache' => false,
                'buttonConfig' => ['submit' => true, 'draft' => true],
                'externalStyle' => 'default',
                'frontendEvents' => 'default',
                'fieldCodeSeq' => 0,
            ],
            'fieldSchema' => $k['fields'],
            'runtimeState' => ['selectedFieldId' => null, 'visibleFieldCount' => count($k['fields'])],
        ];
    }

    /**
     * @param  list<array{0: string, 1: string, 2: string, 3: bool, 4: array<string, mixed>}>  $defs
     * @return list<array<string, mixed>>
     */
    private static function fields(array $defs): array
    {
        $out = [];
        foreach ($defs as $i => [$id, $label, $type, $required, $opt]) {
            $out[] = [
                'id' => $id,
                'parentId' => null,
                'order' => $i + 1,
                'code' => $id,
                'label' => $label,
                'type' => $type,
                'typeLabel' => self::TYPE_LABELS[$type],
                'layoutSpan' => self::SPANS[$type],
                'effectiveSpan' => self::SPANS[$type],
                'layoutSpanCustomized' => false,
                'required' => $required,
                'readonly' => false,
                'visible' => true,
                'description' => '',
                'subformWidth' => 'standard',
                'tabId' => null,
                'specialSettings' => self::settings($type, $opt),
            ];
        }

        return $out;
    }

    /** specialSettings：键名与 ai-service FieldDefaults（= 前端设计器 schema-state.ts）逐键一致 */
    private static function settings(string $type, array $opt): array
    {
        $palette = ['#ef4444', '#f59e0b', '#22c55e', '#2080f0', '#8b5cf6', '#ec4899', '#14b8a6'];
        $options = [];
        foreach ((array) ($opt['options'] ?? []) as $i => $label) {
            $options[] = ['label' => (string) $label, 'color' => $palette[$i % count($palette)]];
        }
        $def = ['defaultMode' => 'custom', 'defaultValue' => (string) ($opt['default'] ?? ''), 'defaultLinkage' => null, 'defaultFormulaText' => ''];

        return match ($type) {
            'input_text' => ['placeholder' => '请输入', 'maxLength' => (int) ($opt['max'] ?? 50), 'formulaText' => '', 'formulaMode' => 'auto'] + $def,
            'textarea' => ['placeholder' => '请输入', 'rows' => 4] + $def,
            'date_time' => ['format' => 'YYYY-MM-DD', 'placeholder' => '请选择日期', 'allowWeekdaysOnly' => false, 'enableMinTime' => false,
                'enableMaxTime' => false, 'defaultCurrentTime' => false, 'formulaText' => '', 'formulaMode' => 'auto'] + $def,
            'select' => ['placeholder' => '请选择', 'sourceMode' => 'custom', 'enableOptionColor' => true, 'options' => $options] + $def,
            'radio' => ['direction' => 'horizontal', 'enableOptionColor' => false, 'options' => $options] + $def,
            'image_upload' => ['placeholder' => '上传图片', 'maxCount' => (int) ($opt['max_count'] ?? 9), 'maxSizeMB' => 10,
                'allowedTypes' => '.jpg,.jpeg,.png,.gif,.webp', 'buttonText' => '上传图片', 'displayMode' => 'card', 'enableImageRecognition' => false],
            'attachment' => ['placeholder' => '上传附件', 'maxCount' => (int) ($opt['max_count'] ?? 9), 'maxSizeMB' => 20,
                'allowedTypes' => '.pdf,.doc,.docx,.xls,.xlsx,.zip', 'buttonText' => '上传附件'],
            'rich_text' => ['minHeight' => 240],
            default => [],
        };
    }
}
