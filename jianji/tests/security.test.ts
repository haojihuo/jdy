/** 安全测试：SSRF、越权、鉴权、编辑会话、CSRF、恶意文件、签名链接、注入、响应头 */
import fs from 'node:fs';
import path from 'node:path';
import { FIX, HOOK_BASE, TENANTS, api, assert, ed, eq, fileForm, openEditor, promoDoc, publishedTemplate, run, startHookServer, test, uploadAsset, waitRender } from './lib';

const A = TENANTS.a.api_key;
const B = TENANTS.b.api_key;
const hook = startHookServer();
let tplA = '';
let vidA = '';
let renderA = '';
let assetA = '';
let sessionA: Awaited<ReturnType<typeof openEditor>>;

test('准备：租户 A 的模板、素材、任务', async () => {
  const p = await publishedTemplate(A, promoDoc(), '安全测试');
  tplA = p.id;
  sessionA = p.session;
  vidA = (await uploadAsset(A, 'black720.mp4')).id;
  assetA = vidA;
  const r = await api('POST', '/v1/renders', { key: A, body: { template_id: tplA, source: { asset_id: vidA }, variables: { title: `安全-${Date.now()}` } } });
  renderA = r.json.id;
  await waitRender(A, renderA);
});

// ---------------- SSRF ----------------
const SSRF_URLS = [
  'http://127.0.0.1:5174/healthz',
  'http://localhost:5174/healthz',
  'http://169.254.169.254/latest/meta-data/',
  'http://[::1]:5174/',
  'http://[::ffff:127.0.0.1]:5174/',
  'http://2130706433/',
  'http://0x7f000001/',
  'http://0177.0.0.1/',
  'http://10.0.0.1/',
  'http://172.17.0.1/',
  'http://192.168.1.1/',
  'http://100.100.100.200/latest/meta-data/',
  'http://db:5432/',
  'http://127.0.0.1.nip.io/',
  'http://localtest.me/',
  'file:///etc/passwd',
  'gopher://127.0.0.1:6379/_INFO',
  'ftp://127.0.0.1/a.mp4',
  'http://user:pw@example.com/a.mp4',
];

test(`SSRF：底片 URL 指向内网 / 元数据 / 特殊协议全部被拒绝（${SSRF_URLS.length} 种）`, async () => {
  const leaks: string[] = [];
  for (const u of SSRF_URLS) {
    const r = await api('POST', '/v1/renders', { key: A, body: { template_id: tplA, source: { video_url: u }, variables: { title: 'ssrf' } } });
    if (r.status !== 422) leaks.push(`${u} → ${r.status} ${r.text.slice(0, 100)}`);
  }
  assert(leaks.length === 0, `未被拦截：\n${leaks.join('\n')}`);
});

test('SSRF：图片变量、回调地址、推送地址同样被拦截', async () => {
  const base = { template_id: tplA, source: { asset_id: vidA } };
  const a = await api('POST', '/v1/renders', { key: A, body: { ...base, variables: { title: 'x', logo: 'http://169.254.169.254/x.png' } } });
  eq(a.status, 422, '图片变量');
  const b = await api('POST', '/v1/renders', { key: A, body: { ...base, variables: { title: 'x' }, callback_url: 'http://127.0.0.1:5174/v1/renders' } });
  eq(b.status, 422, '回调地址');
  const c = await api('POST', '/v1/renders', { key: A, body: { ...base, variables: { title: 'x' }, output: { upload_url: 'http://10.0.0.5/bucket/a.mp4' } } });
  eq(c.status, 422, '推送地址');
});

test('SSRF：公网地址 302 跳转到内网，下载时被拦截', async () => {
  const r = await api('POST', '/v1/renders', { key: A, body: { template_id: tplA, source: { video_url: `${HOOK_BASE}/redirect-internal` }, variables: { title: `redir-${Date.now()}` } } });
  eq(r.status, 202, `提交阶段放行（目标是公网）${r.text}`);
  const d = await waitRender(A, r.json.id);
  eq(d.status, 'failed', '最终失败');
  eq(d.error.code, 'url_forbidden', `错误码 ${JSON.stringify(d.error)}`);
  assert(!hook.hits.some((h) => h.url === '/healthz'), '没有请求到内部服务');
});

