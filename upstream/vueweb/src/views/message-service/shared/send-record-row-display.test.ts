import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import { pickRenderedSendRecordBody } from './rendered-send-record-body';

describe('企业推送逐条发送正文快照', () => {
  it('只取逐条快照，不把合并返回的任务模板当实际发送正文', () => {
    assert.equal(
      pickRenderedSendRecordBody({
        recordid: '1',
        content: '下次保养：{{时间}}',
        rendered_content: '下次保养：2026-11-06 09:00',
      }),
      '下次保养：2026-11-06 09:00',
    );
    assert.equal(pickRenderedSendRecordBody({ content: '下次保养：{{时间}}' }), undefined);
    assert.equal(pickRenderedSendRecordBody({ content: '模板', rendered_content: null }), null);
  });

  it('保留正文原始内容，不清洗字段或空白', () => {
    assert.equal(pickRenderedSendRecordBody({ rendered_content: ' 甲\n乙 ' }), ' 甲\n乙 ');
    assert.equal(pickRenderedSendRecordBody({ rendered_content: '' }), '');
  });
});
