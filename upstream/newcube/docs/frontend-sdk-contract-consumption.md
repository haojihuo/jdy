# 前端 SDK 契约消费规范（双层契约）

## 目标

- 前端只消费网关聚合契约：`openapi/specs/gateway.v1.json`
- 不直接消费单服务 spec（避免跨服务依赖碎片化与版本漂移）

## 消费入口

- 唯一线上 SDK 输入文件：`openapi/specs/gateway.v1.json`
- 允许本地调试时查看单服务 spec，但不得用于发布产物生成

## 推荐生成命令

### 仅类型（openapi-typescript）

```bash
npx --yes openapi-typescript openapi/specs/gateway.v1.json --output src/api/generated/gateway.d.ts
```

### 类型 + 客户端（示例）

可选使用 Orval / openapi-fetch 等；核心要求是输入始终指向 `gateway.v1.json`。

## 变更流程（与后端协同）

1. 后端接口改动 -> 更新服务契约真源（Layer 1）与平台侧输入 spec（Layer 2）
2. 运行聚合脚本更新 `gateway.v1.json`
3. 前端拉取最新 `gateway.v1.json` 重新生成 SDK
4. 联调通过后再合入主干

## 兼容性要求

- 发生 breaking change（删字段、改类型、删路径）时，必须升级版本策略（如 `v1 -> v2`）或提供兼容窗口
- 不允许 silently breaking changes

## PR 检查项（前端）

- [ ] 本次 SDK 是否来自 `openapi/specs/gateway.v1.json`
- [ ] 是否记录了网关契约版本或 commit hash
- [ ] 是否评估了新增/变更错误码对前端分支逻辑的影响
- [ ] 是否完成至少 1 条关键业务链路回归

