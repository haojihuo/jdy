// 真 partner-service（PHP + MySQL）+ 真收件箱接口代码；文件服务、计费、短信是替身
import http from 'node:http'; import fs from 'node:fs'; import { execSync } from 'node:child_process';
const S = JSON.parse(fs.readFileSync('/srv/jdy-work/CP/e2e/seed.json', 'utf8')); const P = 18951;
const U = { ent: [100, 101, 'super_admin', 0], contact: [100, 102, 'member', 0], other: [100, 103, 'member', 0], ent3: [300, 301, 'super_admin', 0], none: [400, 401, 'super_admin', 0],
  partner: [200, 201, 'super_admin', 0], padmin: [200, 202, 'member', 0], pcoop: [200, 203, 'member', 0], pfin: [200, 204, 'member', 0], pstaff: [200, 205, 'member', 0], partner2: [210, 211, 'super_admin', 0], admin: [1, 1, 'super_admin', 1], admin2: [1, 2, 'super_admin', 1] };
const files = { 5001: 100, 5002: 100, 5003: 200 }; const sms = [];
http.createServer((q, r) => { let b = ''; q.on('data', c => b += c); q.on('end', () => { const j = o => { r.setHeader('content-type', 'application/json'); r.end(JSON.stringify(o)); };
  let m = /oss\/files\/(\d+)\/owner$/.exec(q.url); if (m) return j(files[m[1]] ? { found: true, enterprise_id: files[m[1]], trashed: false } : { found: false });
  m = /oss\/files\/(\d+)\/content$/.exec(q.url); if (m) return j({ content_base64: Buffer.from('file-' + m[1]).toString('base64'), mime_type: 'text/plain' });
  if (q.url.startsWith('/sms')) { sms.push(JSON.parse(b)); return j({ data: { sent: true } }); }
  j({ code: 'OK', data: { ok: true, order_no: 'PN' + Date.now(), status: 'FROZEN', penalty: { status: 'FROZEN', frozen_cash_cents: 0, frozen_typed_cents: 0, arrears_cents: 0 } } }); }); }).listen(18950, '127.0.0.1');
const api = async (who, method, path, body) => { const [c, u, role, pa] = U[who]; const r = await fetch(`http://127.0.0.1:${P}/api/v1/partner${path}`, { method, body: body && JSON.stringify(body), headers: { 'content-type': 'application/json', accept: 'application/json', 'x-partner-gateway-token': 'test-gateway-token', 'x-company-id': c, 'x-user-id': u, 'x-company-role': role, 'x-platform-admin': pa } });
  const text = await r.text(); let j = null; try { j = JSON.parse(text); } catch {} return { s: r.status, text, j, d: j?.data }; };
let n = 0, bad = 0; const ok = (name, c, extra = '') => { n++; if (!c) bad++; console.log(`${c ? 'PASS' : 'FAIL'} ${n} ${name}${c ? '' : ' ' + String(extra).slice(0, 300)}`); };
const E = '/score/complaints', M = '/score/me/complaints', A = '/admin/score/complaints';
const inbox = () => { execSync('php artisan partner:notify-dispatch && php artisan partner:notify-dispatch', { cwd: `/srv/jdy-work/CP/${process.env.TREE}/partner-service` }); return fs.existsSync('/srv/jdy-work/CP/e2e/inbox.jsonl') ? fs.readFileSync('/srv/jdy-work/CP/e2e/inbox.jsonl', 'utf8').trim().split('\n').filter(Boolean) : []; };
const SECRET = '少了两张表这句话只给平台看'; const mk = (type, extra = {}) => ({ target: 'coop:' + S.coop, type, content: SECRET, evidence: ['5001'], ...extra });
const hidden = async (no, when) => { const l = await api('partner', 'GET', M); ok(when + '：服务商列表没有', l.s === 200 && !l.text.includes(no), l.text);
  const d = await api('partner', 'GET', `${M}/${no}`), f = await api('partner', 'GET', `${M}/CP260101ZZZZZZ`); ok(when + '：详情和不存在的单答得一样', d.s === 404 && d.text === f.text, d.text);
  const x = await api('partner', 'POST', `${M}/${no}/defense`, { content: 'x' }), y = await api('partner', 'POST', `${M}/CP260101ZZZZZZ/defense`, { content: 'x' }); ok(when + '：申辩也一样', x.s === 404 && x.text === y.text, x.text);
  ok(when + '：附件打不开', (await api('partner', 'GET', '/files/5001')).s === 403);
  const t = await api('partner', 'GET', '/todos?status=ALL'), k = await api('partner', 'GET', '/notifications'); ok(when + '：待办和通知没有', t.s === 200 && k.s === 200 && !(t.text + k.text).includes(no) && !(t.text + k.text).includes('投诉'), t.text + k.text); };

