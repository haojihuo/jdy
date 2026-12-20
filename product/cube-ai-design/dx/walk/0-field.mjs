// node 0-field.mjs 系统 表单名 字段名：打出这个字段真实存下的设置
import { open, browser, state } from './lib.mjs';
const [app, form, label] = process.argv.slice(2); const t = await open(101, 'field'); await t.login(); await t.ctx.close();
const fs = (await state(Number(app))).forms[form].raw.fieldSchema; console.log(JSON.stringify(fs.find(f => f.label === label), null, 1).slice(0, 3500)); console.log(fs.map(f => f.id + ':' + f.label).join(' '));
await browser.close();
