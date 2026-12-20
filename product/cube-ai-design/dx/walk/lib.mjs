// 走查公共部分：真浏览器、真登录页。账号口令只从 run/passwords.json 读，不打印
import { createRequire } from 'node:module'; import fs from 'node:fs'; import { execFileSync } from 'node:child_process';
const { chromium } = createRequire('/opt/jdy2-e2e/pw/')('playwright');
export const D = '/srv/jdy-work/DX', C = JSON.parse(fs.readFileSync(`${D}/run/range.json`)), BASE = `http://127.0.0.1:${C.front + 6}`;
const PW = JSON.parse(fs.readFileSync(`${D}/run/passwords.json`));
export const W = Number(process.env.W ?? 1440), H = W >= 1440 ? 900 : 720;
export const browser = await chromium.launch({ args: ['--no-sandbox', '--disable-dev-shm-usage'] });
export const R = { pass: 0, fail: 0 }; export const check = (n, ok, x = '') => { ok ? R.pass++ : R.fail++; console.log(`${ok ? 'PASS' : 'FAIL'}  ${W} ${n}${ok ? '' : '  ' + String(typeof x === 'string' ? x : JSON.stringify(x)).slice(0, 700)}`); };
/** 查库（只读 wrap_DX_*）：走 php，免装驱动 */
export function sql(db, q) { const code = `$e=parse_ini_file("${D}/run/db.env");$h=new PDO("mysql:host=127.0.0.1;charset=utf8mb4;dbname=wrap_DX_".$argv[1],$e["DB_USERNAME"],$e["DB_PASSWORD"]);echo json_encode($h->query($argv[2])->fetchAll(PDO::FETCH_ASSOC),JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE);`; return JSON.parse(execFileSync('php', ['-r', code, db, q], { maxBuffer: 1 << 28 }).toString()); }
const LIVEFILE = `${D}/run/live-tokens.json`; try { Object.assign(LIVE, JSON.parse(fs.readFileSync(LIVEFILE))); } catch { /* 第一次 */ }
process.on('exit', () => { try { fs.writeFileSync(LIVEFILE, JSON.stringify(LIVE), { mode: 0o600 }); } catch { /* 无所谓 */ } });
export async function open(uid, name) {
  const ctx = await browser.newContext({ viewport: { width: W, height: H }, locale: 'zh-CN' }); await ctx.route(u => u.hostname !== '127.0.0.1' && u.protocol.startsWith('http'), r => r.abort());
  const page = await ctx.newPage(), t = { ctx, page, uid, errors: [], bad: [], calls: [] }; let n = 0; const OUT = `${D}/out/${W}`; fs.mkdirSync(OUT, { recursive: true });
  const watch = p => { p.on('pageerror', e => t.errors.push(e.message.slice(0, 300))); p.on('response', r => { const u = r.url().replace(BASE, ''); if (r.status() >= 400 && u.startsWith('/api')) t.bad.push(`${r.status()} ${r.request().method()} ${u.slice(0, 140)}`); }); p.on('request', q => { if (q.method() !== 'GET') t.calls.push({ m: q.method(), u: q.url().replace(BASE, ''), ai: q.headers()['x-jdy2-cube-actor'], tk: !!q.headers()['x-jdy2-cube-ticket'] }); }); }; watch(page); t.watch = watch;
  t.shot = (x, p = page) => p.screenshot({ path: `${OUT}/${name}-${String(++n).padStart(2, '0')}-${x}.png` });
  t.login = async (p = page) => { await p.goto(BASE + '/login'); await p.waitForSelector('input[type=password]', { timeout: 60000 }); const i = p.locator('input:visible'); await i.nth(0).fill(sql('newcube_users', `select mobile from users where id=${uid}`)[0].mobile); await p.locator('input[type=password]:visible').first().fill(PW[uid]); await p.locator('button:visible', { hasText: /^\s*登录\s*$/ }).first().click(); await p.locator('button:visible', { hasText: '选择并登录' }).click({ timeout: 30000 }); await p.waitForURL(u => !u.pathname.startsWith('/login'), { timeout: 60000 }); await p.waitForTimeout(2500); const k = await p.evaluate(() => localStorage.getItem('SOY_token')); if (k) LIVE[uid] = JSON.parse(k); };
  return t;
}
/** 在一个已登录的人身上装搭建用的手势 */
export function cube(t) {
  const { page } = t;
  Object.assign(t, {
    txt: async (s, p = page) => (await p.locator(s).first().innerText({ timeout: 2000 }).catch(() => '')).replace(/\s+/g, ' '),
    strip: (p = page) => t.txt('.cai-strip', p), win: (p = page) => t.txt('.cai-win', p),
    create: async name => { await page.goto(BASE + '/basic-settings/cube-system'); await page.locator('button:visible', { hasText: '新建系统' }).first().click({ timeout: 30000 }); await page.locator('.el-dialog:visible input[placeholder="请输入系统名称"]').fill(name); await page.locator('.el-dialog:visible button', { hasText: '确定' }).click(); await page.waitForSelector('.cai-win', { timeout: 30000, state: 'visible' }); await page.waitForTimeout(1500); t.app = Number(sql('company_11', `select id from system_apps where name='${name}' order by id desc limit 1`)[0]?.id); return t.app; },
    ask: async text => { const a = page.locator('.cai-win textarea').first(); await a.fill(text); await a.press('Enter'); },
    plan: async () => { // 答追问直到清单出来
      for (let i = 0; i < 240; i++) { const w = await t.win(); if (/开始搭|先搭前/.test(w) && await page.locator('.cai-win [data-cube-ai-confirm]').count()) return; const q = page.locator('.cai-win .cai-ask .cai-chip:not([disabled])', { hasText: '推荐' }).first(); if (await q.count()) { await t.onAsk?.(); await q.click(); } await page.waitForTimeout(500); } throw new Error('两分钟没出清单：' + await t.win()); },
    begin: async () => { await page.locator('.cai-win [data-cube-ai-confirm]').first().click(); await page.waitForSelector('.cai-strip', { timeout: 30000 }); },
    speed: s => page.click(`.cai-seg >> text=${s}`), say: (re, ms = 120000, p = page) => p.waitForFunction(x => new RegExp(x).test(document.querySelector('.cai-strip')?.innerText ?? ''), re.source, { timeout: ms, polling: 60 }),
    go: async () => { await page.click('.cai-strip button:has-text("让 AI 继续")'); await page.waitForSelector('.cai-strip:not(.is-hold)'); },
    /** 等搭完；中途停住就报出原因 */
    done: async (ms = 600000) => { const end = Date.now() + ms; let last = ''; while (Date.now() < end) { if (/发布给员工/.test(await t.win())) return true; const s = await t.strip(); if (process.env.V && s !== last) console.log('   ', s.slice(0, 160)); last = s; if (await page.locator('.cai-strip.is-hold').count()) throw new Error('停住了：' + s); await page.waitForTimeout(400); } throw new Error('超时：' + await t.strip()); },
    db: () => state(t.app),
  }); return t;
}
const TK = JSON.parse(fs.readFileSync(`${D}/run/tokens.json`)), LIVE = {}, NAME = { 101: 'a_super', 102: 'a_admin', 105: 'a_emp', 108: 'a_emp2' };
/** 刚在浏览器里登录拿到的身份优先：服务重启后预先存的口令会失效 */
const tokenOf = who => LIVE[who] ?? LIVE[Object.keys(NAME).find(k => NAME[k] === who)] ?? TK[who];
/** 用某个身份直接调接口（走对外入口，来源不是 127.0.0.1，和真实外部请求一样要过权限） */
export async function api(who, method, path, body, headers = {}) {
  const r = await fetch(BASE + '/api/v1' + path, { method, headers: { Authorization: 'Bearer ' + tokenOf(who), Accept: 'application/json', 'Content-Type': 'application/json', ...headers }, body: body === undefined ? undefined : JSON.stringify(body) });
  const s = await r.text(); let j; try { j = JSON.parse(s); } catch { j = s; } return { status: r.status, body: j };
}
/** 真实存下的样子：栏目、每张表单的字段、审批流 */
export async function state(app, who = 'a_super', c = 11) {
  const cols = sql(`company_${c}`, `select id,parent_id,node_type,name,status,version from system_columns where system_app_id=${app} and deleted_at is null order by sort_no,id`), forms = {}, flows = {}; // 表单按栏目名取
  for (const x of cols.filter(x => x.node_type !== 'group')) { const r = await api(who, 'GET', `/forms/designer/definitions?system_id=${app}&column_id=${x.id}`); const d = r.body?.data ?? r.body; const s = d?.schema ?? d?.definition?.schema; forms[x.name] = r.status === 200 ? { id: x.id, def: d?.definition?.id, version: d?.definition?.version, fields: nest(s?.fieldSchema ?? []), raw: s } : { id: x.id, none: r.status }; }
  const has = sql(`company_${c}`, `show tables like 'system\\_${app}\\_approval\\_flows'`).length;
  if (has) for (const f of sql(`company_${c}`, `select * from system_${app}_approval_flows order by id`)) (flows[cols.find(x => x.id == f.column_id)?.name ?? f.column_id] ??= []).push({ ...f, flow: JSON.parse(f.flow_json) });
  return { cols, forms, flows, versions: sql(`company_${c}`, `select column_id,count(*) n from form_designer_definitions where system_id=${app} group by column_id`) };
}
export const brief = f => (f.fields ?? []).map(x => `${x.label}:${x.type}${x.required ? '*' : ''}${x.children?.length ? '(' + x.children.map(y => y.label).join(',') + ')' : ''}`).join(' | ');
/** 存下的是平铺的，子表里的字段带 parentFieldId，归回去再比 */
function nest(a) { const up = x => x.parentFieldId ?? x.parentId ?? x.specialSettings?.parentFieldId; const top = a.filter(x => !up(x) || !a.some(y => y.id === up(x))); for (const x of top) { const k = a.filter(y => up(y) === x.id); if (k.length) x.children = k; } return top; }
