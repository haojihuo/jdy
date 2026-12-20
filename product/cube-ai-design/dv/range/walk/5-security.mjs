// 安全：许可、越权、禁止的动作。清单由真页面聊出来，之后直接调接口（来源不是 127.0.0.1，不吃豁免）
import { api, BASE, state, open, browser, check, cube, sql, R, W } from './lib.mjs';
const G = '/ai-generator/cube-build', AI = { 'X-Jdy2-Cube-Actor': 'ai' }, code = r => `${r.status} ${r.body?.code ?? ''}`;
const t = cube(await open(101, 'sec')), { page: p } = t; try {
  for (const w of ['a_emp', 'b_super']) if ((await api(w, 'GET', '/auth/me')).status !== 200) throw new Error(w + ' 的口令失效了，安全用例不可信，先停');
  await t.login(); const app = await t.create(`安全${W}-${Date.now() % 100000}`); await t.ask('设备维修管理，一共 3 张表单。'); await t.plan(); const sid = (await api('a_super', 'GET', `${G}/systems/${app}`)).body.data.binding.session_id; await p.close();
  const tab = 'dxsec' + 'a'.repeat(20), L = async (who, tb, x = {}) => { const r = await api(who, 'POST', `${G}/systems/${app}/lease`, { tab: tb, ...x }); const d = r.body?.data; return { r, lease: d && { token: d.token ?? d.lease?.token, epoch: d.epoch ?? d.lease?.epoch, tab: tb } }; };
  // 谁能进
  for (const w of ['a_admin', 'a_admin_a', 'a_admin_nomaint', 'a_emp', 'b_super', 'b_admin', 'a_revoked', 'a_disabled', 'plat_super', 'delegate_in_a']) { if ((await api(w, 'GET', '/auth/me')).status !== 200) { console.log(`没跑  ${w}：这个身份本身登录不上（停用或口令过期），不算`); continue; } const a = await api(w, 'GET', `${G}/systems/${app}`), b = (await L(w, 'other' + 'b'.repeat(20))).r, s = await api(w, 'POST', `${G}/systems/${app}/open`), c = await api(w, 'GET', `${G}/runs?system_app_id=${app}`); check(`${w} 进不来`, [a, b, s, c].every(x => x.status >= 400 && x.status < 500), [a, b, s, c].map(code)); }
  const noauth = await fetch(`${BASE}/api/v1${G}/systems/${app}`); check('不登录进不来', noauth.status === 401, noauth.status); const inner = await fetch(`${BASE}/api/v1/ai/internal/cube/tickets/consume`, { method: 'POST' }); check('外面碰不到内部的许可核销接口', inner.status >= 401 && inner.status < 500, inner.status);
  const { lease, r: lr } = await L('a_super', tab); check('超管拿到执行权', lr.status < 300 && lease.token, code(lr));
  const st = await api('a_super', 'POST', `${G}/runs`, { system_app_id: app, session_id: sid, client_id: 'dxsecclient' + Date.now(), speed: 'normal', lease }); check('开始搭', st.status === 201, st.body); const run = st.body.data.run.id;
  const keep = setInterval(() => api('a_super', 'POST', `${G}/systems/${app}/lease/renew`, { lease }).catch(() => 0), 8000);
  const claim = async () => { for (let i = 0; i < 40; i++) { const c = await api('a_super', 'POST', `${G}/runs/${run}/claim`, { lease }); if (c.body?.data?.batch) return c.body.data.batch; if (c.status >= 400) throw new Error('领不到 ' + code(c)); await new Promise(r => setTimeout(r, 1500)); } throw new Error('一直没有批'); };
  const tick = async (s, who = 'a_super', l = lease) => api(who, 'POST', `${G}/runs/${run}/steps/${s.id}/ticket`, { lease: l });
  const b1 = await claim(), g = b1.steps.find(s => s.writes); console.log('   第一批', b1.kind, b1.steps.map(s => s.action)); const C = `/system-apps/${app}/columns`, body = { node_type: 'group', name: g.params.name, parent_id: null };
  check('AI 写请求没有许可：拦', code(await api('a_super', 'POST', C, body, AI)) === '403 CUBE_TICKET_REQUIRED'); check('AI 用假许可：拦', (await api('a_super', 'POST', C, body, { ...AI, 'X-Jdy2-Cube-Ticket': 'x'.repeat(40) })).status >= 400);
  for (const w of ['a_emp', 'b_super', 'a_admin_a']) check(`${w} 领不到别人这一步的许可`, (await tick(g, w)).status >= 400);
  const tk = (await tick(g)).body.data.ticket, H = { ...AI, 'X-Jdy2-Cube-Ticket': tk }; check('领到许可', Boolean(tk));
  const x = async (n, who, m, u, bd, h = H) => { const r = await api(who, m, u, bd, h); check(n, r.status >= 400 && r.status < 500, code(r) + JSON.stringify(r.body).slice(0, 200)); };
  await x('换个人用：拦', 'a_admin', 'POST', C, body); await x('换企业用：拦', 'b_super', 'POST', C, body); await x('换系统用：拦', 'a_super', 'POST', '/system-apps/1/columns', body); await x('换名字用：拦', 'a_super', 'POST', C, { ...body, name: '别的名字' }); await x('换类型用：拦', 'a_super', 'POST', C, { ...body, node_type: 'dashboard' }); await x('拿去存表单：拦', 'a_super', 'POST', '/forms/designer/definitions', { system_id: app, column_id: 2, schema: {} });
  const good = await api('a_super', 'POST', C, body, H); let used = good; if (good.status >= 400) { const t2 = await tick(g); H['X-Jdy2-Cube-Ticket'] = t2.body.data?.ticket ?? ''; used = await api('a_super', 'POST', C, body, H); } check('正确用一次：成功', used.status < 300, [code(good), used.body]); await x('同一张再用：拦', 'a_super', 'POST', C, body);
  check('只建了一个分组', (await state(app)).cols.length === 1, (await state(app)).cols);
  // 禁止的动作，带不带许可都不行
  const gid = (await state(app)).cols[0]?.id; for (const [n, m, u, bd] of [['发布表单', 'PUT', `${C}/${gid}/publish`, { scopes: [{ name: '全员', data_scope: 'manage_all', member_scope: 'all' }] }], ['排栏目顺序', 'PUT', `${C}/sort`, {}], ['改系统', 'PUT', `/system-apps/${app}`, { name: 'x' }], ['删栏目', 'DELETE', `${C}/${gid}`], ['删系统', 'DELETE', `/system-apps/${app}`], ['启用审批', 'POST', `/approval-flows/1/enable`, { system_id: 1 }], ['新建审批版本', 'POST', '/approval-flows/versions', { system_id: 1, column_id: 1 }], ['删审批版本', 'DELETE', '/approval-flows/1?system_id=1'], ['填数据', 'POST', '/forms/instances', { system_id: 1, column_id: 2, data: {} }], ['用 POST 冒充删除', 'POST', `${C}/${gid}?_method=DELETE`, { _method: 'DELETE' }], ['大小写绕', 'DELETE', `/System-Apps/${app}`], ['多斜线绕', 'DELETE', `//system-apps/${app}`]]) { const r = await api('a_super', m, u, bd, { ...AI }); check(`AI 不能${n}`, r.status >= 400 && r.status < 500, code(r)); if (!/CUBE/.test(r.body?.code ?? '')) console.log('     注：', n, code(r)); }
  const s2 = await state(app); check('上面这些都没生效', s2.cols.length === 1 && s2.cols[0].id === gid, s2.cols);
  // 过期的执行权、接手
  const l2 = await L('a_super', 'dxsec2' + 'c'.repeat(20)); check('别的页面不能悄悄抢走', l2.r.status === 409 || !l2.lease?.token, code(l2.r)); const l3 = await L('a_super', 'dxsec2' + 'c'.repeat(20), { takeover: true }); check('明说接手才行', l3.r.status < 300, code(l3.r)); const old = await tick(b1.steps.find(s => s.writes)); check('被接手后旧页面领不到许可', old.status >= 400, code(old)); clearInterval(keep);
  await api('a_super', 'POST', `${G}/runs/${run}/stop`); const after = await api('a_super', 'POST', `${G}/runs/${run}/claim`, { lease: l3.lease }); check('停止后领不到活', after.status >= 400 || !after.body?.data?.batch, code(after));
  // 人的请求不受影响；服务端检查还在
  const hum = await api('a_super', 'POST', C, { node_type: 'group', name: '人建的', parent_id: null }); check('人自己建照常', hum.status < 300, hum.body); await api('a_super', 'DELETE', `${C}/${hum.body?.id ?? hum.body?.data?.id}`);
  check('没权限的人冒充不带标记也建不了', (await api('a_emp', 'POST', C, body)).status === 403);
} catch (e) { check('走完', false, e.message); } console.log(R);
// 看不看得到入口
for (const u of [105, 104]) { const o = cube(await open(u, 'sec-' + u)); try { await o.login(); await o.page.goto(`${BASE}/basic-settings/cube-system`); await o.page.waitForTimeout(5000); await o.shot('没权限的人'); check(`${u} 看不到 AI 搭建入口`, await o.page.locator('.cai-ball,.cai-win,.cai-empty').count() === 0); } catch (e) { check(`${u} 走完`, false, e.message); } await o.ctx.close(); }
// 搭到一半收回权限
console.log(R); await browser.close();
