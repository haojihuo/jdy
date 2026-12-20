# 二维码配置正式前端

这是基于根目录原型重新开发的嵌入版前端。根目录 `二维码设置.html` 仅作原型参考，不允许直接修改。

- 不包含左侧导航，由低代码平台宿主提供外壳。
- 当前只实现二维码，条形码不开放入口。
- 所有业务请求集中在 `js/api.js`，走真实后端与 CUBE。
- **本机联调**：复制 `js/config.local.js.example` → `js/config.local.js`，配置 `apiBaseUrl`、Token / 宿主 Origin。该文件已 gitignore。
- **纯前端 Mock**（后端进不去时看 UI）：在 `config.local.js` 设 `useMock: true`；改回 `false` 即连真实后端。
- 可绑定字段与打印模板对齐（前端过滤）：排除 `subform` / `child_table` / `divider` / `tabs` / `query` / `select_data`，且必须有稳定 `code`；保存会附带 `sourceFieldCode`（后端落库另排期）。
- 初始化会先 `POST /auth/bootstrap`（后端走津点云统一外部认证）；无入口权限不进入业务区。
- **iframe 联调**：津点云通过 `postMessage`（`QRSTUDIO_HOST_AUTH`）传递 Token / companyId / userId；二维码校验 `origin` 后写入内存，再 bootstrap。Token 不进 URL / localStorage / Cookie。
- 请求带 `Authorization`（postMessage / `QRStudioHost.getToken()` / `localBearerToken`）、`X-Company-Id`、`X-User-Id`；`credentials: "omit"`。
- 非 localhost 且无 Token → 提示「请从津点云进入二维码页面」。
- API CORS 允许的是本前端 Origin（如 `http://127.0.0.1:5500`），不是津点云壳 Origin。
- 宿主可通过 URL 传入 `source`、`systemId`、`formId`（不要传 Token）。
- 异常配置必须展示 `abnormalReason`（列表 / 详情 / 预览 / 编辑横幅），详见校验文档。

本地预览用静态 HTTP 打开 `frontend/index.html`，不要用 `file://`。跨机联调时后端 CORS 需允许你的前端来源。

详细校验规则见 [VALIDATION_RULES.md](./VALIDATION_RULES.md)。
