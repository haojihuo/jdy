// 搭到一半收回 AI 搭建权限：AI 要停下、说清楚，之后一次也写不进去。node 7-revoke.mjs（用 102，先临时给他 AI 编辑权限，跑完删掉）
import { open, browser, check, cube, sql, R, W, api } from './lib.mjs';
const VIA = process.argv[2] ?? 'api'; // api：超管在「AI 系统设置 → 权限设置」里收回（真实路径）；db：直接删授权行；maintain：收回表单设计维护权限（企业服务里改）
const maintain = (lv) => sql('company_11', `update admin_perm_group_item set access_level='${lv}' where company_id=11 and group_id=(select group_id from admin_perm_group_member where iam_user_id=102 limit 1) and perm_key='formDesignerMaintain'`);
const grant = () => sql('newcube_ai', "insert into ai_acl_grants (company_id,user_id,role,display_name,granted_by,created_at,updated_at) values (11,102,'editor','DX 临时',101,now(),now())");
const revoke = () => sql('newcube_ai', "delete from ai_acl_grants where company_id=11 and user_id=102 and display_name='DX 临时'");
revoke(); grant();
const t = cube(await open(102, 'revoke')), { page: p } = t;
try {
  await t.login(); const app = await t.create(`收回权限${W}-${Date.now() % 100000}`); await t.ask('我们有六十多台设备，坏了要报修，修要花钱得审批，每个月还要巡检。一共 3 张表单。'); await t.plan(); await t.begin(); await t.speed('快');
  await t.say(/购置金额|设备名称/);
  if (VIA === 'api') { const sup = await open(101, 'revoke-admin'); await sup.login(); const g = await api('a_super', 'GET', '/ai-generator/acl/grants'); const items = (g.body?.data?.grants ?? []).filter((x) => Number(x.user_id) !== 102).map((x) => ({ user_id: Number(x.user_id), role: x.role, display_name: x.display_name ?? null })); const r = await api('a_super', 'PUT', '/ai-generator/acl/grants', { grants: items }); console.log('   超管保存权限名单', g.status, r.status, JSON.stringify(r.body).slice(0, 160)); check('超管在权限设置里收回成功', r.status < 300, r.status); await sup.ctx.close(); } else if (VIA === 'maintain') maintain('none'); else revoke(); const at = Date.now(); console.log('   收回权限');
  const saves = () => JSON.stringify(sql('company_11', `select column_id,count(*) n,max(updated_at) u from form_designer_definitions where system_id=${app} group by column_id`)) + JSON.stringify(sql('company_11', `select count(*) n from system_columns where system_app_id=${app}`));
  const s0 = saves(), n0 = t.calls.filter((c) => c.ai).length; let msg = '', how = '超时';
  for (let i = 0; i < 150; i++) { await p.waitForTimeout(1000); if (await p.locator('.cai-strip.is-hold').count()) { msg = await t.strip(); how = '停住'; break; } if (/发布给员工/.test(await t.win())) { msg = await t.win(); how = '搭完了'; break; } }
  await t.shot('收回后'); console.log('   收回后', how, Math.round((Date.now() - at) / 1000), '秒：', msg.slice(0, 200));
  const after = t.calls.filter((c) => c.ai).slice(n0); console.log('   收回后 AI 请求', after.map((c) => c.m + ' ' + c.u.slice(0, 70)).slice(0, 8));
  check('收回后 AI 停下并说清是权限问题', how === '停住' && /权限|没有.*权|无权/.test(msg), [how, msg.slice(0, 200)]);
  check('收回后库里没有新存的东西', saves() === s0, [s0, saves()]);
  const n1 = t.calls.filter((c) => c.ai).length; await p.waitForTimeout(12000); check('停下后不再发 AI 请求', t.calls.filter((c) => c.ai).length === n1);
  const runs = sql('newcube_ai', `select status,pause_reason from ai_cube_runs where system_app_id=${app}`); console.log('   运行', JSON.stringify(runs)); check(`(${VIA}) 后台自动把这次搭建停掉（不再是 running）`, runs.length > 0 && runs.every((r) => r.status !== 'running'), runs);
  await p.reload(); await p.waitForTimeout(4000); check('刷新后 102 看不到 AI 搭建了', await p.locator('.cai-ball:visible, .cai-win:visible').count() === 0 || /权限/.test(await t.win()), await t.win());
  check('页面没有脚本报错', !t.errors.length, t.errors.slice(0, 3));
} catch (e) { check('走完', false, e.message); await t.shot('ERR'); console.log(await t.win()); }
finally { revoke(); if (VIA === 'maintain') maintain('edit'); }
console.log(R); await browser.close();
