# 富文本 wangEditor 对齐说明（H5）

## 当前实现

| 端 | 是否可用 | 方案 | 能力 | 不可用/降级提示 |
|----|----------|------|------|-----------------|
| **H5** | ✅ 完整 | wangEditor | 与 PC 同款工具栏；图片/视频 OSS | 无（与 PC 一致） |
| **微信小程序** | ⚠️ 简版 | uni `editor` | 文字 + 插入图片 | 页面顶部橙色提示条 |
| **App** | ⚠️ 简版 | uni `editor` | 文字 + 插入图片 | 页面顶部橙色提示条 |
| **其他端** | ⚠️ 降级 | `textarea` | 仅 HTML 文本 | 提示改用 PC 或手输 HTML |
| **只读（全端）** | ✅ | `rich-text` | 渲染已有 HTML | 无 |

数据契约与 PC 一致（HTML 字符串）。必填校验用 `isRichTextSemanticallyEmpty`。

能力说明由 `getRichTextPlatformCapability()` 提供，编辑态自动展示 `tip`。

## 依赖

```bash
npm install
```

`package.json` 已包含 `@wangeditor/editor` 与 `@wangeditor/editor-for-vue`。样式见 `static/css/wang-editor.css`（`index.html` 已引入）。

## 小程序说明

微信小程序不能直接使用 wangEditor，继续使用 `editor` 组件；HTML 格式与 PC 兼容，工具能力由微信提供。
