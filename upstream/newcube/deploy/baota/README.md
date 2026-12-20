# 宝塔环境：健康检测与自愈（对标 K8S 探测行为）

**安装 Nginx / PHP / MySQL / MongoDB / MQTT / Nacos、创建站点与联调** 的完整流程见 **[`docs/install-baota.md`](../docs/install-baota.md)**。

---

仓库已移除独立 **Kubernetes 清单与 K8s 专用镜像构建文件**；若生产使用 **宝塔面板 + 原生 Nginx / PHP-FPM / MySQL**，可用本目录脚本实现与 K8S **livenessProbe + 重启容器** 等价的思路：**周期性 HTTP 探测**，连续失败后执行一次 **重启 Web 栈**（由你指定命令），并带 **冷却时间** 防止抖动。

## 行为说明

| 概念 | Kubernetes | 本脚本 |
|------|------------|--------|
| 探测 | `httpGet` / 周期 | 由宝塔「计划任务」触发；脚本内 `curl` 各 URL |
| 失败阈值 | `failureThreshold` | `FAILURE_THRESHOLD`（每个 URL 独立计数） |
| 恢复 | 重建 Pod | 执行 `DEFAULT_RESTART_CMD`（如重启 Nginx、PHP-FPM） |
| 防抖 | — | `COOLDOWN_SEC` 内最多自愈一次 |

探测 URL 需与站点绑定端口、本机反代一致，例如：

- 平台：`http://127.0.0.1:站点端口/up`
- 平台聚合健康：`http://127.0.0.1:站点端口/api/v1/platform/health`
- 原子/编排服务：`http://127.0.0.1:9101/health` … `9111/health`（**9109** 为 oss-service，**9111** 为 edition-service；若仅在宿主机监听）

## 部署步骤

1. 将项目（或仅 `deploy/baota`）放到服务器，例如 `/www/wwwroot/newcube`。

2. 配置环境文件：

   ```bash
   cd /www/wwwroot/newcube/deploy/baota
   cp health-monitor.env.example health-monitor.env
   cp health-monitor.targets.example health-monitor.targets
   ```

   编辑 `health-monitor.env`：填写真实 `TARGET_URLS` 或设置 `TARGETS_FILE` 指向 `health-monitor.targets`；将 `DEFAULT_RESTART_CMD` 改为本机宝塔 PHP 版本对应的重启方式（在 **宝塔 → 软件商店 → 已安装** 中查看 PHP 版本与服务名）。

3. 创建日志与状态目录（可选用默认路径）：

   ```bash
   sudo mkdir -p /var/log /var/lib/newcube-health
   sudo chown "$(whoami)":"$(whoami)" /var/lib/newcube-health
   # 若 LOG_FILE 放在 /var/log 且非 root 执行计划任务，需 chmod/chown 日志文件
   sudo touch /var/log/newcube-health-monitor.log
   sudo chown "$(whoami)":"$(whoami)" /var/log/newcube-health-monitor.log
   ```

4. 宝塔 **计划任务** → **Shell 脚本**，周期建议 **每 1 分钟**，命令示例：

   ```bash
   /bin/bash /www/wwwroot/newcube/deploy/baota/health-monitor.sh
   ```

   若环境文件不在默认路径，可设置：

   ```bash
   NEWCUBE_HEALTH_ENV=/path/to/health-monitor.env /bin/bash /www/wwwroot/newcube/deploy/baota/health-monitor.sh
   ```

5. 手动试跑（应无报错且日志有输出）：

   ```bash
   bash /www/wwwroot/newcube/deploy/baota/health-monitor.sh
   tail -n 20 /var/log/newcube-health-monitor.log
   ```

## 注意事项

- 自愈命令会中断当前 PHP 请求，请在业务低峰调整 `COOLDOWN_SEC` 与计划任务周期。
- 若平台与微服务分属不同 PHP 池或机器，需拆分为多份配置与多个计划任务，或为每类 URL 编写独立 `DEFAULT_RESTART_CMD`（可自行复制脚本并按实例改名）。
- 生产环境务必使用 **HTTPS / 内网探测** 并限制 `health-monitor.env` 权限（如 `chmod 600`）。