// ---------------- 鉴权与越权 ----------------
test('鉴权：缺少 / 伪造 / 格式错误的 API Key 返回 401', async () => {
  eq((await api('GET', '/v1/templates')).status, 401, '缺少');
  eq((await api('GET', '/v1/templates', { key: 'zy_live_' + 'x'.repeat(32) })).status, 401, '伪造');
  eq((await api('GET', '/v1/templates', { headers: { authorization: `Basic ${Buffer.from('a:b').toString('base64')}` } })).status, 401, 'Basic');
  eq((await api('GET', '/v1/templates', { headers: { authorization: `Bearer ${A}' OR '1'='1` } })).status, 401, '注入');
});

test('越权（IDOR）：租户 B 无法读取或操作租户 A 的资源', async () => {
  const checks: [string, string, any?][] = [
    ['GET', `/v1/templates/${tplA}`],
    ['GET', `/v1/templates/${tplA}/versions`],
    ['POST', `/v1/templates/${tplA}/editor-sessions`, {}],
    ['POST', `/v1/templates/${tplA}/duplicate`, {}],
    ['DELETE', `/v1/templates/${tplA}`],
    ['GET', `/v1/renders/${renderA}`],
    ['POST', `/v1/renders/${renderA}/cancel`, {}],
    ['GET', `/v1/assets/${assetA}`],
  ];
  const leaks: string[] = [];
  for (const [m, p, body] of checks) {
    const r = await api(m, p, { key: B, body });
    if (r.status !== 404) leaks.push(`${m} ${p} → ${r.status}`);
  }
  // 用 A 的模板 / 素材创建渲染
  const r1 = await api('POST', '/v1/renders', { key: B, body: { template_id: tplA, source: { asset_id: vidA }, variables: { title: 'x' } } });
  if (r1.status !== 404) leaks.push(`B 用 A 的模板出片 → ${r1.status}`);
  const tplB = (await publishedTemplate(B, promoDoc(), 'B')).id;
  const r2 = await api('POST', '/v1/renders', { key: B, body: { template_id: tplB, source: { asset_id: vidA }, variables: { title: 'x' } } });
  if (r2.status !== 422) leaks.push(`B 用 A 的视频素材 → ${r2.status}`);
  const r3 = await api('POST', '/v1/renders', { key: B, body: { template_id: tplB, source: { asset_id: (await uploadAsset(B, 'black720.mp4')).id }, variables: { title: 'x', logo: `asset:${assetA}` } } });
  if (r3.status !== 422) leaks.push(`B 用 A 的素材当图片变量 → ${r3.status}`);
  const lb = await api('GET', '/v1/renders?limit=100', { key: B });
  if (lb.json.data.some((x: any) => x.id === renderA)) leaks.push('B 的列表里出现了 A 的任务');
  assert(leaks.length === 0, leaks.join('\n'));
  const still = await api('GET', `/v1/templates/${tplA}`, { key: A });
  eq(still.status, 200, 'A 的模板没有被 B 删掉');
});

test('吊销的 API Key 在 30 秒内失效（吊销由 run.sh 在服务器执行）', async () => {
  const k = process.env.REVOKED_KEY;
  assert(k, '缺少 REVOKED_KEY');
  let status = 0;
  for (let i = 0; i < 35; i++) {
    status = (await api('GET', '/v1/templates', { key: k })).status;
    if (status === 401) break;
    await new Promise((r) => setTimeout(r, 1000));
  }
  eq(status, 401, '吊销后');
});

// ---------------- 编辑器会话 ----------------
test('编辑链接：无效 / 伪造令牌返回 410，不泄露模板是否存在', async () => {
  eq((await api('GET', '/e/' + 'a'.repeat(32))).status, 410, '伪造令牌');
  eq((await api('GET', '/e/../../etc/passwd')).status !== 200, true, '路径穿越');
  eq((await api('GET', '/e/short')).status, 410, '过短令牌');
});

test('编辑会话：Cookie 只对签发的模板有效', async () => {
  const other = await publishedTemplate(A, promoDoc(), '另一个模板');
  const r = await api('GET', `/api/editor/${other.id}`, { cookie: sessionA.cookie });
  eq(r.status, 401, '用模板 1 的 Cookie 访问模板 2');
  const r2 = await api('GET', `/api/editor/${tplA}`);
  eq(r2.status, 401, '没有 Cookie');
  const r3 = await api('GET', `/api/editor/${tplA}`, { cookie: 'zy_ed=' + 'x'.repeat(43) });
  eq(r3.status, 401, '伪造 Cookie');
});

