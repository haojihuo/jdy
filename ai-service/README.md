



# rules-service（规则原子服务）

## 功能

- 规则引擎基础能力：对输入 `context` 按 `rules[]` 进行规则判断/计算并返回结果。
- 供平台网关（`../backend`）在 `ATOMIC_MODE=remote` 时通过 HTTP 调用。

## API

- `POST /api/v1/rules/evaluate`：规则评估
  - 请求体：`{ "context": object, "rules": [{ "field": string, "op": string, "value"?: any }] }`

---

# 套餐配置（plans）

> 套餐配置是「管理设置 / 套餐配置」模块的后端能力，寄居在本服务中；数据落在 `**newcube_rules**`，与规则引擎能力同库不同表，规则引擎暂未启用时可只跑套餐迁移。

## 数据表（newcube_rules）

- `plans`：套餐主表（编码、名称、客户类型、费用、状态等 1:1 字段）。
- `plan_quotas`：套餐限额表，按 `quota_key`（如 `max_admins`、`max_cube_systems`）存数字限额。
- `plan_features`：套餐模块开关表，按 `feature_key`（如 `approvalFlow`、`apiAccess`）存布尔开关。

**权益 key 白名单（权威源）**

- 限额项：`app/Domain/Plans/PlanQuotaKeys.php`（`PlanQuotaKeys::ALL`，共 10 项）
- 模块开关：`app/Domain/Plans/PlanFeatureKeys.php`（`PlanFeatureKeys::ALL`，共 10 项）
- 创建/更新套餐时，`quota_key` / `feature_key` 必须在上述白名单内，否则返回 `422` 校验错误。
- 前端 `vueweb` 套餐配置页的 `QUOTA_KEYS` / `FEATURE_KEYS` 须与上述 PHP 类保持同步。

迁移落地后以 `database/migrations/2026_06_12_000001_create_plan_tables.php` 为准。

## 建表与初始化

`.env` 配置默认连接指向 `newcube_rules`（`DB_CONNECTION=mysql`、`DB_DATABASE=newcube_rules`）。

```bash
php artisan config:clear

# 仅建套餐三张表（不跑框架 users/cache/jobs 迁移）
php artisan migrate --path=database/migrations/2026_06_12_000001_create_plan_tables.php --force

# 回滚套餐三张表
php artisan migrate:rollback --path=database/migrations/2026_06_12_000001_create_plan_tables.php --force

# 写入 2 个内置套餐种子（试用 / 免费潜在）
php artisan db:seed --class=PlanSeeder --force
```

## API（前缀 /api/v1）

### `GET /plans`：套餐列表（含限额与开关）

- Query `status`（int，可选）：按状态筛选，`0` 停用、`1` 启用。
- Query `limit`（int，可选）：返回条数，默认 `100`，范围 `1`–`200`。
- 响应：套餐对象数组，按 `sort_order` 升序；每个套餐含 `quotas`（限额数组）与 `features`（开关数组）。

### `GET /plans/{id}`：套餐详情

- Path `id`（int，必填）：套餐主键。
- 响应：单个套餐对象（含 `quotas`、`features`）；不存在返回 `404`，体为 `{ "message": "Plan not found" }`。

### `POST /plans`：创建套餐

- Body `code`（string，必填，≤64）：套餐编码。
- Body `name`（string，必填，≤100）：套餐名称。
- Body `plan_type`（string，可选，≤16）：套餐类型，`account` 账号 / `product` 产品。
- Body `charge_mode`（string，可选，≤16）：套餐性质，`free` 免费 / `paid` 收费。
- Body `price_type`（string，可选，≤32）：价格类型，如 `免费` / `按年` / `线下报价`。
- Body `price` / `discount_price`（number，可选，≥0）：标准价 / 折扣价。
- Body `default_days` / `grace_days`（int，可选，≥0）：默认使用天数 / 宽限天数。
- Body `status` / `confirmed` / `default_plan`（int，可选，取值 `0` 或 `1`）：状态 / 是否生效 / 是否内置。
- Body `sort_order`（int，可选，0–9999）：排序，升序展示。
- Body `description`（string，可选，≤500）：运营备注。
- Body `extra_json`（object，可选）：二期留口配置。
- Body `quotas`（array，可选）：限额项，元素 `quota_key`（string，必填，须在 `PlanQuotaKeys::ALL` 白名单内）、`quota_value`（int，必填，≥0）。
- Body `features`（array，可选）：开关项，元素 `feature_key`（string，必填，须在 `PlanFeatureKeys::ALL` 白名单内）、`enabled`（int，`0`/`1`）、`config_json`（object，可选）。
- 响应：`201`，体为创建后的套餐对象（含 `quotas`、`features`）。

