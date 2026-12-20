# 津点云平台（AI 小程序版）

UniApp（Vue 3）移动端，对接 PC 端表单设计器与运行态。主要能力：登录、栏目导航、**表单运行态**（22 种字段、标签页/子表、默认值与公式）。同一份源码既能出 H5，也能出**微信小程序**；这个仓库交付的是微信小程序。

后端是「津点云平台（AI 版）」（仓库 `jindianyunpingtaiaiban`），服务器怎么装看那个仓库的 `部署文档.md`。小程序这边没有服务器要装：构建出一个目录，用微信开发者工具上传，在微信公众平台提交审核、发布。

---

## 手机版 H5（手机浏览器直接打开，2026-12 起主交付形态）

- 地址：`<平台域名>/m/`（例 `https://cloud.ddjfb-jdy.com/m/`）。hash 路由，刷新不 404；PC「二维码配置」生成的 `/m/?cid=…#/pages/...` 链接照常可用。
- 接口全走同源相对路径（`/api`、`/crontab/web`、`/qr`），不需要 `MP_API_ORIGIN`。
- 构建：`cd cli && npm ci && npm run build:h5` → `unpackage/dist/build/h5`；本机调试 `H5_DEV_PROXY=https://平台域名 npm run dev:h5`。
- 部署：服务器上跑 `server/29-mobile-h5.sh`（构建到 `/opt/jdy2/mobile-h5/dist`，nginx 加 `/m/`）。
- 运行时开关 `static/config/app-config.js`：`WECHAT_OA_LOGIN`（微信内公众号静默登录）、`SMS_LOGIN`（短信验证码登录，需后端支持）、`SMS_RESET_PASSWORD`（忘记密码），默认都关。
- 登录用 `client=h5`（上游原生支持）；未登录一律去登录页，入口不再必须带 `?cid=`（带了就当默认企业）。「我的 → 切换企业」重新验证后换企业。
- 小程序专用能力在 H5 的替代：扫码 = 浏览器相机 + 相册选图识别（`utils/mp/scan.js`）；订阅消息 = 站内消息；分享 = 系统分享 / 复制链接（`utils/mp/share.js`）；小程序码 = 不可用（用网页二维码）。

## 微信小程序：构建和发布

### 1. 构建（命令行，不需要 HBuilderX）

要求 Node 18 以上（实测 Node 22）。

```bash
cd cli
npm ci                                         # 只装构建依赖，装一次
# 正式环境：先说明小程序连哪个后端（https://域名，不带结尾斜杠），再构建
export MP_API_ORIGIN=https://你的正式域名        # Windows PowerShell：$env:MP_API_ORIGIN='https://你的正式域名'
npm run build:mp
```

输出在仓库根目录的 `unpackage/dist/build/mp-weixin`。

| 环境变量 | 作用 | 不设时 |
|---|---|---|
| `MP_API_ORIGIN` | 小程序连哪个后端。只认 `https://域名`，写错直接报错 | 连测试环境 `https://jdy-cloud.jdyclouds.com`（**正式发布必须设**） |
| `MP_APPID` | 换一个小程序发布时填它的 AppID | 用 `manifest.json` 里 `mp-weixin.appid`（现在是测试时用的那个小程序） |
| `UNI_OUTPUT_DIR` | 换输出目录 | `unpackage/dist/build/mp-weixin` |

构建时终端第三行会打印「后端 …」，发布前看一眼是不是正式域名。接口、消息中心（`/crontab/web`）、二维码（`/qr`）都走这一个域名。

边改边看：`npm run dev:mp`，输出在 `unpackage/dist/dev/mp-weixin`。

用 HBuilderX 也能构建（发行 → 小程序-微信），但它不认 `MP_API_ORIGIN`，要先把 `utils/core/config.js` 里的默认地址改成正式域名。

### 2. 微信公众平台（mp.weixin.qq.com）上要先配好的

需要小程序的**管理员**扫码（或者把操作的人加成「开发者」成员，上传代码只要开发者权限；改服务器域名、取 AppSecret、提交审核和发布要管理员）。

| 位置 | 填什么 |
|---|---|
| 开发管理 → 开发设置 → 服务器域名 | `request 合法域名`、`uploadFile 合法域名`、`downloadFile 合法域名` 三项都填 `https://你的正式域名`（`socket 合法域名` 不用填，小程序现在没用长连接）。域名要备案、证书要有效；这几项一个月能改的次数有限，想好再填 |
| 开发管理 → 开发设置 → AppSecret | 生成后交给部署服务器的人，写进服务器 `/opt/jdy2/jdy2.conf` 的 `JDY2_MP_APPSECRET`（只显示一次，不要发群里、不要写进仓库） |
| 订阅消息 | 要用审批提醒等订阅消息时，在这里选模板，把模板 ID 给部署服务器的人（`JDY2_MP_SUBSCRIBE_TEMPLATES`） |
| 成员管理 | 把要上传代码的人加成开发者；体验版要给谁看，加成体验成员 |