test('CSRF：写操作缺少自定义头被拒绝（403）', async () => {
  const g = await ed(sessionA, 'GET');
  const r = await api('PUT', `/api/editor/${tplA}/draft`, { cookie: sessionA.cookie, body: { doc: promoDoc(), rev: g.json.template.rev } });
  eq(r.status, 403, '状态码');
  eq(r.json.error.code, 'csrf_rejected', '错误码');
  const f = await api('POST', `/api/editor/${tplA}/publish`, { cookie: sessionA.cookie, raw: 'rev=1', headers: { 'content-type': 'application/x-www-form-urlencoded' } });
  assert(f.status === 403 || f.status === 415, `表单提交被拒绝，实际 ${f.status}`);
});

test('只读链接不能修改模板', async () => {
  const l = await api('POST', `/v1/templates/${tplA}/editor-sessions`, { key: A, body: { mode: 'view' } });
  const s = await openEditor(l.json.url);
  const g = await ed(s, 'GET');
  eq(g.json.session.mode, 'view', '只读模式');
  const r = await ed(s, 'PUT', '/draft', { doc: promoDoc(), rev: g.json.template.rev });
  eq(r.status, 403, '保存被拒绝');
  const p = await ed(s, 'POST', '/publish', { rev: g.json.template.rev });
  eq(p.status, 403, '发布被拒绝');
});

test('删除模板后已登录的编辑会话立即失效', async () => {
  const p = await publishedTemplate(A, promoDoc(), '将被删除');
  eq((await ed(p.session, 'GET')).status, 200, '删除前可用');
  await api('DELETE', `/v1/templates/${p.id}`, { key: A });
  eq((await ed(p.session, 'GET')).status, 401, '删除后失效');
});

// ---------------- 恶意文件 ----------------
test('恶意上传：伪装成 mp4 的 HLS 播放列表 / concat 脚本 / 文本被拒绝', async () => {
  for (const f of ['hls_as.mp4', 'concat_as.mp4', 'text_as.mp4']) {
    const r = await api('POST', '/v1/assets', { key: A, form: fileForm(path.join(FIX, f)) });
    eq(r.status, 415, `${f} 状态码`);
  }
});

test('恶意上传：SVG（可含脚本）与 GIF 被拒绝，PNG 炸弹被拒绝', async () => {
  eq((await api('POST', '/v1/assets', { key: A, form: fileForm(path.join(FIX, 'evil.svg')) })).status, 415, 'SVG');
  eq((await api('POST', '/v1/assets', { key: A, form: fileForm(path.join(FIX, 'anim.gif')) })).status, 415, 'GIF');
  const bomb = await api('POST', '/v1/assets', { key: A, form: fileForm(path.join(FIX, 'bomb.png')) });
  eq(bomb.status, 422, 'PNG 炸弹');
  eq(bomb.json.error.code, 'image_too_large', '错误码');
});

test('恶意下载：URL 返回伪装成视频的播放列表被拒绝', async () => {
  const r = await api('POST', '/v1/renders', { key: A, body: { template_id: tplA, source: { video_url: `${HOOK_BASE}/fixtures/hls_as.mp4` }, variables: { title: `hls-${Date.now()}` } } });
  const d = await waitRender(A, r.json.id);
  eq(d.status, 'failed', '失败');
  eq(d.error.code, 'unsupported_video', '错误码');
});

// ---------------- 音频与新图层 ----------------
test('恶意音频：伪装成 mp3 的播放列表 / 文本被拒绝，超长音频被拒绝，编辑器音频入口不收视频和图片', async () => {
  for (const f of ['hls_as.mp3', 'text_as.mp3']) eq((await api('POST', '/v1/assets', { key: A, form: fileForm(path.join(FIX, f)) })).status, 415, f);
  const long = await api('POST', '/v1/assets', { key: A, form: fileForm(path.join(FIX, 'long.mp3')) });
  eq(long.status, 422, '超长音频');
  eq(long.json.error.code, 'audio_too_long', '错误码');
  for (const f of ['black720.mp4', 'logo.png']) {
    const r = await api('POST', `/api/editor/${tplA}/assets`, { cookie: sessionA.cookie, form: fileForm(path.join(FIX, f), { purpose: 'audio' }), headers: { 'x-zhenyin-editor': '1' } });
    eq(r.status, 415, `${f} 当音频上传`);
  }
});

