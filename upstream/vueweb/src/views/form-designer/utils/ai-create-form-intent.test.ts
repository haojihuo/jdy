import { describe, expect, it } from 'vitest';
import {
  isCreateFormIntent,
  isSubformIntent,
  shouldConfirmCreateFormOverwrite,
} from './ai-create-form-intent';

describe('isCreateFormIntent', () => {
  it('matches system template style create-form prompts', () => {
    expect(isCreateFormIntent('创建采购申请单')).toBe(true);
    expect(isCreateFormIntent('创建采购申请表')).toBe(true);
    expect(isCreateFormIntent('新建请假申请表')).toBe(true);
    expect(isCreateFormIntent('创建报销单')).toBe(true);
    expect(isCreateFormIntent('生成报销单')).toBe(true);
    expect(isCreateFormIntent('生成报销申请表')).toBe(true);
    expect(isCreateFormIntent('创建请假单')).toBe(true);
    expect(isCreateFormIntent('做一个出差申请单')).toBe(true);
    expect(isCreateFormIntent('创建出差申请单')).toBe(true);
  });

  it('matches LLM free-form business create prompts', () => {
    expect(isCreateFormIntent('创建一个废料申请')).toBe(true);
    expect(isCreateFormIntent('创建设备维修申请')).toBe(true);
    expect(isCreateFormIntent('创建访客登记表')).toBe(true);
    expect(isCreateFormIntent('生成隐患上报表')).toBe(true);
    expect(isCreateFormIntent('做一个车辆维修申请')).toBe(true);
    expect(isCreateFormIntent('新建物资领用申请')).toBe(true);
    expect(isCreateFormIntent('创建空白表单')).toBe(true);
    expect(isCreateFormIntent('制作一个巡检记录表')).toBe(true);
  });

  it('does not match incremental or subform prompts', () => {
    expect(isCreateFormIntent('添加出差申请单的子表单')).toBe(false);
    expect(isCreateFormIntent('添加采购明细子表')).toBe(false);
    expect(isCreateFormIntent('添加出差明细子表')).toBe(false);
    expect(isCreateFormIntent('创建一个采购订单子表')).toBe(false);
    expect(isCreateFormIntent('生成一个明细表子表')).toBe(false);
    expect(isCreateFormIntent('补全当前表单')).toBe(false);
    expect(isCreateFormIntent('优化当前表单')).toBe(false);
    expect(isCreateFormIntent('添加手机号')).toBe(false);
    expect(isCreateFormIntent('把部门改成所属部门')).toBe(false);
    expect(isCreateFormIntent('修改字段')).toBe(false);
    expect(isCreateFormIntent('删除手机号')).toBe(false);
    expect(isCreateFormIntent('把手机号移动到姓名后面')).toBe(false);
  });
});

describe('isSubformIntent', () => {
  it('matches subform append prompts', () => {
    expect(isSubformIntent('添加出差申请单的子表单')).toBe(true);
    expect(isSubformIntent('生成一个采购明细子表')).toBe(true);
    expect(isSubformIntent('创建一个采购订单子表')).toBe(true);
    expect(isSubformIntent('添加采购明细子表')).toBe(true);
    expect(isSubformIntent('追加采购申请子表')).toBe(true);
    expect(isSubformIntent('添加一个子表控件，要求是采购订单的子表')).toBe(true);
    expect(isSubformIntent('添加明细表')).toBe(true);
  });

  it('does not match full-form create prompts', () => {
    expect(isSubformIntent('创建采购申请单')).toBe(false);
    expect(isSubformIntent('做一个采购订单')).toBe(false);
    expect(isSubformIntent('创建请假申请表')).toBe(false);
    expect(isSubformIntent('创建一个废料申请')).toBe(false);
  });
});

describe('shouldConfirmCreateFormOverwrite', () => {
  it('empty canvas never confirms', () => {
    expect(
      shouldConfirmCreateFormOverwrite({
        message: '创建采购申请单',
        canvasFieldCount: 0,
      }),
    ).toBe(false);
    expect(
      shouldConfirmCreateFormOverwrite({
        message: '创建一个废料申请',
        canvasFieldCount: 0,
      }),
    ).toBe(false);
  });

  it('non-empty canvas confirms for system template create-form intent', () => {
    expect(
      shouldConfirmCreateFormOverwrite({
        message: '创建采购申请单',
        canvasFieldCount: 2,
      }),
    ).toBe(true);
  });

  it('non-empty canvas confirms for LLM business form create prompts', () => {
    const llmCreatePrompts = [
      '创建一个废料申请',
      '创建设备维修申请',
      '创建访客登记表',
      '生成隐患上报表',
      '做一个车辆维修申请',
      '新建物资领用申请',
      '创建空白表单',
    ];
    for (const message of llmCreatePrompts) {
      expect(
        shouldConfirmCreateFormOverwrite({
          message,
          canvasFieldCount: 2,
        }),
      ).toBe(true);
    }
  });

  it('non-empty canvas confirms for template match without create-form regex', () => {
    expect(
      shouldConfirmCreateFormOverwrite({
        message: '生成一个隐患上报单',
        canvasFieldCount: 2,
        matchesTemplate: true,
      }),
    ).toBe(true);
  });

  it('non-empty canvas skips subform append prompts', () => {
    const subformPrompts = [
      '添加出差申请单的子表单',
      '添加出差明细子表',
      '生成一个采购明细子表',
      '创建一个采购订单子表',
      '添加采购明细子表',
      '追加采购申请子表',
      '添加一个子表控件，要求是采购订单的子表',
      '生成一个明细表子表',
    ];
    for (const message of subformPrompts) {
      expect(
        shouldConfirmCreateFormOverwrite({
          message,
          canvasFieldCount: 2,
        }),
      ).toBe(false);
    }
  });

  it('non-empty canvas skips incremental prompts', () => {
    const incrementalPrompts = [
      '添加手机号',
      '补全当前表单',
      '优化当前表单',
      '修改字段',
      '删除手机号',
      '把手机号移动到姓名后面',
    ];
    for (const message of incrementalPrompts) {
      expect(
        shouldConfirmCreateFormOverwrite({
          message,
          canvasFieldCount: 2,
        }),
      ).toBe(false);
    }
  });

  it('non-empty canvas skips subform prompt even when template name is embedded', () => {
    expect(
      shouldConfirmCreateFormOverwrite({
        message: '添加出差申请单的子表单',
        canvasFieldCount: 6,
        matchesTemplate: true,
      }),
    ).toBe(false);
  });

  it('non-empty canvas confirms create-form intent even when prompt contains template name', () => {
    expect(
      shouldConfirmCreateFormOverwrite({
        message: '创建出差申请单',
        canvasFieldCount: 6,
      }),
    ).toBe(true);
  });

  it('non-empty canvas still confirms legacy full-form create prompts', () => {
    const createPrompts = [
      '创建采购申请单',
      '创建采购申请表',
      '生成采购申请单',
      '做一个采购订单',
      '创建请假申请表',
    ];
    for (const message of createPrompts) {
      expect(
        shouldConfirmCreateFormOverwrite({
          message,
          canvasFieldCount: 2,
        }),
      ).toBe(true);
    }
  });
});