服务器那边对应的四项配置（`JDY2_MP_APPID`、`JDY2_MP_APPSECRET`、`JDY2_MP_ENV_VERSION`、`JDY2_MP_SUBSCRIBE_TEMPLATES`）见后端仓库 `部署文档.md` 的「小程序」一节。没配时小程序能登录、能用，只是小程序码、订阅消息这几样不出来。

### 3. 上传、审核、发布

1. 装「微信开发者工具」，用有开发者权限的微信扫码登录。
2. 导入项目，目录选 `unpackage/dist/build/mp-weixin`，AppID 会自动带出来。
3. 先在工具里点一遍：登录、进系统、打开一张表单、提交。请求报「不在合法域名列表」就是第 2 步的域名没配或者没生效。
4. 右上角「上传」，填版本号和备注 → 公众平台「版本管理」里出现开发版本，可以先设成体验版让同事试。
5. 「提交审核」→ 审核通过后「发布」。
6. 发布以后，把服务器 `jdy2.conf` 的 `JDY2_MP_ENV_VERSION` 从 `trial` 改成 `release`，重跑 `apply-overlay.sh backend`（否则 PC 端生成的小程序码打开的还是体验版）。

以后每次改了代码：重新构建 → 上传 → 提交审核 → 发布。后端域名没变就不用动公众平台的设置。

### 4. 现状

- 命令行构建在 Windows 上实测通过（约 20 秒，508 个文件，1.8 MB，没超过 2 MB 的主包上限但余量不多）；Linux / macOS 上没试过。
- `MP_API_ORIGIN`、`MP_APPID` 两个开关构建过、看过产物里的地址和 AppID 换对了；**用正式域名真机跑一遍还没做过**（正式服务器还没装）。
- 上传到微信、提交审核这几步只能由有小程序权限的人在微信开发者工具里做。

---

## 技术栈

- Vue 3 + UniApp（H5）
- Pinia（`store/`）
- 路径别名：`@/` → 项目根目录

---

## 目录结构

```
vue_uniapp/
├── api/                 后端接口封装（按业务域拆分，不含 UI 逻辑）
├── components/          可复用组件（跨页面）
├── pages/               页面（路由入口，见 pages.json）
├── router/              路由守卫、登录跳转
├── store/               Pinia 状态（用户、系统、菜单等）
├── static/              静态资源
├── styles/              全局样式
├── utils/               纯 JS 工具（无 Vue 组件，见下文）
├── doc/                 对齐说明、golden 测试数据
├── App.vue              应用入口
├── main.js
└── pages.json           页面路由注册
```

### api/ — 接口层

| 文件 | 作用 |
|------|------|
| `form.js` | 表单定义、实例 CRUD、分享链接 |
| `org.js` | 组织成员、部门树 |
| `oss.js` | 文件上传 |
| `auth.js` / `user.js` | 登录、用户信息 |
| `system.js` / `company.js` / `menu.js` / `column.js` | 系统、订阅、栏目 |

HTTP 封装在 `utils/core/request.js`（统一 Token、401 跳登录）。

**约定**：`api/` 只发请求、解析响应；业务规则放 `utils/`。

### pages/ — 页面层

| 目录 | 作用 |
|------|------|
| `login/` | 登录、微信 OAuth |
| `home/` | 首页入口 |
| `system/`、`column/` | 选系统、选栏目 |
| `single/` | 对外薄入口（分享链接 redirect 到 runtime） |
| **`runtime/`** | **运行态实现页**（表单、仪表盘、聚合） |
| `message/`、`approval/`、`user/` | 消息、审批、个人中心 |

表单运行态核心路径：

```
pages/runtime/form/
├── index.vue              表单页（加载定义、提交、编辑回显）
├── runtime-form.js        运行态门面（re-export utils/form-runtime）
├── use-runtime-defaults.js  默认值 / 公式 / 联动调度
└── components/
    ├── RuntimeWidget.vue  字段分发（22 类型）
    ├── RuntimeField.vue
    ├── SingleFormPage.vue
    └── fields/            各字段组件 + select-data-picker 弹层
```

`pages/single/form/page` 等是对外 URL，内部会跳转到 `pages/runtime/form/index`。

### components/ — 公共组件

| 目录 | 作用 |
|------|------|
| `org-picker/` | 成员/部门选择（overlay 弹层，非独立页面） |
| `app-loading/` | 全局 Loading |
| `image-preview/` | 图片预览 |
| `app-image/` | 封装图片组件 |

