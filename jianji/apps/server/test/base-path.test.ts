import { describe, expect, it } from 'vitest';
import { basePathOf } from '../src/config';
import { fileBaseFor, signedUrl, verifySignature, webhookFileBase } from '../src/storage';

describe('挂在反代子路径下（PUBLIC_BASE_URL 带路径）', () => {
  it('从 PUBLIC_BASE_URL 取前缀', () => {
    expect(basePathOf('https://cloud.example.com/zhenyin')).toBe('/zhenyin');
    expect(basePathOf('https://cloud.example.com/zhenyin/')).toBe('/zhenyin');
    expect(basePathOf('https://cloud.example.com/a/b')).toBe('/a/b');
    expect(basePathOf('https://cloud.example.com')).toBe('');
    expect(basePathOf('http://127.0.0.1:5174/')).toBe('');
    expect(basePathOf('')).toBe('');
    expect(basePathOf('not a url')).toBe('');
    // 路径里有不该出现的字符（会进 Set-Cookie 的 Path 和 302 的 Location）→ 不用
    expect(basePathOf('https://x.com/a%0d%0aSet-Cookie:x')).toBe('');
    expect(basePathOf('https://x.com/a;b')).toBe('');
  });

  it('签名链接按调用方选前缀：同机直连用 API_BASE_URL，经反代（X-Forwarded-Host）用公网地址', () => {
    const cfg = { apiBaseUrl: 'http://127.0.0.1:9240', publicBaseUrl: 'https://cloud.example.com/zhenyin' };
    expect(fileBaseFor({}, cfg)).toBe('http://127.0.0.1:9240');
    expect(fileBaseFor({ 'x-forwarded-host': 'cloud.example.com' }, cfg)).toBe('https://cloud.example.com/zhenyin');
    expect(fileBaseFor({}, { apiBaseUrl: '', publicBaseUrl: 'https://v.example.com' })).toBe('https://v.example.com');
    expect(webhookFileBase(cfg)).toBe('http://127.0.0.1:9240');
    expect(webhookFileBase({ apiBaseUrl: '', publicBaseUrl: 'https://v.example.com' })).toBe('https://v.example.com');
  });

  it('两种前缀签出的链接用同一个签名校验（签名只覆盖 key + exp）', () => {
    const key = 'outputs/tnt_a/rnd_b.mp4';
    const a = new URL(signedUrl(key, 600, 'http://127.0.0.1:9240').url);
    const b = new URL(signedUrl(key, 600, 'https://cloud.example.com/zhenyin').url);
    expect(a.pathname).toBe(`/files/${key}`);
    expect(b.pathname).toBe(`/zhenyin/files/${key}`);
    expect(verifySignature(key, a.searchParams.get('exp')!, a.searchParams.get('sig')!)).toBe(true);
    expect(verifySignature(key, b.searchParams.get('exp')!, b.searchParams.get('sig')!)).toBe(true);
  });
});
