# LowCode Platform

一个基于 Vue3 的低代码平台系统。

## 环境要求

- **Node.js**：`>= 20.19`（见 `package.json` → `engines`）
- **包管理器**：**pnpm**（`>= 8.7`）

## 安装依赖

在本目录（`form-main`）执行：

```bash
pnpm install
```

## 启动开发

默认开发端口：**8089**（见 `vite.config.ts`）。

```bash
pnpm dev
```

当前使用 `vite --mode test`，与本地 `.env` 中默认配置一致。

## 生产构建

构建产物目录：**`dist/`**（由 `.env` 中 `VITE_BUILD_OUT_DIR` 指定，默认 `dist`）。

```bash
pnpm build
```

更完整的跨项目说明见仓库根目录 **`开发构建说明.md`**。

## License

本项目基于 MIT License 开源，详见 [LICENSE](./LICENSE)。
