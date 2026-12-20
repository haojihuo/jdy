<?php

namespace Tests\Feature;

use App\Domain\Workflow\Runtime\ApprovalFormPatch;
use PHPUnit\Framework\TestCase;

class ApprovalFormPatchTest extends TestCase
{
    private const CODES = [
        'f_amount' => 'field_1',
        'f_note' => 'field_2',
        'sub_1' => 'field_3',
        'f_price' => 'field_4',
    ];

    private const SUBFORMS = ['f_price' => 'sub_1'];

    public function test_only_authorized_root_fields_are_applied(): void
    {
        $stored = ['field_1' => 100, 'field_2' => '原备注'];
        $incoming = ['field_1' => 200, 'field_2' => '偷改的备注'];

        $result = (new ApprovalFormPatch)->apply($stored, $incoming, ['f_amount'], self::CODES, self::SUBFORMS);

        $this->assertSame(200, $result['data']['field_1']);
        $this->assertSame('原备注', $result['data']['field_2']);
        $this->assertCount(1, $result['changes']);
        $this->assertSame(['f_amount', 'field_1', 100, 200], [
            $result['changes'][0]['field_id'],
            $result['changes'][0]['code'],
            $result['changes'][0]['before'],
            $result['changes'][0]['after'],
        ]);
    }

    public function test_unchanged_values_produce_no_changes(): void
    {
        $stored = ['field_1' => 100];

        $result = (new ApprovalFormPatch)->apply($stored, ['field_1' => 100], ['f_amount'], self::CODES, self::SUBFORMS);

        $this->assertSame([], $result['changes']);
        $this->assertSame($stored, $result['data']);
    }

    public function test_missing_key_in_payload_leaves_stored_value(): void
    {
        $stored = ['field_1' => 100];

        $result = (new ApprovalFormPatch)->apply($stored, [], ['f_amount'], self::CODES, self::SUBFORMS);

        $this->assertSame(100, $result['data']['field_1']);
        $this->assertSame([], $result['changes']);
    }

    public function test_field_id_keyed_payload_is_accepted(): void
    {
        $result = (new ApprovalFormPatch)->apply(
            ['field_1' => 1],
            ['f_amount' => 9],
            ['f_amount'],
            self::CODES,
            self::SUBFORMS
        );

        $this->assertSame(9, $result['data']['field_1']);
    }

    public function test_subform_column_is_patched_in_both_copies_and_logged_once(): void
    {
        $stored = [
            'field_3' => [['field_4' => 1], ['field_4' => 2]],
            '_subforms' => ['sub_1' => [['field_4' => 1], ['field_4' => 2]]],
        ];
        $incoming = [
            '_subforms' => ['sub_1' => [['field_4' => 10], ['field_4' => 2]]],
        ];

        $result = (new ApprovalFormPatch)->apply($stored, $incoming, ['f_price'], self::CODES, self::SUBFORMS);

        $this->assertSame(10, $result['data']['_subforms']['sub_1'][0]['field_4']);
        $this->assertSame(10, $result['data']['field_3'][0]['field_4']);
        $this->assertSame(2, $result['data']['field_3'][1]['field_4']);
        $this->assertCount(1, $result['changes']);
        $this->assertSame(0, $result['changes'][0]['row']);
    }

    public function test_subform_row_count_is_not_extended_by_payload(): void
    {
        $stored = ['_subforms' => ['sub_1' => [['field_4' => 1]]]];
        $incoming = ['_subforms' => ['sub_1' => [['field_4' => 1], ['field_4' => 5]]]];

        $result = (new ApprovalFormPatch)->apply($stored, $incoming, ['f_price'], self::CODES, self::SUBFORMS);

        $this->assertCount(1, $result['data']['_subforms']['sub_1']);
    }

    public function test_editable_subform_container_replaces_both_copies(): void
    {
        $stored = [
            'field_3' => [['field_4' => 1]],
            '_subforms' => ['sub_1' => [['field_4' => 1]]],
        ];
        $incoming = ['field_3' => [['field_4' => 1], ['field_4' => 2]]];

        $result = (new ApprovalFormPatch)->apply($stored, $incoming, ['sub_1'], self::CODES, self::SUBFORMS);

        $this->assertCount(2, $result['data']['field_3']);
        $this->assertCount(2, $result['data']['_subforms']['sub_1']);
    }

    public function test_editable_subform_container_fills_missing_subforms_copy(): void
    {
        // 提交时子表是空的，快照里就没有 _subforms 这个键；审批人加行后两份都要有
        $stored = ['field_3' => []];
        $incoming = ['field_3' => [['field_4' => 7]]];

        $result = (new ApprovalFormPatch)->apply($stored, $incoming, ['sub_1'], self::CODES, self::SUBFORMS);

        $this->assertCount(1, $result['data']['field_3']);
        $this->assertSame([['field_4' => 7]], $result['data']['_subforms']['sub_1']);
    }

    public function test_empty_authorization_changes_nothing(): void
    {
        $stored = ['field_1' => 1, 'field_2' => 'x'];

        $result = (new ApprovalFormPatch)->apply($stored, ['field_1' => 2], [], self::CODES, self::SUBFORMS);

        $this->assertSame($stored, $result['data']);
        $this->assertSame([], $result['changes']);
    }
}
