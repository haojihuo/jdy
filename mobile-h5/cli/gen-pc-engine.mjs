// 从电脑端源码生成手机端用的公式引擎和「选择数据」查询条件，两端同一份逻辑，避免再次走样。
// 电脑端改了公式 / 默认值 / 选择数据过滤之后重跑一次，把生成的文件一起提交。
//   用法：node gen-pc-engine.mjs <电脑端 vueweb 目录（已打补丁、装好依赖）>
//   产出：utils/form-runtime/generated/pc-form-engine.js、pc-select-data-query.js（不要手改）
import { createRequire } from 'node:module'
import { mkdirSync, writeFileSync } from 'node:fs'
import path from 'node:path'
import { fileURLToPath } from 'node:url'

const here = path.dirname(fileURLToPath(import.meta.url))
const pcRoot = path.resolve(process.argv[2] || '')
const outDir = path.resolve(here, '..', 'utils', 'form-runtime', 'generated')
if (!process.argv[2]) {
	console.error('用法：node gen-pc-engine.mjs <电脑端 vueweb 目录>')
	process.exit(1)
}
const esbuild = createRequire(path.join(pcRoot, 'package.json'))('esbuild')

const BANNER = `/**
 * 自动生成，不要手改。来源：电脑端 vueweb 源码；生成方法见 cli/gen-pc-engine.mjs。
 */
/* eslint-disable */
const jdyHasOwn = (target, key) => Object.prototype.hasOwnProperty.call(target, key)
`

const ENTRIES = {
	'pc-form-engine.js': `
export { applyDefaultFormulasToRuntimeModel, applyDefaultFormulasToSubformRows, listDefaultFormulaInputIssues, resolveDefaultFormulaValue } from '@/views/form-designer/utils/default-value-formula-runtime';
export { applyStaticDefaultToRecord, hasConfiguredFieldDefault, readDefaultFormulaText, readDefaultMode } from '@/views/form-designer/utils/default-value-utils';
export { formulaSyntaxError } from '@/views/form-designer/utils/formula-syntax';
export { computeFormulaUpdatesForFlatModel } from '@/features/formula-editor/runtime/apply-formulas-model';
export { orderFieldDependencies } from '@/features/formula-editor/runtime/formula-dependencies';
export { scanFormulaReferences } from '@/features/formula-editor/utils/formula-atoms';
`,
	'pc-select-data-query.js': `
export { buildLinkageServerQuery, buildSelectDataServerQuery, collectSelectDataFilterFormFieldValues } from '@/views/form-designer/utils/select-data-runtime-utils';
`
}

// 构建小程序时 ** 会被降级成 Math.pow，BigInt 不能用；老系统没有 BigInt 时退回普通四舍五入
const POWER = /BigInt\("10"\) \*\* BigInt\(discardedPlaces\)/
const COEFFICIENT = '  const coefficient = BigInt(integer + fraction);'
function adaptRound(code) {
	if (!POWER.test(code) || !code.includes(COEFFICIENT)) {
		throw new Error('电脑端 ROUND 的写法变了，请先核对 cleanNodePreview.ts 的 evalRound')
	}
	return code
		.replace(POWER, 'BigInt("1" + "0".repeat(discardedPlaces))')
		.replace(COEFFICIENT, `  if (typeof BigInt === "undefined") return Math.round(x * Math.pow(10, n)) / Math.pow(10, n);\n${COEFFICIENT}`)
}

mkdirSync(outDir, { recursive: true })
for (const [name, contents] of Object.entries(ENTRIES)) {
	const result = await esbuild.build({
		stdin: { contents, loader: 'ts', resolveDir: pcRoot, sourcefile: 'entry.ts' },
		absWorkingDir: pcRoot,
		alias: { '@': path.join(pcRoot, 'src') },
		define: { 'Object.hasOwn': 'jdyHasOwn' },
		bundle: true,
		write: false,
		format: 'esm',
		target: 'es2018',
		charset: 'utf8',
		legalComments: 'none',
		logOverride: { bigint: 'silent' }
	})
	let code = result.outputFiles[0].text
	if (name === 'pc-form-engine.js') code = adaptRound(code)
	writeFileSync(path.join(outDir, name), BANNER + code)
	console.log(`${name} ${Math.round(code.length / 1024)} KB`)
}
