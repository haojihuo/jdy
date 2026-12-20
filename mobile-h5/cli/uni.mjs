// 命令行构建入口：不用 HBuilderX 也能出微信小程序的包 / 手机浏览器用的 H5。
//   npm run build:mp   → <仓库>/unpackage/dist/build/mp-weixin（用微信开发者工具导入这个目录）
//   npm run dev:mp     → <仓库>/unpackage/dist/dev/mp-weixin（边改边编译）
//   npm run build:h5   → <仓库>/unpackage/dist/build/h5（部署在平台同域的 /m/ 下，接口走同源相对路径，见 manifest.json 的 h5 段）
//   npm run dev:h5     → 本机开发服务器（接口要反代到网关：设 H5_DEV_PROXY=https://平台域名）
// 源码就是仓库根目录（UNI_INPUT_DIR），这个 cli 目录只放构建依赖。
// 构建前可以设的环境变量：
//   MP_API_ORIGIN   （只对小程序）小程序连哪个后端，如 https://ai.example.com（正式环境必须设；没设连的是测试环境）
//   MP_APPID        换一个小程序发布时填它的 AppID（没设用 manifest.json 里的）
//   UNI_OUTPUT_DIR  换输出目录
import { spawnSync } from 'node:child_process'
import { existsSync, readFileSync, rmSync, writeFileSync } from 'node:fs'
import path from 'node:path'
import { fileURLToPath } from 'node:url'

const here = path.dirname(fileURLToPath(import.meta.url))
const repo = path.resolve(here, '..')
const args = process.argv.slice(2)
const isBuild = args[0] === 'build'
const platformAt = args.indexOf('-p')
const platform = platformAt >= 0 && args[platformAt + 1] ? args[platformAt + 1] : 'mp-weixin'

const env = { ...process.env }
env.UNI_INPUT_DIR = env.UNI_INPUT_DIR || repo
env.UNI_OUTPUT_DIR = env.UNI_OUTPUT_DIR || path.join(repo, 'unpackage', 'dist', isBuild ? 'build' : 'dev', platform)

// H5 要用仓库根目录的 index.html 当模板：vite 的根目录指到仓库根，配置文件仍用本目录的 vite.config.js
// （依赖只装在本目录，vite.config.js 里的 resolveFromCli 负责让仓库根下的源码也能找到它们）
const extraArgs = []
if (platform === 'h5') {
	env.VITE_ROOT_DIR = env.VITE_ROOT_DIR || env.UNI_INPUT_DIR
	if (!args.includes('-c') && !args.includes('--config')) extraArgs.push('--config', path.join(here, 'vite.config.js'))
}

const bin = path.join(here, 'node_modules', '@dcloudio', 'vite-plugin-uni', 'bin', 'uni.js')
if (!existsSync(bin)) {
	console.error('还没装依赖：先在 cli 目录下执行 npm ci')
	process.exit(1)
}
const appid = String(env.MP_APPID || '').trim()
if (appid && !/^wx[0-9a-f]{16}$/.test(appid)) {
	console.error(`MP_APPID 不像小程序的 AppID（wx 加 16 位）：${appid}`)
	process.exit(1)
}
console.log(`源码 ${env.UNI_INPUT_DIR}\n输出 ${env.UNI_OUTPUT_DIR}`)
if (platform === 'h5') {
	console.log('后端 同源相对路径（/api、/crontab/web、/qr），部署路径 /m/')
	if (!isBuild && env.H5_DEV_PROXY) console.log(`开发代理 ${env.H5_DEV_PROXY}`)
} else {
	console.log(`后端 ${env.MP_API_ORIGIN || '（没设 MP_API_ORIGIN，用 utils/core/config.js 里的默认地址：测试环境）'}`)
}
const result = spawnSync(process.execPath, [bin, ...args, ...extraArgs], { stdio: 'inherit', cwd: here, env })
if (result.status === 0 && isBuild && appid && platform === 'mp-weixin') {
	// 换一个小程序发布：manifest.json 里的 AppID 不动，只改输出目录里的 project.config.json
	const file = path.join(env.UNI_OUTPUT_DIR, 'project.config.json')
	const conf = JSON.parse(readFileSync(file, 'utf8'))
	conf.appid = appid
	writeFileSync(file, JSON.stringify(conf, null, 2))
	console.log(`AppID 已换成 ${appid}（${file}）`)
}
if (result.status === 0 && isBuild && platform === 'h5') {
	// static/h5/ 是老版 Vant 页面（写着旧域名，源码不引用），uni 会原样拷进 H5 产物；删掉，免得公开出去
	const legacy = path.join(env.UNI_OUTPUT_DIR, 'static', 'h5')
	if (existsSync(legacy)) {
		rmSync(legacy, { recursive: true, force: true })
		console.log(`已去掉产物里的老页面 ${legacy}`)
	}
}
process.exit(result.status ?? 1)
