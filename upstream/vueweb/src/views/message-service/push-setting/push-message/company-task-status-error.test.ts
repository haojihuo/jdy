import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import {
  formatCompanyTaskEnableError,
  isCompanyTaskEnableValidationError,
} from './company-task-status-error';

describe('企业推送后端启用校验结果', () => {
  it('区分表单删除、字段删除与校验服务暂不可用', () => {
    assert.match(formatCompanyTaskEnableError('form_deleted'), /表单已删除/);
    assert.match(formatCompanyTaskEnableError('field_deleted'), /字段已删除/);
    assert.match(formatCompanyTaskEnableError('form_check_unavailable'), /暂时无法核验/);
    assert.equal(isCompanyTaskEnableValidationError('field_deleted'), true);
    assert.equal(isCompanyTaskEnableValidationError('not_found'), false);
  });

  it('其它后端错误不冒充配置失效', () => {
    assert.equal(formatCompanyTaskEnableError('serverip_empty'), 'serverip_empty');
    assert.equal(formatCompanyTaskEnableError(''), '启用失败，请稍后重试');
  });
});
