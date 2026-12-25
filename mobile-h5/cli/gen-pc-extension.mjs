// 从电脑端源码生成手机端用的「扩展」绑定规则（读配置、收集入参、换算填值），两端同一份逻辑。
// 电脑端改了 views/ai-tools/shared/binding.ts 之后重跑一次，把生成的文件一起提交。
//   用法：node gen-pc-extension.mjs <电脑端 vueweb 目录（已打补丁、装好依赖）> [输出目录，默认 utils/extension/generated]
//   产出：pc-binding.js（不要手改）
import { createRequire } from 'node:module'
import { mkdirSync, writeFileSync } from 'node:fs'
import path from 'node:path'
import { fileURLToPath } from 'node:url'

const here = path.dirname(fileURLToPath(import.meta.url))
if (!process.argv[2]) {
	console.error('用法：node gen-pc-extension.mjs <电脑端 vueweb 目录> [输出目录]')
	process.exit(1)
}
const pcRoot = path.resolve(process.argv[2])
const outDir = path.resolve(process.argv[3] || path.join(here, '..', 'utils', 'extension', 'generated'))
const esbuild = createRequire(path.join(pcRoot, 'package.json'))('esbuild')

const NAMES = [
	'readAiBindings', 'findField', 'ownerSubformId', 'buildDynamicOutputs', 'promptInputSpecs', 'collectInputs', 'isEmptyValue',
	'needsDirectory', 'ensureDirectory', 'convertOutputForField', 'filledSubformRows', 'mergeByMode', 'displayValue'
]

const result = await esbuild.build({
	stdin: { contents: `export { ${NAMES.join(', ')} } from '@/views/ai-tools/shared/binding';`, loader: 'ts', resolveDir: pcRoot, sourcefile: 'entry.ts' },
	absWorkingDir: pcRoot,
	alias: { '@': path.join(pcRoot, 'src') },
	plugins: [{
		name: 'h5-directory',
		// 通讯录走手机端自己的接口和缓存
		setup(b) {
			b.onResolve({ filter: /^@\/features\/member-picker$/ }, () => ({ path: '@/utils/extension/directory.js', external: true }))
		}
	}],
	define: { 'Object.hasOwn': 'jdyHasOwn' },
	// 用手机端自己的 vue，不另带一份
	external: ['vue'],
	bundle: true,
	write: false,
	format: 'esm',
	target: 'es2018',
	charset: 'utf8',
	legalComments: 'none'
})
const code = result.outputFiles[0].text
if (/\baxios\b|element-plus/.test(code)) throw new Error('电脑端 binding.ts 多引用了界面或网络库，请先核对再生成')
const banner = `/**
 * 自动生成，不要手改。来源：电脑端 views/ai-tools/shared/binding.ts；生成方法见 cli/gen-pc-extension.mjs。
 */
/* eslint-disable */
const jdyHasOwn = (target, key) => Object.prototype.hasOwnProperty.call(target, key)
`
mkdirSync(outDir, { recursive: true })
writeFileSync(path.join(outDir, 'pc-binding.js'), banner + code)
console.log(`pc-binding.js ${Math.round(code.length / 1024)} KB`)
