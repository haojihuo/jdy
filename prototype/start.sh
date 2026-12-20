#!/bin/bash
# 启动津点云前端原型：http://localhost:5174 （任意账号密码登录）
cd "$(dirname "$0")" && exec python3 mock_server.py "${1:-5174}"
