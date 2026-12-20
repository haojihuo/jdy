<?php

namespace Tests\Unit;

use App\Domain\CapabilityFit\CapabilityCatalog;
use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Chat\CapabilityAnswer;
use App\Domain\Generation\Contract\FieldNormalizer;
use App\Domain\Generation\Contract\FormDocumentFactory;
use App\Domain\Generation\Modify\CapabilityGaps;
use App\Domain\Generation\Modify\ChangeDiff;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * H3（2026-12-20）：AI 的几处错误说法改准 —— 扫码分「扫码看 / 扫码填」、回写原单据能做、审批消息自动发、
 * 拍照识别用 AI 小工具、能力清单不再把 OCR / 回写 / 审批通知列成做不到、提醒补步骤和免费版说明。
 */
class H3CapabilitySayingsTest extends TestCase
{
    /** @return array<string, array{string, string}> */
    public static function asks(): array
    {
        return [
            '扫码看证书' => ['扫码看证书详情', CapabilityGaps::SCAN],
            '扫码获取清单' => ['扫二维码获取设备详细清单', CapabilityGaps::SCAN],
            '回写状态' => ['能不能回写状态到原单据', CapabilityGaps::WRITE_BACK],
            '状态改回原单' => ['整改完把状态改回原来的巡检单', CapabilityGaps::WRITE_BACK],
            '扣库存' => ['出库单审批通过后自动扣库存', CapabilityGaps::WRITE_BACK],
            '审批完通知' => ['审批完了会通知吗', CapabilityGaps::APPROVAL_NOTICE],
            '轮到我审批' => ['轮到我审批的时候会提醒我吗', CapabilityGaps::APPROVAL_NOTICE],
            '审批超时' => ['审批超时能提醒吗', CapabilityGaps::APPROVAL_NOTICE],
            '领导几天不批' => ['领导几天不批能自动提醒吗', CapabilityGaps::APPROVAL_NOTICE],
            'OCR 证书' => ['OCR 能识别证书吗', CapabilityGaps::OCR],
            '语音输入' => ['能语音输入吗', CapabilityGaps::VOICE],
            '说话填' => ['备注能不能说话填', CapabilityGaps::VOICE],
            '拍照识别铭牌' => ['拍照自动识别设备铭牌', CapabilityGaps::OCR],
        ];
    }

    #[DataProvider('asks')]
    public function test_new_topics_are_recognised(string $said, string $kind): void
    {
        $this->assertContains($kind, CapabilityGaps::requested($said));
    }

    /** @return array<string, array{string, string}> 不该认成新能力的话 */
    public static function notAsks(): array
    {
        return [
            '到期提醒不是审批' => ['合同到期前三天提醒负责人', CapabilityGaps::APPROVAL_NOTICE],
            '批量导入' => ['批量导入之后通知我', CapabilityGaps::APPROVAL_NOTICE],
            '普通照片项' => ['加一个现场照片', CapabilityGaps::OCR],
            '语音电话不是语音输入' => ['超时了给我打个语音电话', CapabilityGaps::VOICE],
            '生成单据不是回写' => ['整改单审批通过后自动生成复查单', CapabilityGaps::WRITE_BACK],
            '扫码报修不是看' => ['业主能不能自己扫个码就报修', CapabilityGaps::OCR],
        ];
    }

    #[DataProvider('notAsks')]
    public function test_plain_words_are_not_new_topics(string $said, string $kind): void
    {
        $this->assertNotContains($kind, CapabilityGaps::requested($said));
    }

    public function test_approval_reminder_is_not_a_date_reminder(): void
    {
        $this->assertSame([CapabilityGaps::APPROVAL_NOTICE], array_values(array_intersect(CapabilityGaps::requested('审批通过后提醒申请人'), [CapabilityGaps::REMINDER, CapabilityGaps::APPROVAL_NOTICE])));
        // 话里有日期提醒的说法，两样都算
        $both = CapabilityGaps::requested('审批通过后提醒申请人，合同到期前三天也提醒一下');
        $this->assertContains(CapabilityGaps::REMINDER, $both);
        $this->assertContains(CapabilityGaps::APPROVAL_NOTICE, $both);
    }

