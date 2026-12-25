# jdy —— 津点云平台（AI 版）完整源码

这个仓库收齐了津点云平台（内部代号 jdy2）的全部源码、上游项目、部署脚本和设计文档，作为完整存档。

> 真实口令、密钥、证书不进仓库：`.env`、`jdy2.conf`、`conf/` 等配置只提交 `.example` 版本，真实值写成 `CHANGE_ME` 或从环境变量读，部署时由 `server/` 里的脚本生成或由管理员填写。提交前按规则全量扫描过；规则扫描不能保证一个不漏，发现遗漏请立刻更换对应的口令。
>
> 当前内容是 2026-12-25 的快照，自研服务和上游项目以开发服在跑的程序为准。

## 目录说明

### 自研微服务（Laravel / PHP，除非另注）

| 目录 | 说明 |
|---|---|
| `ai-service/` | AI 微服务：AI 工作台、AI 生成 / 搭建、教程问答、资料库 |
| `billing-service/` | 计费：套餐、钱包、支付、点数、发票 |
| `partner-service/` | 合作伙伴：入驻、名录、合作、委托与沙箱 |
| `market-service/` | 应用市场 |
| `installer-service/` | 应用打包与安装交付 |
| `site-service/` | 企业官网（建站、主题、线索） |
| `page-service/` | 页面服务 |
| `docgen-service/` | 文档生成 |
| `survey-service/` | 问卷 / 考试 |
| `weboffice-service/` | 在线 Office（WPS）对接 |
| `bridge-service/` | 外部平台身份桥 |
| `custops-service/` | 客户运营 / 客户中心 |
| `ops-service/` | 运维与平台后台 |
| `log-service/` | 日志中心 |
| `hardsys/` | 写死系统控制面（console、base-kit、workspaces） |
| `jianji/` | 帧印（视频剪辑，Node / TypeScript） |
| `mobile-h5/` | 手机端 H5（uni-app） |
| `packages/` | 各服务共用的 PHP 包（内部鉴权、日志客户端、租户工具等） |
| `apps/` | 行业应用脚本（如隐患排查） |
| `skills/` | Claude 技能包（jdy-cloud） |

### 上游项目与叠加层

| 目录 | 说明 |
|---|---|
| `upstream/newcube/` | 上游低代码后端（网关 + 各微服务），取自开发服运行中的代码 |
| `upstream/vueweb/` | 上游 Web 前端（Vue 3） |
| `upstream/crontab/` | 消息中心 / 定时任务 |
| `upstream/qrstudio/` | 二维码服务（Java / Spring） |
| `overlay/` | 叠加到上游代码上的修改（`overlay/newcube`、`overlay/vueweb`、`overlay/patches.d`），由 `server/apply-overlay.sh` 应用 |

上游项目是普通目录，不是 submodule。

### 部署与运维

| 目录 / 文件 | 说明 |
|---|---|
| `server/` | 服务器安装与发布脚本（按编号顺序执行），`jdy2.conf.example` 是总配置模板 |
| `server/deployed-bin/` | 安装脚本在服务器上生成的辅助脚本（任务、worker、自检） |
| `部署文档.md` | 新服务器部署正式环境的完整说明 |
| `测试机记录.md` | 开发 / 测试机的布局与脚本细节（开发过程记录） |
| `*.ps1` | 从 Windows 推送代码到服务器的辅助脚本 |

### 文档

| 目录 | 说明 |
|---|---|
| `product/` | 产品方案、研发契约、交接单、发布记录、安全测试记录 |
| `study/` | 对上游系统的学习笔记 |
| `audit/` | 代码审计记录与修复交接 |
| `prototype/` | 交互原型 |
| `promo-video/` | 宣传视频的生成脚本（成片不在仓库里） |

## 配置

1. 复制 `server/jdy2.conf.example` 为 `/opt/jdy2/jdy2.conf`（权限 600），按注释填写。
2. 各服务的 `.env` 由安装脚本根据 `.env.example` 和 `jdy2.conf` 生成。
3. 消息中心发短信用短信宝：在 PHP 运行环境里设 `SMSBAO_USER`、`SMSBAO_PASS`（平台要求的 md5 值），代码里不再写账号密码。
4. 第三方凭据（支付、短信、地图、对象存储、云认证、AI 模型等）请自行申请后填入配置，不要提交到仓库。
