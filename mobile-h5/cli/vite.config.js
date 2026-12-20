import path from 'node:path'
import { fileURLToPath } from 'node:url'
import { defineConfig } from 'vite'
import uni from '@dcloudio/vite-plugin-uni'

const here = path.dirname(fileURLToPath(import.meta.url))

// 依赖只装在 cli/node_modules，源码在仓库根目录：仓库根下的文件 import 第三方包（@wangeditor、jsqr 等）时，
// 按 cli 目录再找一次。小程序构建以前靠 uni 的别名碰巧不需要，H5 构建（vite 根目录 = 仓库根）需要。
function resolveFromCli() {
  const anchor = path.join(here, 'package.json')
  return {
    name: 'jdy2-resolve-from-cli',
    enforce: 'pre',
    async resolveId(source, importer, options) {
      if (!importer || importer === anchor || importer.startsWith(here + path.sep)) return null
      if (!/^(@[\w.-]+\/)?[\w.-]+/.test(source) || source.startsWith('.') || source.startsWith('@/')) return null
      if (/^(\0|virtual:|vue$|@dcloudio\/|uni-|plugin-vue:)/.test(source)) return null
      const first = await this.resolve(source, importer, { ...options, skipSelf: true })
      if (first) return first
      return this.resolve(source, anchor, { ...options, skipSelf: true })
    }
  }
}

// 小程序连哪个后端：构建前设环境变量 MP_API_ORIGIN（如 https://ai.example.com，不带结尾的斜杠）。
// 没设就用 utils/core/config.js 里写的默认地址（测试环境）。
const origin = String(process.env.MP_API_ORIGIN || '').trim().replace(/\/+$/, '')
if (origin && !/^https:\/\/[^/\s]+$/.test(origin)) {
  throw new Error(`MP_API_ORIGIN 要写成 https://域名 的样子（现在是 ${origin}）；微信只让小程序连 https 的合法域名`)
}

// H5 本机开发（npm run dev:h5）：接口是同源相对路径，开发服务器把 /api /crontab /qr /storage 反代到 H5_DEV_PROXY。
// 构建（build:h5）不用它：线上由 nginx 同域转发。
const devProxy = String(process.env.H5_DEV_PROXY || '').trim().replace(/\/+$/, '')
const proxy = devProxy
  ? Object.fromEntries(['/api', '/crontab', '/qr', '/storage'].map((p) => [p, { target: devProxy, changeOrigin: true, secure: false }]))
  : undefined

export default defineConfig({
  plugins: [resolveFromCli(), uni()],
  define: {
    __MP_API_ORIGIN__: JSON.stringify(origin)
  },
  server: proxy ? { proxy } : undefined
})