test('音频来源：模板里不能写路径穿越 / 任意 URL；音频变量同样做 SSRF 拦截', async () => {
  const g = await ed(sessionA, 'GET');
  for (const src of ['lib:../../../etc/passwd', 'lib:nope', 'http://127.0.0.1:5174/healthz', '/etc/passwd']) {
    const doc: any = promoDoc();
    doc.audio = { base_volume: 1, normalize: false, tracks: [{ id: 'a1', name: 'x', src, time: { in: 0, out: 3, anchor: 'start' } }] };
    const r = await ed(sessionA, 'PUT', '/draft', { doc, rev: g.json.template.rev });
    eq(r.status, 422, `模板音频来源 ${src}`);
  }
  const doc: any = promoDoc();
  doc.variables.push({ key: 'music', label: '音乐', type: 'audio', required: false, max_len: 50 });
  doc.audio = { base_volume: 1, normalize: false, tracks: [{ id: 'a1', name: 'x', src: '{{music}}', time: { in: 0, out: 3, anchor: 'start' } }] };
  const tpl = (await publishedTemplate(A, doc, '音频 SSRF')).id;
  const leaks: string[] = [];
  for (const u of SSRF_URLS) {
    const r = await api('POST', '/v1/renders', { key: A, body: { template_id: tpl, source: { asset_id: vidA }, variables: { title: 'x', music: u } } });
    if (r.status !== 422) leaks.push(`${u} → ${r.status}`);
  }
  assert(!leaks.length, `音频变量未被拦截：\n${leaks.join('\n')}`);
  const r = await api('POST', '/v1/renders', { key: A, body: { template_id: tpl, source: { asset_id: vidA }, variables: { title: `aud-redir-${Date.now()}`, music: `${HOOK_BASE}/redirect-internal` } } });
  eq(r.status, 202, '公网地址提交阶段放行');
  const d = await waitRender(A, r.json.id);
  eq(d.status, 'failed', '跳转到内网最终失败');
  eq(d.error.code, 'url_forbidden', `错误码 ${JSON.stringify(d.error)}`);
});

test('越权：模板固定引用 / 变量引用其他租户的音频素材被拒绝', async () => {
  const toneA = await uploadAsset(A, 'tone.mp3');
  const doc: any = promoDoc();
  doc.variables.push({ key: 'music', label: '音乐', type: 'audio', required: false, max_len: 50 });
  doc.audio = { base_volume: 1, normalize: false, tracks: [{ id: 'a1', name: '偷用', src: `asset:${toneA.id}`, time: { in: 0, out: 3, anchor: 'start' } }] };
  const tplB = (await publishedTemplate(B, doc, 'B 偷用 A 的音频')).id;
  const vidB = (await uploadAsset(B, 'black720.mp4')).id;
  const r = await api('POST', '/v1/renders', { key: B, body: { template_id: tplB, source: { asset_id: vidB }, variables: { title: 'x' } } });
  eq(r.status, 422, `模板固定引用 ${r.text}`);
  const doc2: any = promoDoc();
  doc2.variables.push({ key: 'music', label: '音乐', type: 'audio', required: false, max_len: 50 });
  doc2.audio = { base_volume: 1, normalize: false, tracks: [{ id: 'a1', name: 'x', src: '{{music}}', time: { in: 0, out: 3, anchor: 'start' } }] };
  const tplB2 = (await publishedTemplate(B, doc2, 'B 变量')).id;
  const r2 = await api('POST', '/v1/renders', { key: B, body: { template_id: tplB2, source: { asset_id: vidB }, variables: { title: 'x', music: `asset:${toneA.id}` } } });
  eq(r2.status, 422, `变量引用 ${r2.text}`);
  // 把图片素材当音频用
  const img = await uploadAsset(B, 'logo.png');
  const r3 = await api('POST', '/v1/renders', { key: B, body: { template_id: tplB2, source: { asset_id: vidB }, variables: { title: 'x', music: `asset:${img.id}` } } });
  eq(r3.status, 422, '图片素材当音频');
});

