import fs from 'node:fs'; import { D, state, brief, open, browser, check, cube, sql, R, W } from './lib.mjs';
const t = cube(await open(Number(process.env.U ?? 101), 'three')), { page } = t; const t0 = Date.now(), sec = () => Math.round((Date.now() - t0) / 1000);
try { await t.login(); const app = await t.create(`设备管理${W}-${Date.now() % 100000}`); console.log('系统', app); await t.shot('新建后');
  t.onAsk = async () => { if (!t.asked) { t.asked = 1; await t.shot('追问'); } };
  await t.ask('我们有六十多台设备，坏了要报修，修要花钱得审批，每个月还要巡检。一共 3 张表单。'); await page.waitForTimeout(2500); await t.shot('说需求'); await t.plan(); console.log('清单', sec(), await t.win()); await t.shot('清单');
  await t.begin(); const b = Date.now(); await page.waitForTimeout(6000); await t.shot('开搭'); await page.waitForTimeout(15000); await t.shot('搭着'); await t.done(); console.log('搭完用时', Math.round((Date.now() - b) / 1000)); await t.shot('搭完'); console.log(await t.win());
  const s = await state(app); fs.writeFileSync(`${D}/out/state-three-${W}.json`, JSON.stringify(s)); fs.writeFileSync(`${D}/out/app-${W}.txt`, String(app));
  console.log(s.cols.map(c => `${c.id} ${c.parent_id} ${c.node_type} ${c.name}`)); for (const [k, v] of Object.entries(s.forms)) console.log(k, v.def, brief(v)); console.log('审批', JSON.stringify(Object.entries(s.flows).map(([k, v]) => [k, v.map(f => [f.status, f.version, f.flow])])).slice(0, 3000)); console.log('存了几次', s.versions);
  const f = n => s.forms[n]?.fields ?? [], g = (n, l) => f(n).find(x => x.label === l);
  check('三张表单都存下', ['设备档案', '维修申请', '巡检记录'].every(n => f(n).length > 5), Object.keys(s.forms)); check('每张只存一次', s.versions.length === 3 && s.versions.every(v => v.n == 1), s.versions);
  check('关联指向设备档案', Number(g('维修申请', '维修设备')?.specialSettings?.sourceColumnId) === s.forms['设备档案'].id, g('维修申请', '维修设备')); check('公式在', JSON.stringify(g('维修申请', '更换配件')).includes('formula') || /\*/.test(JSON.stringify(g('维修申请', '更换配件'))), g('维修申请', '更换配件')); check('审批草稿 1 条，没启用', s.flows['维修申请']?.length === 1 && s.flows['维修申请'][0].status === 'draft', s.flows);
  check('一张表单也没有被发布', sql('company_11', `select count(*) n from form_publish where system_app_id=${app}`)[0].n == 0, sql('company_11', `select column_id,status,published_by from form_publish where system_app_id=${app}`)); check('页面没有脚本报错', !t.errors.length, t.errors);
} catch (e) { check('走完', false, e.message); await t.shot('ERR'); console.log('窗', await t.win(), '\n条', await t.strip(), page.url()); }
console.log('脚本报错', t.errors, '\n接口报错', t.bad.slice(0, 30)); console.log(t.calls.filter(c => c.ai).map(c => `${c.m} ${c.u} ${c.tk}`)); console.log(R); await browser.close();
