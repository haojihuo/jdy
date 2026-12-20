import { describe, expect, it } from 'vitest';
import zhCn from '../../../locales/langs/zh-cn';
import { COMPANY_NAME_MAX_LENGTH, validateCompanyName } from './company-name';

const beijing = '\u5317\u4EAC\u79D1\u6280\u6709\u9650\u516C\u53F8';
const tianjin = '\u5929\u6D25\u76DB\u4E16\u5B89\u6CF0';
const shenzhen =
  '\u6DF1\u5733\u5E02\u67D0\u67D0\u79D1\u6280\uFF08\u4E2D\u56FD\uFF09\u6709\u9650\u516C\u53F8';
const sampleChar = '\u4F01';
const divSample = '<div>\u6D4B\u8BD5</div>';
const unsafeText =
  '\u4F01\u4E1A\u540D\u79F0\u683C\u5F0F\u4E0D\u6B63\u786E\uFF0C\u8BF7\u8F93\u5165\u5408\u6CD5\u7684\u4F01\u4E1A\u540D\u79F0';
const tooLongText =
  '\u4F01\u4E1A\u540D\u79F0\u957F\u5EA6\u4E0D\u80FD\u8D85\u8FC7 255 \u4E2A\u5B57\u7B26';

const unsafeMessage = zhCn.page.login.pwdLogin.createCompanyNameInvalid;
const tooLongMessage = zhCn.page.login.pwdLogin.createCompanyNameTooLong;

describe('validateCompanyName', () => {
  it('allows a normal name to be submitted', () => {
    expect(validateCompanyName(beijing)).toEqual({
      ok: true,
      name: beijing,
    });
    expect(validateCompanyName(tianjin).ok).toBe(true);
    expect(validateCompanyName('ABC Technology Co., Ltd.')).toEqual({
      ok: true,
      name: 'ABC Technology Co., Ltd.',
    });
    expect(validateCompanyName(shenzhen).ok).toBe(true);
  });

  it('trims surrounding spaces and still allows submit', () => {
    expect(validateCompanyName(`  ${beijing}  `)).toEqual({
      ok: true,
      name: beijing,
    });
  });

  it('blocks html before a create request would be sent', () => {
    const result = validateCompanyName('<img src=x onerror=alert(1)>');
    expect(result).toEqual({ ok: false, reason: 'unsafe' });
    expect(unsafeMessage).toBe(unsafeText);
  });

  it('blocks script, svg, javascript and event-handler names', () => {
    for (const name of [
      '<script>alert(1)</script>',
      '<script>document.cookie</script>',
      '<svg onload=alert(1)>',
      `java${'script'}:alert(1)`,
      '<img onerror=alert(1)>',
      divSample,
      `<a href="java${'script'}:alert(1)">test</a>`,
      '<body onload=alert(1)>',
      '&lt;script&gt;alert(1)&lt;/script&gt;',
      '%3Cimg%20src=x%20onerror=alert(1)%3E',
    ]) {
      expect(validateCompanyName(name), name).toEqual({ ok: false, reason: 'unsafe' });
    }
  });

  it('blocks names longer than 255 characters', () => {
    expect(validateCompanyName(sampleChar.repeat(COMPANY_NAME_MAX_LENGTH + 1))).toEqual({
      ok: false,
      reason: 'too_long',
    });
    expect(validateCompanyName(sampleChar.repeat(COMPANY_NAME_MAX_LENGTH)).ok).toBe(true);
    expect(tooLongMessage).toBe(tooLongText);
  });

  it('blocks a blank name', () => {
    expect(validateCompanyName('   ')).toEqual({ ok: false, reason: 'empty' });
  });
});
