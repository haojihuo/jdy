<p align="center"><a href="https://laravel.com" target="_blank"><img src="https://raw.githubusercontent.com/laravel/art/master/logo-lockup/5%20SVG/2%20CMYK/1%20Full%20Color/laravel-logolockup-cmyk-red.svg" width="400" alt="Laravel Logo"></a></p>

<p align="center">
<a href="https://github.com/laravel/framework/actions"><img src="https://github.com/laravel/framework/workflows/tests/badge.svg" alt="Build Status"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/dt/laravel/framework" alt="Total Downloads"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/v/laravel/framework" alt="Latest Stable Version"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/l/laravel/framework" alt="License"></a>
</p>

# users-service（用户信息原子服务）

## 功能

- 用户信息管理：创建/查询/更新/删除用户基础信息（`name`、`email`、`password` 哈希等）。
- 供平台网关（`../backend`）在 `ATOMIC_MODE=remote` 时通过 HTTP 调用。

## API

- `GET /api/v1/test/default-user`：测试接口，返回默认登录用户名 `叶子`
- `POST /api/v1/auth/login`：登录（需先通过 companies 选定公司）
- `POST /api/v1/auth/wechat/companies`：微信扫码登录第一步（开放平台 code → 公司列表 + wechat_login_ticket）
  - 请求体：`{ "code": string, "channel"?: "oa"|"open_platform" }`（登录页 PC 扫码默认 `open_platform`）
  - 响应：`{ user_id, companies[], wechat_login_ticket, expires_in }`
  - 前提：用户已在个人中心绑定微信
- `POST /api/v1/auth/wechat/login`：微信扫码登录第二步（ticket + company_id → Bearer Token）
  - 请求体：`{ "wechat_login_ticket": string, "company_id": int }`
- `POST /api/v1/auth/wechat/bind`：已登录用户绑定微信
  - 请求体：`{ "code": string, "channel"?: "oa"|"open_platform", "company_id"?: int }`（默认 `open_platform`；`oa` 须带 `company_id`）
- `GET /api/v1/auth/wechat/bind/status`：查询绑定态与 WECHAT_OPEN_* 配置是否齐全（需 Bearer）
- `POST /api/v1/auth/wechat/authorize-url`：按 `company_id` 从 company-service 内部凭证接口读取配置，生成公众号 OAuth 授权 URL
  - 请求体：`{ "company_id": number, "redirect_uri": string, "state"?: string, "scope"?: "snsapi_base"|"snsapi_userinfo" }`
  - 响应：`{ "authorize_url": string, "appid": string, "scope": string, "state": string, "company_id": number }`
- `POST /api/v1/auth/wechat/openid`：公众号网页授权 code 换取 openid（不落库、不签发 Token）
  - 请求体：`{ "company_id": number, "code": string }`（`code` 为微信 OAuth 回调中的临时 code）
  - 响应：`{ "openid": string, "unionid"?: string }`
  - 环境变量：PC 扫码需 `WECHAT_OPEN_APP_ID`、`WECHAT_OPEN_APP_SECRET`；OA H5 读 company-service 内部凭证
  - 依赖：`COMPANY_SERVICE_URL`（`GET /api/v1/internal/weixin-credentials`，Header `X-Company-Id`，读取 `appid` / `appsecret`）
- `GET /api/v1/users`：列出用户（可选查询参数 `email`、`limit`）
  - 可选：`GET /api/v1/users?email=xxx@example.com` 返回单个用户
- `GET /api/v1/users/{id}`：读取指定用户
- `POST /api/v1/users`：创建用户
  - 请求体：`{ "name": string, "email": string, "password": string }`
- `PUT /api/v1/users/{id}`：更新用户（`password` 可选）
  - 请求体（示例）：`{ "name": string, "email": string, "password": string? }`
- `DELETE /api/v1/users/{id}`：删除用户
- `GET /api/v1/role`：角色列表（分页 + 过滤）
  - 查询参数：`page`、`pageSize`、`name`、`code`、`status(0/1)`
  - 返回：`{ list, total, page, pageSize }`
- `POST /api/v1/role`：新增角色
  - 请求体：`{ "name": string, "code": string, "status": 0|1, "description"?: string }`
- `PUT /api/v1/role/{id}`：修改角色
- `DELETE /api/v1/role/{id}`：删除角色（软删除）
- `POST /api/v1/role/batch-delete`：批量删除角色（软删除）
  - 请求体：`{ "ids": number[] }`

## 访问示例

- 直连端口（Docker）：`http://localhost:9106/api/v1/test/default-user`
- 该服务会通过启动脚本自动注册到 Nacos（服务名默认 `newcube-users`），可由其他服务按服务名发现后调用。

## 测试

`phpunit.xml` 默认使用 SQLite 内存库。若本机未安装 `pdo_sqlite`，请用 MySQL 覆盖后跑微信相关用例：

```powershell
cd services/users-service
$env:DB_CONNECTION='mysql'
$env:DB_HOST='127.0.0.1'
$env:DB_PORT='3306'
$env:DB_DATABASE='newcube_users'
$env:DB_USERNAME='root'
$env:DB_PASSWORD='root'
php artisan test --filter=Wechat
```

配置自检（不调用微信 API）：

```bash
php artisan wechat:check-open-config
```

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
