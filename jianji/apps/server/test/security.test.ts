import { describe, expect, it } from 'vitest';
import { sniffImage, sniffVideo } from '../src/media/sniff';
import { checkUrlSyntax, isPublicAddress } from '../src/security/ssrf';
import { signedUrl, validKey, verifySignature } from '../src/storage';
import { canonicalJson, safeEqualHex } from '../src/util';

describe('SSRF 地址判断', () => {
  it.each([
    '127.0.0.1', '10.1.2.3', '172.16.0.1', '192.168.1.1', '169.254.169.254', '0.0.0.0', '100.64.0.1',
    '224.0.0.1', '255.255.255.255', '::1', 'fe80::1', 'fc00::1', '::ffff:127.0.0.1', '::ffff:10.0.0.1', '::',
  ])('拒绝 %s', (ip) => expect(isPublicAddress(ip)).toBe(false));
  it.each(['8.8.8.8', '64.83.42.197', '2606:4700:4700::1111'])('放行公网 %s', (ip) => expect(isPublicAddress(ip)).toBe(true));
  it('非法字符串不是公网地址', () => expect(isPublicAddress('not-an-ip')).toBe(false));
});

describe('URL 预检', () => {
  const bad = [
    'file:///etc/passwd',
    'gopher://127.0.0.1:6379/_x',
    'ftp://example.com/a.mp4',
    'http://127.0.0.1/a.mp4',
    'http://2130706433/a.mp4',
    'http://0x7f.0.0.1/a.mp4',
    'http://[::1]/a.mp4',
    'http://169.254.169.254/latest/meta-data/',
    'http://localhost:5174/',
    'http://user:pass@example.com/a.mp4',
    'http://metadata.google.internal/',
  ];
  it.each(bad)('拒绝 %s', (u) => expect(() => checkUrlSyntax(u, { allowHttp: true })).toThrow());
  it('https-only 模式拒绝 http', () => expect(() => checkUrlSyntax('http://example.com/a.mp4', { allowHttp: false })).toThrow());
  it('放行正常公网 https', () => expect(checkUrlSyntax('https://example.com/a.mp4', { allowHttp: false }).hostname).toBe('example.com'));
});

describe('文件格式嗅探', () => {
  it('PNG 头读取尺寸', () => {
    const b = Buffer.alloc(32);
    Buffer.from([0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a]).copy(b, 0);
    b.write('IHDR', 12, 'ascii');
    b.writeUInt32BE(50000, 16);
    b.writeUInt32BE(50000, 20);
    expect(sniffImage(b)).toMatchObject({ format: 'png', width: 50000, height: 50000 });
  });
  it('SVG / HTML / 播放列表不被当成图片或视频', () => {
    expect(sniffImage(Buffer.from('<svg xmlns="http://www.w3.org/2000/svg"></svg>'))).toBeNull();
    expect(sniffVideo(Buffer.from('#EXTM3U\n#EXT-X-MEDIA-SEQUENCE:0\nfile:///etc/passwd\n'))).toBeNull();
    expect(sniffVideo(Buffer.from("ffconcat version 1.0\nfile '/etc/passwd'\n"))).toBeNull();
  });
  it('MP4 ftyp 识别', () => {
    const b = Buffer.alloc(16);
    b.write('ftypisom', 4, 'ascii');
    expect(sniffVideo(b)?.container).toBe('mp4');
  });
});

describe('签名链接', () => {
  it('签名可验证，篡改与过期被拒绝', () => {
    const key = 'outputs/tnt_abc/rnd_x.mp4';
    const u = new URL(signedUrl(key, 60).url);
    const exp = u.searchParams.get('exp')!;
    const sig = u.searchParams.get('sig')!;
    expect(verifySignature(key, exp, sig)).toBe(true);
    expect(verifySignature('outputs/tnt_abc/rnd_y.mp4', exp, sig)).toBe(false);
    expect(verifySignature(key, String(Number(exp) + 1), sig)).toBe(false);
    expect(verifySignature(key, '1000', sig)).toBe(false);
  });
  it('路径穿越被拒绝', () => {
    expect(validKey('outputs/../../etc/passwd')).toBe(false);
    expect(validKey('outputs/a/../b.mp4')).toBe(false);
    expect(validKey('/etc/passwd')).toBe(false);
    expect(validKey('outputs/tnt_1/rnd_1.mp4')).toBe(true);
  });
});

describe('工具函数', () => {
  it('canonicalJson 与键顺序无关', () => {
    expect(canonicalJson({ b: 1, a: { d: [1, { y: 1, x: 2 }], c: 'x' } })).toBe(canonicalJson({ a: { c: 'x', d: [1, { x: 2, y: 1 }] }, b: 1 }));
  });
  it('safeEqualHex 拒绝非十六进制与长度不同', () => {
    expect(safeEqualHex('abcd', 'abcd')).toBe(true);
    expect(safeEqualHex('abcd', 'abce')).toBe(false);
    expect(safeEqualHex('abcd', 'abc')).toBe(false);
    expect(safeEqualHex('zz', 'zz')).toBe(false);
  });
});
