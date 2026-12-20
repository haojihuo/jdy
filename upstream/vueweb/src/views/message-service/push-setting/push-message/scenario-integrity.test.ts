import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import {
  findDeletedScenarioFieldIds,
  firstScenarioId,
  formatDeletedScenarioField,
  formatScenarioTemplateForDisplay,
  isScenarioDateTaskType,
  isScenarioFormDeletedError,
  summarizeDeletedScenarioFields,
} from './scenario-integrity';

describe('表单推送场景失效核验', () => {
  it('只有日期提醒核验日期字段，提交事件不因残留 datefield 误停用', () => {
    assert.equal(isScenarioDateTaskType('form'), true);
    assert.equal(isScenarioDateTaskType('表单日期提醒'), true);
    assert.equal(isScenarioDateTaskType('data'), false);
    assert.equal(isScenarioDateTaskType('新数据提交'), false);
  });

  it('识别正文、日期、筛选和接收人引用的已删除字段，不误判内置变量', () => {
    const missing = findDeletedScenarioFieldIds(
      {
        content: '{{系统名称}} {{field_a}} {{field_deleted}}',
        selectedFieldIds: ['field_a', 'field_deleted'],
        dateFieldId: 'date_deleted',
        filterFieldIds: ['__fixed:created_at', 'filter_deleted'],
        memberFieldIds: ['member_deleted'],
      },
      [{ field_id: 'field_a' }],
    );
    assert.deepEqual(missing, [
      'field_deleted',
      'date_deleted',
      'filter_deleted',
      'member_deleted',
    ]);
    assert.equal(
      formatDeletedScenarioField('field_deleted', { field_deleted: '合同金额' }),
      '合同金额（字段已删除）',
    );
  });

  it('只识别表单失效码，不把一般接口故障识别为失效', () => {
    assert.equal(
      isScenarioFormDeletedError({ response: { data: { code: 'SOURCE_FORM_DELETED' } } }),
      true,
    );
    assert.equal(
      isScenarioFormDeletedError({ response: { data: { code: 'FORM_NOT_SAVED' } } }),
      false,
    );
    assert.equal(isScenarioFormDeletedError({ response: { status: 404 } }), false);
    assert.equal(isScenarioFormDeletedError(new Error('timeout')), false);
  });

  it('历史任务按字段 code 引用时不误判为已删除', () => {
    assert.deepEqual(
      findDeletedScenarioFieldIds({ content: '{{order_date}}', dateFieldId: 'order_date' }, [
        { field_id: 'field_1', code: 'order_date', label: '下单时间' },
      ]),
      [],
    );
  });

  it('旧任务主字段为空时从元信息读取表单 ID，不接受无效值', () => {
    assert.equal(firstScenarioId('', null, '0', '18'), 18);
    assert.equal(firstScenarioId(undefined, 'abc', 22), 22);
    assert.equal(firstScenarioId('', -1, 1.5), 0);
  });

  it('失效提示只说配置不可用，不罗列字段名称或 ID', () => {
    const ids = ['field_1', 'field_2', 'field_3', 'field_4', 'field_5'];
    assert.equal(summarizeDeletedScenarioFields(ids), '本配置有字段已删除');
    assert.equal(summarizeDeletedScenarioFields([]), '');
  });

  it('正文模板的已删除字段显示短标记，其余字段保留标题', () => {
    assert.equal(
      formatScenarioTemplateForDisplay(
        '金额：{{field_a}}，日期：{{field_deleted}}',
        ['field_deleted'],
        {
          fieldLabelById: { field_a: '合同金额', field_deleted: '到期日' },
        },
      ),
      '金额：{{合同金额}}，日期：【到期日（字段已删除）】',
    );
    assert.equal(
      formatScenarioTemplateForDisplay('日期：{{field_deleted}}', ['field_deleted']),
      '日期：【字段已删除】',
    );
  });
});
