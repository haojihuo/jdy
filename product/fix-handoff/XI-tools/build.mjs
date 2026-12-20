import { createRequire } from 'node:module'
import path from 'node:path'
import { writeFileSync } from 'node:fs'
const pc='/srv/jdy-work/XI/vw'
const esbuild=createRequire('/srv/jdy-work/R16/vueweb/package.json')('esbuild')
const r=await esbuild.build({stdin:{contents:`
export { applyDefaultFormulasToRuntimeModel } from '@/views/form-designer/utils/default-value-formula-runtime';
export { computeFormulaUpdatesForFlatModel } from '@/features/formula-editor/runtime/apply-formulas-model';
export { inflateFields } from '@/views/form-designer/utils/schema-state';
export { clearHiddenFieldValues } from '@/views/form-designer/utils/relation-attribute-utils';
export { buildInstanceCreatePayloadFromSchema, buildInstanceEditPayloadFromSchema } from '@/views/cube/system-manage/runtime/instance';
export { runtimeModelToCubeModel, cubeModelToRuntimeModel } from '@/views/cube/system-manage/runtime/form-runtime-adapter';
`,loader:'ts',resolveDir:pc,sourcefile:'e.ts'},absWorkingDir:pc,alias:{'@':path.join(pc,'src')},nodePaths:['/srv/jdy-work/R16/vueweb/node_modules'],bundle:true,plugins:[{name:'stub',setup(b){b.onResolve({filter:/\.vue$|^@\/(router|service|utils\/storage|store|hooks|locales|plugins)|^(axios|pinia|naive-ui|vue-router|vue-i18n|@vueuse\/.*|@sa\/.*|@iconify\/.*|nprogress|element-plus.*)$/},()=>({path:'stub',namespace:'stub'}));b.onLoad({filter:/.*/,namespace:'stub'},()=>({contents:'const f=function(){return p};const p=new Proxy(f,{get:(t,k)=>k==="__esModule"?false:k===Symbol.toPrimitive?()=>"":p,apply:()=>p});module.exports=p',loader:'js'}))}}],write:false,format:'esm',target:'es2022',platform:'node',loader:{'.svg':'text','.png':'text','.css':'empty','.scss':'empty','.json':'json'},external:[],define:{'import.meta.env':'{}'},logLevel:'error',logLimit:8})
writeFileSync('/srv/jdy-work/XI/cmp/pc.mjs',r.outputFiles[0].text); console.log('ok',r.outputFiles[0].text.length)
const mb='/srv/jdy-work/XI/mobile'
const m=await esbuild.build({stdin:{contents:`export { buildRuntimeFieldTree } from '@/pages/runtime/form/runtime-form.js'
export { resetFormModel, applyRecordToModel, buildSubmitPayload } from '@/utils/form-runtime/runtime-model.js'
export { computeFormulaUpdates, applyDefaultFormulasToRuntimeTree, applyDefaultFormulasToNewSubformRows } from '@/utils/form-runtime/formula/runtime-formulas.js'`,loader:'js',resolveDir:mb,sourcefile:'m.js'},absWorkingDir:mb,alias:{'@':mb},nodePaths:['/srv/jdy-work/R16/vueweb/node_modules'],bundle:true,write:false,format:'esm',platform:'node',logLevel:'error',logLimit:5})
writeFileSync('/srv/jdy-work/XI/cmp/mobile.mjs',m.outputFiles[0].text); console.log('mobile ok',m.outputFiles[0].text.length)