    public function test_scan_to_view_and_scan_to_fill_are_told_apart(): void
    {
        $this->assertTrue(CapabilityGaps::scanToView('扫码看证书详情'));
        $this->assertTrue(CapabilityGaps::scanToView('扫码获取证书详细内容'));
        $this->assertTrue(CapabilityGaps::scanToView('扫设备上的码看设备清单'));
        $this->assertFalse(CapabilityGaps::scanToView('在店里扫码填巡检'));
        $this->assertFalse(CapabilityGaps::scanToView('业主能不能自己扫个码就报修'));

        $view = CapabilityGaps::explain(CapabilityGaps::SCAN, self::bp(), '扫码看证书详情');
        $this->assertStringContainsString('查看数据', $view);
        $this->assertStringContainsString('一物一码', $view);
        $this->assertStringContainsString('登录本企业账号', $view);
        $this->assertStringContainsString('新增的记录不会自动出码', $view);
        $this->assertStringNotContainsString('表单编辑', $view);

        $fill = CapabilityGaps::explain(CapabilityGaps::SCAN, self::bp(), '在店里扫码填巡检');
        $this->assertStringContainsString('表单编辑', $fill);
        $this->assertStringNotContainsString('查看数据', $fill);

        $both = CapabilityGaps::explain(CapabilityGaps::SCAN, self::bp(), '扫码看设备信息，也能扫码报修');
        $this->assertStringContainsString('查看数据', $both);
        $this->assertStringContainsString('表单编辑', $both);
    }

    public function test_answers_say_what_the_platform_really_does(): void
    {
        $bp = self::bp();

        $scan = CapabilityAnswer::reply('扫码能看证书详情吗？', $bp);
        $this->assertStringContainsString('查看数据', $scan);
        $this->assertStringNotContainsString('扫码填单', $scan);

        $wb = CapabilityAnswer::reply('能不能回写状态到原单据？', $bp);
        $this->assertStringContainsString('回写到原单据：能做', $wb);
        $this->assertStringContainsString('对话里', $wb);
        $this->assertStringContainsString('可以吗', $wb);

        $stock = CapabilityAnswer::reply('出库后能自动扣库存吗？', $bp);
        $this->assertStringContainsString('跨表加减做不到', $stock);
        $this->assertStringNotContainsString('回写到原单据：能做', $stock);

        $notice = CapabilityAnswer::reply('审批完了会通知吗？', $bp);
        $this->assertStringContainsString('不用配', $notice);
        $this->assertStringContainsString('站内信', $notice);
        $this->assertStringContainsString('「审批」节点本身没有超时提醒', $notice);
        $this->assertStringNotContainsString('自动发外部通知做不到', $notice);

        $ocr = CapabilityAnswer::reply('OCR 能识别证书吗？', $bp);
        $this->assertStringContainsString('能做，用 AI 小工具', $ocr);
        $this->assertStringContainsString('AI小工具设置', $ocr);

        $remind = CapabilityAnswer::reply('快到期了能提前提醒吗？', $bp);
        $this->assertStringContainsString('免费版没有消息推送', $remind);
        $this->assertStringContainsString('成员项', $remind);
        $this->assertStringContainsString('重新保存一次', $remind);

        $unhandled = CapabilityAnswer::reply('超过一天没人处理的能提醒吗？', $bp);
        $this->assertStringNotContainsString('审批也没有超时自动提醒', $unhandled);
        $this->assertStringContainsString('「告知确认」「下发办理」', $unhandled);

        $voice = CapabilityAnswer::reply('能语音输入吗？', $bp);
        $this->assertStringContainsString('语音输入：能做', $voice);
        $this->assertStringContainsString('单行、多行文字项', $voice);
        $this->assertStringNotContainsString('没有打开这个开关的地方', $voice);

        foreach (['能语音输入吗？', '扫码能看证书详情吗？', '能不能回写状态到原单据？', '审批完了会通知吗？', 'OCR 能识别证书吗？'] as $q) {
            $this->assertTrue(CapabilityAnswer::isQuestion($q, $bp), $q);
        }
    }