// 一、发起
const t = await api('ent', 'GET', '/score/complaint-targets'); ok('能选的只有还能投诉的合作', t.d?.items?.length === 1 && t.d.items[0].target === 'coop:' + S.coop, t.text);
ok('不是对接人的员工没有可选', (await api('other', 'GET', '/score/complaint-targets')).d?.empty_reason === 'NOT_CONTACT');
ok('没合作过的企业没有可选', (await api('none', 'GET', '/score/complaint-targets')).d?.empty_reason === 'NO_RELATION');
ok('没合作过的企业不能投诉', (await api('none', 'POST', E, mk('QUALITY'))).s === 403);
ok('不是对接人的员工不能投诉', (await api('other', 'POST', E, mk('QUALITY'))).s === 403);
ok('过期的合作不能投诉', (await api('ent', 'POST', E, mk('QUALITY', { target: 'coop:' + S.expired }))).s === 403);
const two = await Promise.all([api('contact', 'POST', E, mk('QUALITY')), api('contact', 'POST', E, mk('QUALITY'))]);
ok('连点两次只建一张', two.map(r => r.s).sort().join() === '200,409', two.map(r => r.text).join());
const no = two.find(r => r.s === 200).d.complaint_no; ok('重复时带回原单号', two.find(r => r.s === 409).j.data.complaint_no === no);
// 二、受理前
await hidden(no, '待受理'); ok('平台能看附件', (await api('admin', 'GET', '/files/5001')).s === 200);
ok('平台有待办并带单号', (await api('admin', 'GET', '/todos')).text.includes(no));
ok('别家企业打不开', (await api('ent3', 'GET', `${E}/${no}`)).s === 404);
// 三、受理
ok('受理成功', (await api('admin', 'POST', `${A}/${no}/accept`, {})).d?.status === 'DEFENDING');
const pd = await api('partner', 'GET', `${M}/${no}`); ok('受理后服务商能看内容', pd.s === 200 && pd.text.includes(SECRET)); ok('受理后附件能看', (await api('partner', 'GET', '/files/5001')).s === 200);
ok('合作管理能看，财务和普通员工不能', (await api('pcoop', 'GET', `${M}/${no}`)).s === 200 && (await api('pfin', 'GET', `${M}/${no}`)).s === 403 && (await api('pstaff', 'GET', `${M}/${no}`)).s === 403 && (await api('pstaff', 'GET', '/files/5001')).s === 403);
ok('别的服务商看不到', (await api('partner2', 'GET', `${M}/${no}`)).s === 404 && (await api('partner2', 'GET', '/files/5001')).s === 403);
let box = inbox(); const entGot = x => box.filter(l => /"adminid":"10[12]"/.test(l) && l.includes(x)).length;
ok('企业收到「已受理」（发起人和超管各一条）', entGot('投诉已受理') === 2, box.join('\n'));
ok('服务商收到的通知带单号、能点开', box.some(l => /"adminid":"20\d"/.test(l) && l.includes('收到一条投诉') && l.replaceAll('\\/', '/').includes(`/partner-center/score?tab=complaints&no=${no}`)), box.join('\n'));
ok('服务商待办带单号', (await api('partner', 'GET', '/todos')).text.includes(no));
// 四、申辩、补充、调解、裁定
ok('申辩成功', (await api('padmin', 'POST', `${M}/${no}/defense`, { content: '客户临时改了需求', evidence: ['5003'] })).s === 200); ok('申辩后待办销掉', !(await api('partner', 'GET', '/todos')).text.includes(no));
ok('企业能看申辩附件', (await api('ent', 'GET', '/files/5003')).s === 200);
ok('企业补充证据', (await api('contact', 'POST', `${E}/${no}/supplement`, { content: '补一份', evidence: ['5002'] })).s === 200); ok('服务商能看补充的附件', (await api('partner', 'GET', '/files/5002')).s === 200);
ok('发起调解', (await api('admin', 'POST', `${A}/${no}/mediate`, { note: '建议各让一步' })).d?.status === 'MEDIATING');
const ruled = await api('admin', 'POST', `${A}/${no}/rule`, { ruling: 'UPHELD', note: '合同写明包含这两张表' }); ok('紧接着裁定成立并出处罚单', ruled.d?.status === 'RULED' && !!ruled.d?.penalty?.penalty_no, ruled.text);
box = inbox(); ok('企业收到调解通知', entGot('平台发起调解') === 2, box.join('\n')); ok('企业也收到裁定通知', entGot('投诉裁定：成立') === 2, box.join('\n'));
ok('服务商收到裁定通知', box.some(l => /"adminid":"20\d"/.test(l) && l.includes('投诉裁定')));
// 五、申诉（双人）
const pn = ruled.d.penalty.penalty_no; const ap = await api('partner', 'POST', '/score/me/appeals', { target_type: 'PENALTY', target_id: pn, reason: '需求是客户临时加的' }); ok('服务商申诉', ap.s === 200, ap.text);
ok('重复申诉被拒', [409, 422].includes((await api('partner', 'POST', '/score/me/appeals', { target_type: 'PENALTY', target_id: pn, reason: '再来' })).s));
const an = ap.d?.appeal_no; const own = await api('admin', 'POST', `/admin/score/appeals/${an}/decide`, { result: 'UPHELD', note: '我自己复核' }); ok('原裁定人复核被拒', own.s >= 400, own.text);
const dec = await api('admin2', 'POST', `/admin/score/appeals/${an}/decide`, { result: 'UPHELD', note: '换人复核，申诉成立' }); ok('另一人复核通过', dec.s === 200, dec.text); ok('投诉结案', (await api('ent', 'GET', `${E}/${no}`)).d?.status === 'CLOSED');
// 六、受理前撤回
const w = (await api('ent', 'POST', E, mk('ATTITUDE', { evidence: ['5001'] }))).d.complaint_no; files[5001] = 100;
ok('别的员工不能撤回', (await api('other', 'POST', `${E}/${w}/withdraw`, {})).s === 403); ok('撤回成功', (await api('ent', 'POST', `${E}/${w}/withdraw`, { reason: '谈好了' })).d?.status === 'WITHDRAWN');
const wl = await api('partner', 'GET', M); ok('受理前撤回：服务商列表没有、总数不算', !wl.text.includes(w) && wl.d.total === 1, wl.text);
ok('受理前撤回：详情 404', (await api('partner', 'GET', `${M}/${w}`)).s === 404); ok('撤回后平台不能再受理', (await api('admin', 'POST', `${A}/${w}/accept`, {})).s === 409);
// 七、不予受理、接受调解、受理后撤回
const r = (await api('ent', 'POST', E, mk('OVERCHARGE'))).d.complaint_no; ok('不予受理要写理由', (await api('admin', 'POST', `${A}/${r}/reject`, {})).s === 422); ok('不予受理', (await api('admin', 'POST', `${A}/${r}/reject`, { reason: '材料不足' })).d?.status === 'NOT_ACCEPTED');
ok('不予受理：服务商看不到', !(await api('partner', 'GET', M)).text.includes(r) && (await api('partner', 'GET', `${M}/${r}`)).s === 404);
const s = (await api('contact', 'POST', E, mk('SLOW_RESPONSE'))).d.complaint_no; await api('admin', 'POST', `${A}/${s}/accept`, {}); await api('admin', 'POST', `${A}/${s}/mediate`, { note: '和解' });
ok('别的员工不能接受调解', (await api('other', 'POST', `${E}/${s}/mediation-accept`, {})).s === 403); ok('接受调解后和解结案', (await api('contact', 'POST', `${E}/${s}/mediation-accept`, {})).d?.ruling === 'SETTLED');
const v = (await api('ent', 'POST', E, mk('OTHER'))).d.complaint_no; await api('admin', 'POST', `${A}/${v}/accept`, {}); await api('ent', 'POST', `${E}/${v}/withdraw`, {}); ok('受理后撤回的服务商仍能看', (await api('partner', 'GET', `${M}/${v}`)).d?.status === 'WITHDRAWN');
box = inbox(); ok('受理前撤回、不予受理的，从没给服务商发过任何消息', !box.some(l => /"adminid":"20\d"/.test(l) && (l.includes(w) || l.includes(r))) && !sms.some(x => JSON.stringify(x).includes(w) || JSON.stringify(x).includes(r)), '');
console.log(`TOTAL ${n} FAIL ${bad}`); process.exit(bad ? 1 : 0);