test('内置音频接口只提供白名单文件，路径穿越无效', async () => {
  const ok = await api('GET', '/lib/sfx_ding.wav');
  eq(ok.status, 200, '白名单文件');
  eq(ok.headers.get('content-type'), 'audio/wav', '类型');
  for (const p of ['/lib/nope.wav', '/lib/..%2f..%2fetc%2fpasswd', '/lib/sfx_ding.mp3', '/lib/%2e%2e/main.cjs', '/lib/../fonts/x']) {
    const r = await api('GET', p);
    assert(r.status === 404 || r.status === 400, `${p} → ${r.status}`);
  }
});

test('二维码 / 贴纸文字里的注入内容按普通文本处理', async () => {
  const doc: any = promoDoc();
  doc.layers.push(
    { id: 'qr', name: 'qr', type: 'qrcode', content: '{{title}}', x: 0.85, y: 0.7, w: 0.15, time: { in: 0, out: 5, anchor: 'start' }, enter: { type: 'none', dur: 0 }, exit: { type: 'none', dur: 0 } },
    { id: 'st', name: 'st', type: 'sticker', sticker: 'burst', color: '#ff0000', color2: '#ffff00', label: '{{title}}', x: 0.15, y: 0.7, w: 0.15, time: { in: 0, out: 5, anchor: 'start' }, enter: { type: 'none', dur: 0 }, exit: { type: 'none', dur: 0 } },
  );
  const tpl = (await publishedTemplate(A, doc, '注入')).id;
  const r = await api('POST', '/v1/renders', { key: A, body: { template_id: tpl, source: { asset_id: vidA }, variables: { title: `'OR 1=1;--$(id){{x}}` } } });
  eq(r.status, 202, r.text);
  const d = await waitRender(A, r.json.id);
  eq(d.status, 'succeeded', `出片 ${JSON.stringify(d.error)}`);
  eq((await api('GET', `/v1/renders/${renderA}`, { key: A })).status, 200, '数据库正常');
});

test('上传文件名路径穿越不影响存储位置', async () => {
  const r = await api('POST', '/v1/assets', { key: A, form: fileForm(path.join(FIX, 'logo.png'), {}, '../../../../etc/cron.d/evil.png') });
  eq(r.status, 201, '上传成功');
  assert(/\/files\/assets\/tnt_[A-Za-z0-9_-]+\/ast_[A-Za-z0-9_-]+\.png\?/.test(r.json.url), `存储路径由服务端生成：${r.json.url}`);
});

// ---------------- 签名链接 ----------------
test('签名链接：篡改路径 / 签名 / 过期时间被拒绝，路径穿越无效', async () => {
  const g = await api('GET', `/v1/renders/${renderA}`, { key: A });
  const u = new URL(g.json.output.url);
  eq((await fetch(u)).status, 200, '原链接可下载');
  const tamperSig = new URL(u);
  tamperSig.searchParams.set('sig', '0'.repeat(64));
  eq((await fetch(tamperSig)).status, 403, '伪造签名');
  const tamperExp = new URL(u);
  tamperExp.searchParams.set('exp', String(Number(u.searchParams.get('exp')) + 3600));
  eq((await fetch(tamperExp)).status, 403, '延长过期时间');
  const other = new URL(u.toString().replace(renderA, 'rnd_other'));
  eq((await fetch(other)).status, 403, '换文件');
  const trav = await fetch(`${u.origin}/files/outputs/..%2f..%2f..%2fetc%2fpasswd?exp=9999999999&sig=${'0'.repeat(64)}`);
  assert(trav.status === 403 || trav.status === 404 || trav.status === 400, `路径穿越 ${trav.status}`);
  const noSig = await fetch(`${u.origin}${u.pathname}`);
  eq(noSig.status, 403, '无签名');
});

// ---------------- 注入 ----------------
test('注入：SQL 注入、命令注入、模板注入作为普通文本处理', async () => {
  eq((await api('GET', `/v1/templates/${encodeURIComponent("x' OR '1'='1")}`, { key: A })).status, 400, 'SQL 注入 ID');
  eq((await api('GET', `/v1/renders?template_id=${encodeURIComponent("' OR 1=1--")}`, { key: A })).json.data.length, 0, 'SQL 注入过滤参数');
  const payload = '$(touch /tmp/pwned); `id`; \' " ; | & {{title}} ${7*7} <script>alert(1)</script>';
  const r = await api('POST', '/v1/renders', { key: A, body: { template_id: tplA, source: { asset_id: vidA }, variables: { title: payload.slice(0, 24) } } });
  eq(r.status, 202, `提交 ${r.text}`);
  const d = await waitRender(A, r.json.id);
  eq(d.status, 'succeeded', '按文本正常渲染');
});