### store/ — 状态

`user`、`system`、`menu`、`subscription` 等，配合 `utils/core/storage.js` 持久化。

---

## utils/ 说明（重点）

`utils/` 根目录**没有散落的 .js 文件**，全部按职责分子目录。

```
utils/
├── core/           基础设施
├── ui/             全局 UI 辅助
├── org/            组织选人（服务 + 布局）
├── app/            App 级业务辅助
├── field/          单字段类型工具
└── form-runtime/   表单运行态核心
```

### core/ — 基础设施

| 文件 | 作用 |
|------|------|
| `request.js` | HTTP 封装、Token、401 跳登录 |
| `config.js` | API 地址、环境配置 |
| `storage.js` | 本地存储封装 |
| `h5-url.js` | H5 部署路径、OAuth URL |

### ui/ — 全局 UI

| 文件 | 作用 |
|------|------|
| `nav.js` | 状态栏/导航栏高度 |
| `app-loading.js` | 全局 Loading 状态 |
| `loading-assets.js` | Loading 动画资源预载 |
| `imagePreview.js` | 图片预览 |
| `avatar.js` | 头像 URL、上传结果解析 |

### org/ — 组织选人

| 文件 | 作用 |
|------|------|
| `org-service.js` | 成员/部门 API 缓存 |
| `org-picker-layout.js` | 选人弹层高度计算 |

成员/部门**字段值形态**在 `field/org-field.js`（解析、校验、scope 裁剪）。

### app/ — App 业务辅助

| 文件 | 作用 |
|------|------|
| `session-gate.js` | 登录门禁、订阅状态、可访问系统 |
| `system-column.js` | 栏目树 UI 映射 |

### field/ — 字段 UI 工具

| 文件 | 作用 |
|------|------|
| `upload-field.js` | 附件/图片上传校验、提交格式 |
| `rich-text-*.js` | 富文本编辑器配置、OSS 上传 |
| `divider-field.js` | 分割线样式 |
| `serial-field.js` | 流水号展示 |
| `org-field.js` | 成员/部门 model 值、scope |

### form-runtime/ — 表单运行态（对齐 PC FormRuntime）

| 子目录/文件 | 作用 |
|-------------|------|
| `schema/` | 字段树构建、子表、definition 解析 |
| `defaults/` | custom 默认值、**数据联动**（defaultLinkage） |
| `formula/` | **两套公式**：`formulaText`（`{label}`，只读）与 `defaultFormulaText`（`[label]`，可提交）；`edit-formulas.js` 管编辑已有数据时重算哪些 |
| `select-data/` | 选择数据字段：筛选、回填、展示 |
| `runtime-model.js` | model 初始化、校验、提交 payload |
| `field-visibility.js` | 显隐、relationConfig、formula 只读规则 |
| `field-options.js` | 单选/多选/下拉选项 |
| `date-time-field.js` | 日期、范围、picker |
| `field-number.js` | 数字、百分比、千分位 |
| `constants.js` | 字段类型常量、SKIP 规则 |

页面层通过 `pages/runtime/form/runtime-form.js` 统一 re-export，业务代码也可直接引 `@/utils/form-runtime/...`。

---

## import 约定

统一使用 **`@/` 别名 + `.js` 后缀**：

```js
import request from '@/utils/core/request.js'
import { getNavLayout } from '@/utils/ui/nav.js'
import { fetchDeptTreeCached } from '@/utils/org/org-service.js'
import { validateUploadFileBeforeAdd } from '@/utils/field/upload-field.js'
import { buildSubmitPayload } from '@/utils/form-runtime/runtime-model.js'
```

---

## 常见改动去哪找

| 要改什么 | 去哪里 |
|----------|--------|
| 接口 URL / 请求头 | `utils/core/request.js`、`api/*.js` |
| 某类字段展示或校验 | `pages/runtime/form/components/fields/` + `utils/field/` |
| 提交字段、必填规则 | `utils/form-runtime/runtime-model.js` |
| 默认值 / 联动 / 公式 | `utils/form-runtime/defaults/`、`formula/` + `use-runtime-defaults.js` |
| 成员/部门选人 | `components/org-picker/` + `utils/org/`、`utils/field/org-field.js` |
| 选择数据 | `fields/select-data-picker/` + `utils/form-runtime/select-data/` |
| 登录、进系统流程 | `pages/login/`、`utils/app/session-gate.js` |

更细的字段对齐规则见 `doc/component-alignment-spec.md`。

---

## 本地开发

1. 安装依赖：`npm install`
2. 使用 HBuilderX 或 UniApp CLI 运行到 H5
3. 表单调试可用 `pages/runtime/form/index?mode=create&fixture=golden-minimal` 等 golden 数据（见 `doc/fixtures/`）
