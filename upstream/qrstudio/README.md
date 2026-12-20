# QRStudio

## 项目简介

QRStudio 是一个基于低代码平台嵌入式前端的二维码设置管理项目。该仓库包含前端展示页面、二维码配置界面以及 Spring Boot 后端，主要用于二维码配置与展示场景。

## 当前联调状态

- **二维码配置主链路已与后端契约对齐**（列表 / 统计 / 详情 / 校验 / 增删改启停 / 预览）
- 前端请求真实后端与 CUBE；本机联调用 `frontend/js/config.local.js`（gitignore，不提交）
- 扫码日志、配置记录：后端已实现分页；手机扫码失败页由 `/q/{短码}` 返回（停用/过期/异常/失效等）
- 手机结果页：正式扫码走后端 `/q/{短码}`；样式可先看 `frontend/scan-preview.html`（无需后端），或后端起来后看 `/scan-preview/{scene}`
- 未登录：对接后应 **跳转登录页**（不做结果页）；表单停用 / 无权限结果页已预留，见 `frontend/VALIDATION_RULES.md` §13
- 校验细则与异常原因展示约定见 `frontend/VALIDATION_RULES.md`

## 目录结构

- `frontend/`
  - `index.html`：主前端入口，需用静态 HTTP 服务打开
  - `js/api.js`：业务请求统一入口
  - `js/config.js`：接口地址与宿主 Origin 等
  - `README.md`：前端说明
- `backend/`：Spring Boot 后端（端口 `18080`），详见 `backend/README.md`
- `基础设置/`：原型参考页面
- Excel / 文档：功能与 API 对接清单、开发提示词等

## 主要功能

- 二维码配置管理（嵌入低代码宿主）
- 宿主可通过 `QRStudioHost.getToken()` / `getCompanyId()` 提供身份与企业上下文
- 支持 URL 参数 `source`、`systemId`、`formId`

## 本地联调

1. 复制 `frontend/js/config.local.js.example` → `frontend/js/config.local.js`
2. `apiBaseUrl` 填后端地址（本机 `127.0.0.1:18080` 或同事机器局域网 IP）
3. 后端需已启动，CORS 允许你的前端来源；首次开通企业库见 `backend/README.md`

## 推送说明

代码仓库：`git@gitee.com:huangzifanhong/qrstudio.git`
