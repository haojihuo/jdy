// 用电脑端、手机端真实程序算出提交内容：node client.mjs > client.json
import * as P from './pc.mjs'
import * as M from './mobile.mjs'
import { readFileSync, writeFileSync } from 'node:fs'
const schema=JSON.parse(readFileSync('/srv/jdy-work/XI/run/schema.json','utf8'))
const values=[{name:'甲单',qty:'100',price:'100',hid:'0.5',lines:[{lq:'3',lp:'0.1'},{lq:'2.5',lp:'19.99'}]},{name:'',qty:'0.1',price:'0.2',hid:'',lines:[]},{name:'乙',qty:'-3',price:'12345.678',hid:'1',lines:[{lq:'',lp:''},{lq:'7',lp:''}]},{name:'丙',qty:'',price:'5',hid:'',lines:[{lq:'1000000',lp:'0.000001'}]}]
const out=[]
for(const v of values){
  { const f=P.inflateFields(structuredClone(schema)),m=structuredClone(v); const flat=f.filter(x=>x.type!=='subform').map(x=>({key:x.id,label:x.label,type:x.type,specialSettings:x.specialSettings}))
    for(let i=0;i<3;i++){P.clearHiddenFieldValues(f,m);Object.assign(m,P.computeFormulaUpdatesForFlatModel(m,flat,{numberEmptyValue:''}));P.applyDefaultFormulasToRuntimeModel(f,m,{recalculate:true})}
    out.push({who:'电脑端',p:P.buildInstanceCreatePayloadFromSchema(structuredClone(schema),P.runtimeModelToCubeModel(m,schema))}) }
  { const t=M.buildRuntimeFieldTree(structuredClone(schema)),d={}; M.resetFormModel(t,d); Object.assign(d,structuredClone(v)); for(let i=0;i<3;i++){Object.assign(d,M.computeFormulaUpdates(t,d));M.applyDefaultFormulasToRuntimeTree(t,d,{recalculate:true})} out.push({who:'手机端',p:M.buildSubmitPayload(t,d)}) }
}
writeFileSync('/srv/jdy-work/XI/run/client.json',JSON.stringify(out)); console.log(out.length,'份')
