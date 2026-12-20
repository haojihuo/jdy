import axios from 'axios'

/**
 * 与后端通信的 Axios 实例。
 * - 开发：Vite 将 `/api` 代理到 `VITE_DEV_API_ORIGIN`（见 vite.config.ts），`VITE_API_BASE_URL` 通常留空。
 * - 生产：与 Laravel 同域部署时 `VITE_API_BASE_URL` 留空即可，请求走 `/api/v1/...`。
 */
const baseURL = import.meta.env.VITE_API_BASE_URL ?? ''

export const http = axios.create({
  baseURL,
  headers: {
    Accept: 'application/json',
    'Content-Type': 'application/json',
  },
})

http.interceptors.request.use((config) => {
  const envCid = import.meta.env.VITE_COMPANY_ID
  const cid = import.meta.env.DEV
    ? (envCid && envCid !== '' ? envCid : '1')
    : envCid

  if (cid !== undefined && cid !== '') {
    config.headers['X-Company-Id'] = String(cid)
  }
  return config
})