    public function test_unmet_after_an_edit(): void
    {
        $bp = self::bp();
        $none = ChangeDiff::between($bp, $bp);

        // 系统里有审批：审批消息自动发，不算没做到；问审批节点超时才说
        $this->assertSame([], array_values(array_filter(CapabilityGaps::unmet('审批完了通知申请人', $none, $bp), static fn (array $g): bool => $g['kind'] === CapabilityGaps::APPROVAL_NOTICE)));
        $timeout = array_values(array_filter(CapabilityGaps::unmet('审批超过一天没批要提醒', $none, $bp), static fn (array $g): bool => $g['kind'] === CapabilityGaps::APPROVAL_NOTICE));
        $this->assertCount(1, $timeout);

        $wb = array_values(array_filter(CapabilityGaps::unmet('审批通过后把状态回写到原单据', $none, $bp), static fn (array $g): bool => $g['kind'] === CapabilityGaps::WRITE_BACK));
        $this->assertCount(1, $wb);
        $this->assertStringContainsString('这个能做', $wb[0]['text']);

        $this->assertCount(1, array_filter(CapabilityGaps::unmet('备注开语音输入', $none, $bp), static fn (array $g): bool => $g['kind'] === CapabilityGaps::VOICE));
        $voiced = $bp->with('forms', ['frm_check' => FormDocumentFactory::make('巡检单', array_map(static function (array $f): array {
            if ($f['label'] === '处理状态') {
                $f['specialSettings'] = [...(array) ($f['specialSettings'] ?? []), 'voiceInput' => true];
            }

            return $f;
        }, $bp->fields('frm_check')))]);
        $this->assertSame([], array_values(array_filter(CapabilityGaps::unmet('处理状态开语音输入', ChangeDiff::between($bp, $voiced), $voiced), static fn (array $g): bool => $g['kind'] === CapabilityGaps::VOICE)));

        $reminder = CapabilityGaps::explain(CapabilityGaps::REMINDER, $bp, '快到期提醒我');
        $this->assertStringContainsString('免费版没有消息推送', $reminder);
        $this->assertStringContainsString('重新保存一次', $reminder);
    }

    public function test_catalog_no_longer_lists_what_the_platform_can_do_as_impossible(): void
    {
        $text = CapabilityCatalog::text();
        $this->assertStringNotContainsString('审批结果自动回写到别的表单', $text);
        $this->assertStringNotContainsString('审批完成后自动发外部通知', $text);
        $this->assertDoesNotMatchRegularExpression('/做不到（unsupported）：[^\n]*OCR 识别、/u', $text);
        $this->assertStringContainsString('单据生成规则', $text);
        $this->assertStringContainsString('回写来源单据', $text);
        $this->assertStringContainsString('AI 小工具', $text);
        $this->assertStringContainsString('查看数据', $text);
        $this->assertStringContainsString('跨表加减', $text);
    }

    private static function bp(): Blueprint
    {
        $form = (new FieldNormalizer)->normalize([
            ['key' => 'name', 'label' => '设备名称', 'type' => 'input_text'],
            ['key' => 'due', 'label' => '到期日期', 'type' => 'date_time'],
            ['key' => 'status', 'label' => '处理状态', 'type' => 'input_text'],
        ])['fields'];

        return Blueprint::fromArray([
            'app' => ['name' => '设备管理'],
            'columns' => [
                ['key' => 'grp', 'name' => '设备', 'node_type' => 'group', 'parent_key' => null],
                ['key' => 'frm_check', 'name' => '巡检单', 'node_type' => 'flow_form', 'parent_key' => 'grp'],
            ],
        ])->with('forms', [
            'frm_check' => FormDocumentFactory::make('巡检单', $form),
        ])->with('approval_flows', [[
            '__columnKey' => 'frm_check', 'form_name' => '巡检单', 'pattern_code' => 'one_level', 'params' => [],
            'flow' => ['nodes' => [['id' => 'appr_1', 'type' => 'approval', 'name' => '主管审批',
                'approver' => ['mode' => 'deptHead']]], 'settings' => []],
        ]]);
    }
}
