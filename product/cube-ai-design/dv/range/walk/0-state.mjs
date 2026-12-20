// node 0-state.mjs 系统编号...：用新登录的身份读出真实存下的样子
import { state, brief, open, browser } from './lib.mjs';
const t = await open(101, 'state'); await t.login(); await t.ctx.close();
for (const a of process.argv.slice(2)) { const s = await state(Number(a)); console.log('== 系统', a, s.cols.map(c => c.name).join('、'), '存的次数', JSON.stringify(s.versions)); for (const [k, v] of Object.entries(s.forms)) console.log('  ', k, v.none ? '没存过 ' + v.none : brief(v)); for (const [k, v] of Object.entries(s.flows)) console.log('   审批', k, v.map(f => f.status + ' 节点' + f.node_count)); }
await browser.close();
