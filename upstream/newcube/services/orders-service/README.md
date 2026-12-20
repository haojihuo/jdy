# orders-service

订单管理原子能力：维护业务订单（关联企业、标题、状态、金额、明细行 JSON）。

## API（前缀 `/api`）

| 方法 | 路径 | 说明 |
|------|------|------|
| GET | `/v1/orders` | 列表，可选 `company_id`、`status`、`limit` |
| GET | `/v1/orders/{id}` | 详情 |
| POST | `/v1/orders` | 创建（`title` 必填；`lines[]` 可选，含 `sku`、`qty`） |
| PUT | `/v1/orders/{id}` | 更新 |
| DELETE | `/v1/orders/{id}` | 删除 |

健康检查：`GET /health`。

## 本地运行

复制 `.env.example` 为 `.env`，执行 `php artisan key:generate` 与 `php artisan migrate`。

Docker Compose 中默认宿主机端口 **9108**（`orders-nginx`）。