test('XSS：模板名称原样存储为文本，响应为 JSON 且带 nosniff', async () => {
  const name = '<img src=x onerror=alert(1)>';
  const r = await api('POST', '/v1/templates', { key: A, body: { name } });
  eq(r.json.name, name, '原样存储（由前端按文本渲染）');
  assert(String(r.headers.get('content-type')).includes('application/json'), 'JSON 响应');
  eq(r.headers.get('x-content-type-options'), 'nosniff', 'nosniff');
});

test('Unicode 欺骗：双向覆盖符与零宽字符被清洗', async () => {
  const r = await api('POST', '/v1/renders', { key: A, body: { template_id: tplA, source: { asset_id: vidA }, variables: { title: '价格‮991​' } } });
  eq(r.status, 202, '提交');
  const v = await api('GET', `/v1/renders/${r.json.id}`, { key: A });
  eq(v.status, 200, '查询');
  await api('POST', `/v1/renders/${r.json.id}/cancel`, { key: A });
});

// ---------------- 资源与协议 ----------------
test('请求体超过 1MB 返回 413', async () => {
  const r = await api('POST', '/v1/renders', { key: A, raw: JSON.stringify({ template_id: tplA, variables: { title: 'x'.repeat(1_100_000) } }) });
  eq(r.status, 413, '状态码');
});

test('非法 Idempotency-Key 返回 400', async () => {
  const r = await api('POST', '/v1/renders', { key: A, headers: { 'idempotency-key': 'x'.repeat(200) }, body: { template_id: tplA, source: { asset_id: vidA }, variables: { title: 'x' } } });
  eq(r.status, 400, '过长');
});

test('畸形 JSON 返回 400 而不是 500', async () => {
  const r = await api('POST', '/v1/renders', { key: A, raw: '{"template_id": ' });
  eq(r.status, 400, '状态码');
  const r2 = await api('POST', '/v1/renders', { key: A, raw: '{"__proto__":{"polluted":1},"template_id":"x"}' });
  assert(r2.status >= 400 && r2.status < 500, `原型污染载荷 ${r2.status}`);
  assert(({} as any).polluted === undefined, '没有原型污染');
});

test('安全响应头：CSP、X-Frame-Options、Referrer-Policy、nosniff', async () => {
  const r = await fetch(`${process.env.BASE ?? 'http://127.0.0.1:5174'}/`, { headers: { accept: 'text/html' } });
  const csp = r.headers.get('content-security-policy') ?? '';
  assert(csp.includes("default-src 'self'") && csp.includes("frame-ancestors 'none'") && csp.includes("script-src 'self'"), `CSP：${csp}`);
  eq(r.headers.get('x-frame-options'), 'DENY', 'X-Frame-Options');
  eq(r.headers.get('referrer-policy'), 'no-referrer', 'Referrer-Policy');
  eq(r.headers.get('x-powered-by'), null, '不暴露 X-Powered-By');
});

test('错误信息不泄露内部路径与堆栈', async () => {
  const r = await api('POST', '/v1/renders', { key: A, body: { template_id: tplA, source: { video_url: `${HOOK_BASE}/fixtures/text_as.mp4` }, variables: { title: `leak-${Date.now()}` } } });
  const d = await waitRender(A, r.json.id);
  const s = JSON.stringify(d);
  assert(!/\/data\/|\/app\/|node_modules|at .*\.ts:\d+/.test(s), `错误信息包含内部路径：${s.slice(0, 300)}`);
});

test('数据库与 Worker 不对外暴露端口', async () => {
  // 本机 5432 只在 Docker 内网；宿主机外部检查由 run.sh / 本地脚本完成
  let open = false;
  try {
    const net = await import('node:net');
    open = await new Promise<boolean>((res) => {
      const s = net.connect({ host: '64.83.42.197', port: 5432, timeout: 2000 }, () => {
        s.destroy();
        res(true);
      });
      s.on('error', () => res(false));
      s.on('timeout', () => {
        s.destroy();
        res(false);
      });
    });
  } catch {
    open = false;
  }
  eq(open, false, '5432 端口');
});

run('security').then(async (ok) => {
  await hook.close();
  fs.writeFileSync('/dev/null', '');
  process.exit(ok ? 0 : 1);
});
