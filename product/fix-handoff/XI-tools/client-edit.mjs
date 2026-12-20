// 手机端真实程序：打开一条记录、改数量和价格、重算、打包
import * as M from './mobile.mjs'
import { readFileSync, writeFileSync } from 'node:fs'
const R='/srv/jdy-work/XI/run/',schema=JSON.parse(readFileSync(R+'schema.json','utf8')),rec=JSON.parse(readFileSync(R+'rec.json','utf8'))
const t=M.buildRuntimeFieldTree(schema),d={}; M.resetFormModel(t,d,undefined,'edit'); M.applyRecordToModel(t,rec,d,{fillEmptySubform:true})
const same=M.buildSubmitPayload(t,d,undefined,{mode:'edit'})
d.qty='200'; Object.assign(d,M.computeFormulaUpdates(t,d,{mode:'edit'})); M.applyDefaultFormulasToNewSubformRows(t,d,{recalculate:true})
writeFileSync(R+'edit.json',JSON.stringify([same,M.buildSubmitPayload(t,d,undefined,{mode:'edit'})]))
