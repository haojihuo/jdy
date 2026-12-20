import { describe, expect, it } from 'vitest';
import {
  CONDITION_OP_LABEL,
  conditionDeptPickerExtras,
  conditionMemberPickerExtras,
  conditionValuePickMultiple,
  formatConditionExpect,
  isDateFieldType,
  isNumberFieldType,
  operatorNeedsList,
  operatorNeedsRange,
  opsForFieldType,
} from './condition-ops';

describe('opsForFieldType', () => {
  it('多行文本只有包含和空，没有等于', () => {
    expect(opsForFieldType('textarea')).toEqual(['contains', 'notContains', 'empty', 'notEmpty']);
  });

  it('单行文本、单选、下拉是同一套标量运算符', () => {
    const text = opsForFieldType('input_text');
    expect(opsForFieldType('radio')).toEqual(text);
    expect(opsForFieldType('select')).toEqual(text);
    expect(text).toContain('eq');
    expect(text).toContain('in');
    expect(text).toContain('contains');
    expect(text).not.toContain('gt');
  });

  it('数字有大小比较和选择范围', () => {
    const ops = opsForFieldType('number');
    expect(ops).toContain('gt');
    expect(ops).toContain('between');
    expect(ops).not.toContain('contains');
  });

  it('日期没有大于、小于，有选择范围', () => {
    const ops = opsForFieldType('date_time');
    expect(ops).toContain('gte');
    expect(ops).toContain('between');
    expect(ops).not.toContain('gt');
    expect(ops).not.toContain('lt');
  });

  it('复选框用集合运算符，不用文本的包含', () => {
    const ops = opsForFieldType('checkbox');
    expect(ops).toEqual(['containsAny', 'containsAll', 'eq', 'empty', 'notEmpty']);
    expect(ops).not.toContain('contains');
  });

  it('下拉复选、成员多选、部门多选与复选框同一套集合运算符', () => {
    const setOps = ['containsAny', 'containsAll', 'eq', 'empty', 'notEmpty'];
    expect(opsForFieldType('multi_select')).toEqual(setOps);
    expect(opsForFieldType('member_multi')).toEqual(setOps);
    expect(opsForFieldType('department_multi')).toEqual(setOps);
  });

  it('成员单选、部门单选按身份比，没有包含', () => {
    const identity = ['eq', 'ne', 'in', 'notIn', 'empty', 'notEmpty'];
    expect(opsForFieldType('member_picker')).toEqual(identity);
    expect(opsForFieldType('department_picker')).toEqual(identity);
    expect(opsForFieldType('member_picker')).not.toContain('contains');
  });

  it('流水号与单行文本同一套，不被当成数字', () => {
    expect(opsForFieldType('serial_number')).toEqual(opsForFieldType('input_text'));
    expect(isNumberFieldType('number')).toBe(true);
    expect(isNumberFieldType('serial_number')).toBe(false);
    expect(isDateFieldType('date_time')).toBe(true);
    expect(isDateFieldType('date_range')).toBe(false);
  });
});

describe('operator helpers', () => {
  it('列表类运算符要逗号分隔的提示', () => {
    expect(operatorNeedsList('in')).toBe(true);
    expect(operatorNeedsList('containsAny')).toBe(true);
    expect(operatorNeedsRange('between')).toBe(true);
    expect(operatorNeedsRange('eq')).toBe(false);
  });

  it('成员单选、部门单选的等于、不等于是单选', () => {
    expect(conditionValuePickMultiple('department_picker', 'eq')).toBe(false);
    expect(conditionValuePickMultiple('department_picker', 'ne')).toBe(false);
    expect(conditionValuePickMultiple('department_picker', 'in')).toBe(true);
    expect(conditionValuePickMultiple('department_picker', 'notIn')).toBe(true);
    expect(conditionValuePickMultiple('department_multi', 'eq')).toBe(true);
    expect(conditionValuePickMultiple('member_picker', 'eq')).toBe(false);
    expect(conditionValuePickMultiple('member_picker', 'ne')).toBe(false);
    expect(conditionValuePickMultiple('member_picker', 'in')).toBe(true);
    expect(conditionValuePickMultiple('member_picker', 'notIn')).toBe(true);
    expect(conditionValuePickMultiple('member_multi', 'eq')).toBe(true);
    expect(conditionValuePickMultiple('member_multi', 'containsAny')).toBe(true);
  });

  it('部门条件的未填写、含下级按运算符出', () => {
    expect(conditionDeptPickerExtras('department_picker', 'eq')).toEqual({
      unfilled: false,
      includeSubDepts: false,
    });
    expect(conditionDeptPickerExtras('department_picker', 'in')).toEqual({
      unfilled: true,
      includeSubDepts: true,
    });
    expect(conditionDeptPickerExtras('department_picker', 'notIn')).toEqual({
      unfilled: false,
      includeSubDepts: false,
    });
    expect(conditionDeptPickerExtras('department_multi', 'containsAny')).toEqual({
      unfilled: false,
      includeSubDepts: true,
    });
    expect(conditionDeptPickerExtras('department_multi', 'containsAll')).toEqual({
      unfilled: false,
      includeSubDepts: false,
    });
    expect(conditionDeptPickerExtras('department_multi', 'eq')).toEqual({
      unfilled: false,
      includeSubDepts: false,
    });
  });

  it('成员条件的未填写只在单选等于任意一个出', () => {
    expect(conditionMemberPickerExtras('member_picker', 'eq')).toEqual({ unfilled: false });
    expect(conditionMemberPickerExtras('member_picker', 'ne')).toEqual({ unfilled: false });
    expect(conditionMemberPickerExtras('member_picker', 'in')).toEqual({ unfilled: true });
    expect(conditionMemberPickerExtras('member_picker', 'notIn')).toEqual({ unfilled: false });
    expect(conditionMemberPickerExtras('member_multi', 'containsAny')).toEqual({ unfilled: false });
    expect(conditionMemberPickerExtras('member_multi', 'containsAll')).toEqual({ unfilled: false });
    expect(conditionMemberPickerExtras('member_multi', 'eq')).toEqual({ unfilled: false });
  });

  it('新增的集合运算符都有中文说法', () => {
    expect(CONDITION_OP_LABEL.containsAny).toBe('包含任意一个');
    expect(CONDITION_OP_LABEL.containsAll).toBe('同时包含');
  });

  it('预览优先用回显名，并带上未填写、含下级', () => {
    expect(
      formatConditionExpect({
        operator: 'in',
        value: '12,34',
        value2: '',
        valueRefs: [
          { id: '12', name: '叶子' },
          { id: '34', name: '苏悦宁' },
        ],
        includeEmpty: true,
        includeSubDepts: true,
      }),
    ).toBe('叶子、苏悦宁、未填写（含下级）');
  });
});