### `PUT /plans/{id}`：更新套餐

- Path `id`（int，必填）：套餐主键。
- Body：字段同 `POST /plans`，但**全部可选**；仅更新传入字段。
- `quotas` / `features`：若传入，则按 `quota_key` / `feature_key` **合并更新**（更新或新增对应项，不删除未提供的项）。
- 响应：`200`，体为更新后的套餐对象；不存在返回 `404`。

### `DELETE /plans/{id}`：删除套餐（软删除）

- Path `id`（int，必填）：套餐主键。
- 内置套餐（`default_plan=1`）禁止删除，返回 `422`，体为 `{ "message": "系统内置套餐不可删除" }`。
- 已确认生效套餐（`confirmed=1`）禁止删除，返回 `422`，体为 `{ "message": "已确认生效的套餐不可删除，请使用停用" }`。
- 仅待生效（`confirmed=0`）且非内置套餐可软删除（连同其 `quotas`、`features`），返回 `200`，体为 `{ "message": "Deleted" }`。

---

## About Laravel

Laravel is a web application framework with expressive, elegant syntax. We believe development must be an enjoyable and creative experience to be truly fulfilling. Laravel takes the pain out of development by easing common tasks used in many web projects, such as:

- [Simple, fast routing engine](https://laravel.com/docs/routing).
- [Powerful dependency injection container](https://laravel.com/docs/container).
- Multiple back-ends for [session](https://laravel.com/docs/session) and [cache](https://laravel.com/docs/cache) storage.
- Expressive, intuitive [database ORM](https://laravel.com/docs/eloquent).
- Database agnostic [schema migrations](https://laravel.com/docs/migrations).
- [Robust background job processing](https://laravel.com/docs/queues).
- [Real-time event broadcasting](https://laravel.com/docs/broadcasting).

Laravel is accessible, powerful, and provides tools required for large, robust applications.

## Learning Laravel

Laravel has the most extensive and thorough [documentation](https://laravel.com/docs) and video tutorial library of all modern web application frameworks, making it a breeze to get started with the framework.

You may also try the [Laravel Bootcamp](https://bootcamp.laravel.com), where you will be guided through building a modern Laravel application from scratch.

If you don't feel like reading, [Laracasts](https://laracasts.com) can help. Laracasts contains thousands of video tutorials on a range of topics including Laravel, modern PHP, unit testing, and JavaScript. Boost your skills by digging into our comprehensive video library.

## Laravel Sponsors

We would like to extend our thanks to the following sponsors for funding Laravel development. If you are interested in becoming a sponsor, please visit the [Laravel Partners program](https://partners.laravel.com).

### Premium Partners

- **[Vehikl](https://vehikl.com/)**
- **[Tighten Co.](https://tighten.co)**
- **[WebReinvent](https://webreinvent.com/)**
- **[Kirschbaum Development Group](https://kirschbaumdevelopment.com)**
- **[64 Robots](https://64robots.com)**
- **[Curotec](https://www.curotec.com/services/technologies/laravel/)**
- **[Cyber-Duck](https://cyber-duck.co.uk)**
- **[DevSquad](https://devsquad.com/hire-laravel-developers)**
- **[Jump24](https://jump24.co.uk)**
- **[Redberry](https://redberry.international/laravel/)**
- **[Active Logic](https://activelogic.com)**
- **[byte5](https://byte5.de)**
- **[OP.GG](https://op.gg)**

## Contributing

Thank you for considering contributing to the Laravel framework! The contribution guide can be found in the [Laravel documentation](https://laravel.com/docs/contributions).

## Code of Conduct

In order to ensure that the Laravel community is welcoming to all, please review and abide by the [Code of Conduct](https://laravel.com/docs/contributions#code-of-conduct).

## Security Vulnerabilities

If you discover a security vulnerability within Laravel, please send an e-mail to Taylor Otwell via [taylor@laravel.com](mailto:taylor@laravel.com). All security vulnerabilities will be promptly addressed.

## License

The Laravel framework is open-sourced software licensed under the [MIT license](https://opensource.org/licenses/MIT).