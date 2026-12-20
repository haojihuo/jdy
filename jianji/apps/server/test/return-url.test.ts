import { describe, expect, it } from 'vitest';
import { parseOrigins } from '../src/config';
import { checkReturnUrl, withPublishParams } from '../src/services/return-url';

const ORIGINS = parseOrigins('https://www.example.com, http://localhost:9527 ,javascript:alert(1),https://u:p@evil.com,not a url');

describe('return_url 白名单', () => {
  it('解析 origin 白名单：只收 http/https，去掉路径、凭据和非法项', () => {
    expect(ORIGINS).toEqual(['https://www.example.com', 'http://localhost:9527']);
    expect(parseOrigins('')).toEqual([]);
    expect(parseOrigins('https://a.com/path?x=1')).toEqual(['https://a.com']);
  });

  it('放行白名单内的地址（路径、查询随意）', () => {
    expect(checkReturnUrl('https://www.example.com/platform-manage/partner-promo-templates?id=3', ORIGINS)).toBe(
      'https://www.example.com/platform-manage/partner-promo-templates?id=3',
    );
  });

  it.each([
    'https://evil.com/x',
    'https://www.example.com.evil.com/x',
    'http://www.example.com/x', // 协议不同即不同 origin
    'https://www.example.com:8443/x',
    'javascript:alert(1)',
    'data:text/html,<script>1</script>',
    'https://user:pass@www.example.com/x',
    '//www.example.com/x',
    'not a url',
  ])('拒绝 %s', (u) => expect(() => checkReturnUrl(u, ORIGINS)).toThrow());

  it('白名单为空时一律拒绝', () => expect(() => checkReturnUrl('https://www.example.com/', [])).toThrow());

  it('超长拒绝', () => expect(() => checkReturnUrl(`https://www.example.com/${'a'.repeat(1100)}`, ORIGINS)).toThrow());

  it('回跳附带模板与版本参数', () => {
    const u = new URL(withPublishParams('https://www.example.com/p?id=3', 'tpl_abc', 4));
    expect(u.searchParams.get('id')).toBe('3');
    expect(u.searchParams.get('zy_template')).toBe('tpl_abc');
    expect(u.searchParams.get('zy_version')).toBe('4');
  });
});
