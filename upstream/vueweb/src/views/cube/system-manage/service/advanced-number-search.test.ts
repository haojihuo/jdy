import assert from 'node:assert/strict';
import { describe, test } from 'node:test';
import {
  formatNumberDisplayText,
  percentDisplayContains,
  readNumberDisplaySettings,
} from './advanced-number-search';

const percentPlain = {
  formatType: 'percent' as const,
  decimalEnabled: false,
  precision: 0,
  thousandSeparator: false,
};

const percentRounded = {
  formatType: 'percent' as const,
  decimalEnabled: true,
  precision: 0,
  thousandSeparator: false,
};

describe('readNumberDisplaySettings', () => {
  test('同时识别 numberFormat 与旧的 formatType', () => {
    assert.equal(readNumberDisplaySettings({ numberFormat: 'percent' }).formatType, 'percent');
    assert.equal(readNumberDisplaySettings({ formatType: 'percent' }).formatType, 'percent');
    assert.equal(readNumberDisplaySettings({ numberFormat: 'number' }).formatType, 'number');
    assert.equal(
      readNumberDisplaySettings({ keepDecimalDigits: true, precision: 2 }).decimalEnabled,
      true,
    );
    assert.equal(
      readNumberDisplaySettings({ decimalEnabled: false, keepDecimalDigits: true }).decimalEnabled,
      false,
    );
  });
});

describe('列表百分比显示', () => {
  test('0.5 显示为 50%', () => {
    assert.equal(formatNumberDisplayText(0.5, percentPlain), '50%');
    assert.equal(formatNumberDisplayText('0.5', percentPlain), '50%');
  });

  test('0.125 在 0 位小数时显示为 13%', () => {
    assert.equal(formatNumberDisplayText(0.125, percentRounded), '13%');
  });

  test('负数、零和更高精度按同一规则显示', () => {
    assert.equal(formatNumberDisplayText(-0.5, percentPlain), '-50%');
    assert.equal(formatNumberDisplayText(0, percentPlain), '0%');
    assert.equal(formatNumberDisplayText('', percentPlain), '');
    assert.equal(
      formatNumberDisplayText(0.1344, {
        formatType: 'percent',
        decimalEnabled: true,
        precision: 2,
        thousandSeparator: false,
      }),
      '13.44%',
    );
  });

  test('普通数字不乘一百，也不加百分号', () => {
    assert.equal(
      formatNumberDisplayText(50, {
        formatType: 'number',
        decimalEnabled: false,
        precision: 0,
        thousandSeparator: false,
      }),
      '50',
    );
  });
});

describe('非接口模式按列表显示文本包含', () => {
  test('0.5 显示 50%，输入 50、50%、5 均命中', () => {
    assert.equal(formatNumberDisplayText(0.5, percentPlain), '50%');
    assert.equal(percentDisplayContains(0.5, percentPlain, '50'), true);
    assert.equal(percentDisplayContains(0.5, percentPlain, '50%'), true);
    assert.equal(percentDisplayContains(0.5, percentPlain, '5'), true);
  });

  test('0.125 保留 0 位小数时显示 13%，输入 13 命中', () => {
    assert.equal(formatNumberDisplayText(0.125, percentRounded), '13%');
    assert.equal(percentDisplayContains(0.125, percentRounded, '13'), true);
  });

  test('0.05 显示 5%，输入 0 不命中', () => {
    assert.equal(formatNumberDisplayText(0.05, percentPlain), '5%');
    assert.equal(percentDisplayContains(0.05, percentPlain, '0'), false);
  });
});
