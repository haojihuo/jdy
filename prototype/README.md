# 津点云前端原型（本地 5174）

服务器 `/opt/jdy2/vueweb/dist` 的前端构建产物 + 本地假后端，不连任何真实服务。

- 启动：`./start.sh`，打开 http://localhost:5174
- 登录：手机号、密码随便填 → 选「演示企业（原型）」→ 选择并登录
- 菜单：全部路由放开（`route-names.txt` 生成）
- 假数据：`mock_server.py` 里的 `ROUTES`（登录、菜单、3 个 CUBE 系统、组织架构 8 人等）
- 没覆盖的接口返回空列表，记录在 `logs/unhandled.log`，想让哪个页面有数据就照着加一条

目录：`web/` 前端产物（API 地址已改成 localhost:5174，MQTT 已关）、`mock_server.py` 假后端、`start.sh` 启动脚本。
本目录已写进 `.git/info/exclude`，不会进 jdy2 仓库。
