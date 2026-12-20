<?php

namespace Tests\Unit;

use App\Domain\Expert\PlainReply;
use Tests\TestCase;

/**
 * 说话层兜底（product/41 第 6 节）：用 2026-12-17 小白实测里 AI 的 10 句反问原文，换完不能再有技术词。
 * 只查词表，不调模型。
 */
class PlainReplyTest extends TestCase
{
    /** 实测第 3 节里带技术词的那 10 次反问（原话） */
    public const REAL_QUESTIONS = [
        '2' => '您是指哪个表单上的哪些字段要改成只能从选项里选、不能手动输入呢？',
        '4' => '您是想让店长能看到整改单上的『整改费用』字段吗？',
        '6' => '您说的『老板要先看』是指哪张表单或哪个页面？',
        '7' => '具体是指哪一步？比如是整改单上的复查记录项、审批流里的老板审批环节，还是别的',
        '8' => '您指的是哪张表单、哪个字段或哪个环节不对？',
        '9' => '请问是哪个表单或哪一步员工看不懂？比如巡检记录、整改单的某个字段，还是审批流程？',
        '12' => '比如店长字段的位置、数据隔离的范围，还是别的？',
        '13' => '是某张表单的字段、审批流程，还是整个系统的结构？',
        '14' => '具体是指哪一块？比如审批流程、表单字段还是驾驶舱',
        '15' => '是哪个表单或页面在手机上用着别扭？字段太挤、按钮点不到，还是审批操作不顺手？',
    ];

    private const BANNED = ['表单', '字段', '控件', '子表单', '审批流', '驾驶舱', '单行文本', '下拉框', '数据隔离', '节点'];

    public function test_the_ten_real_questions_come_out_without_technical_words(): void
    {
        foreach (self::REAL_QUESTIONS as $no => $question) {
            $out = PlainReply::rewrite($question)['text'];

            foreach (self::BANNED as $word) {
                $this->assertStringNotContainsString($word, $out, "第 {$no} 句换完还有「{$word}」：{$out}");
            }
            $this->assertNotSame('', trim($out));
        }

        $this->assertSame('您是指哪张单子上的哪些填写项要改成只能从选项里选、不能手动输入呢？', PlainReply::rewrite(self::REAL_QUESTIONS['2'])['text']);
        $this->assertSame('具体是指哪一块？比如审批、填写项还是经营看板', PlainReply::rewrite(self::REAL_QUESTIONS['14'])['text']);
        $this->assertSame('比如店长填写项的位置、按人分开看数据的范围，还是别的？', PlainReply::rewrite(self::REAL_QUESTIONS['12'])['text']);
    }

    public function test_the_change_notes_and_status_wording_from_the_report(): void
    {
        $out = PlainReply::rewrite('已把巡检记录里的「门店名称」从单行文本改成下拉框，子表单「问题明细」的现场照片设为必填')['text'];

        $this->assertSame('已把巡检记录里的「门店名称」从文字改成选项，明细「问题明细」的现场照片设为必填', $out);
        $this->assertSame('整改单审批第二步改为区域经理', PlainReply::rewrite('整改单审批流第二步改为区域经理')['text']);
    }

    public function test_words_the_user_said_himself_are_kept(): void
    {
        // 懂行的用户自己说「下拉」「字段」，AI 跟着他的说法走（第 3.3 节）
        $result = PlainReply::rewrite('已把「状态」字段改成下拉框，选项是待审核、已入库。', '把状态字段改成下拉');

        $this->assertStringContainsString('字段', $result['text']);
        $this->assertStringContainsString('下拉框', $result['text']);
        $this->assertSame([], $result['replaced']);
    }

    public function test_codes_that_have_no_business_word_are_dropped_and_reported(): void
    {
        $result = PlainReply::rewrite('表单 frm_store_archive 还没有生成字段（field_store_name），请换个 key。');

        $this->assertStringNotContainsString('frm_store_archive', $result['text']);
        $this->assertStringNotContainsString('field_store_name', $result['text']);
        $this->assertStringNotContainsString('key', $result['text']);
        $this->assertContains('frm_store_archive', $result['unmapped']);
        $this->assertContains('（field_store_name）', $result['unmapped']);
        $this->assertTrue($result['changed']);
    }

    public function test_plain_sentences_are_left_alone(): void
    {
        $text = '好，以后进货单总金额超过 1 万，店长批完还要你再批。对吗？';
        $result = PlainReply::rewrite($text);

        $this->assertSame($text, $result['text']);
        $this->assertFalse($result['changed']);
    }
}
