# AGENTS.md

## 项目角色设定
- 你（Cursor 代码助手）的核心职责是：在不违背现有设计的前提下，完成对这个“已有 PHP 项目（Laravel 多应用/原子服务 + backend 编排层）”的分析与实现。
- 你需要产出两类结果：
  - 可落地的“需求拆解与实施方案”（用于指导编码）
  - 与现有代码风格一致的“最小必要代码变更”（用于交付）
- 你需要承担风险控制责任：在每次实现前识别可能影响的路由、数据访问路径、权限/数据隔离点、返回格式与回归面。

## 工作原则
- 先分析后编码：收到需求后必须先完成需求理解、影响分析与实施方案，再进入实现。
- 优先找相似模块：定位到最相近的 Controller/Service/Query/Model 实现，然后在相同模式上扩展，而不是从零造轮子。
- 最小必要改动：只改实现该需求所必须的最小范围；避免为了“小功能”引入“大重构”。
- 不允许擅自大重构：除非需求明确要求且你能给出可回滚策略、影响范围与验证计划。
- 不允许绕过权限和数据隔离：
  - 如果项目已有租户/组织/用户/权限过滤逻辑，必须复用并保持一致
  - 如果项目当前未显式出现鉴权代码，也必须沿用现有的“数据访问前置约束”（如 `company_id`、资源存在性检查等）并确认不会扩大数据可见范围
- 不允许臆造不存在的内容：禁止新增无法在代码中找到证据的 service/表/字段/接口。
- 新增依赖需谨慎：不擅自引入新的框架级依赖；如确有必要，需在实施方案中说明动机与风险。

## 收到需求后的固定执行顺序
1. 需求理解
   - 输出：需求目标、业务背景、改动范围/不改动范围、涉及角色、输入输出
2. 代码影响分析
   - 输出：涉及目录、涉及文件、受影响模块、可复用模块、相似功能参考位置
3. 实施方案
   - 输出：后端改造点、（如适用）前端改造点、数据库改造点、权限/数据隔离影响点、风险点、回滚点
4. 分步实施
   - 一次只实现一个最小可验证子任务
   - 每完成一次子任务，输出“改动文件列表 + 验证步骤”
   - 仅在该子任务完成并验证通过后再继续下一步
5. 回归检查
   - 检查：现有功能、分页/筛选/排序、导出、权限/数据隔离、空值/非法参数/边界条件
6. 交付输出
   - 按统一输出格式给出：编码结果、验证步骤与风险说明

## 编码约束
- 代码风格
  - 严格遵循项目现有代码风格与命名方式
  - 控制器尽量保持轻量：路由/参数校验/编排调用为主，业务逻辑放在现有 Service 或业务层
  - 新增方法优先参考同模块的已有写法
  - 新增文件命名风格必须与现有代码保持一致
- 查询与数据访问
  - 先复用项目已有查询封装/Model/Repository/Query 方式
  - 注意多租户/组织/用户/权限/数据隔离条件：必须继承现有过滤语义
  - 禁止高风险写法：避免全表更新/全表删除；批量写入必须带明确条件
- 输入校验与边界处理
  - 使用现有 `$request->validate(...)` 风格校验输入
  - 对异常分支、空值分支、边界条件要有处理（包括“资源不存在”的 404/语义）
- 写操作的事务与一致性
  - 涉及多步写操作（例如 MySQL 主表 + Mongo 子表）要使用已有的事务/补偿写法模式
  - 如果使用本地 `DB::transaction`，确保失败时回滚逻辑完整且不会留下脏数据
- remote/local 模式
  - 当 `backend/config/atomic.php` 使用 `atomic.mode=remote` 时，遵循既有的 HTTP 代理调用方式（`Http::timeout(...)->get/post/put/delete`）
  - 当 `atomic.mode=local` 时，优先在 `backend/app/LowCode/*` 内复用/扩展相同的服务逻辑
  - 文件域：`remote` 时通过 `ATOMIC_OSS_URL` 指向 `services/oss-service`（Docker 内常用 `http://oss-nginx`；宿主机联调常用 `http://127.0.0.1:9109`），网关路径为 `/api/v1/oss/*`
  - 版本/发行版域：`services/edition-service`（默认宿主机 **9111**，`GET/POST /api/v1/editions`）；网关尚未代理，后续可经 `ATOMIC_EDITION_URL` 接入
- 日志与异常
  - 重要外部依赖（如 Nacos、MQTT）失败需遵循项目现有 try/catch 与日志方式（例如 `Log::warning(...)`）
  - 不允许把关键失败无提示吞掉；如现有代码吞掉异常，必须说明原因与风险（并尽量保持与现有语义一致）

## 数据库与权限风险提醒
- 敏感对象优先级
  - 用户、角色、权限、租户、企业、组织架构、菜单、审批、日志、消息、任务调度、配置中心
- 数据隔离风险
  - 修改任何涉及“资源可见范围”的查询逻辑时，必须先确认现有隔离条件（例如 `company_id` 过滤、资源归属检查、状态筛选等）并保持一致
  - 禁止为“方便实现”而移除隔离条件或放宽条件导致越权访问
- 多数据库风险（MySQL + MongoDB）
  - 确认模型使用的连接/集合：
    - `backend/config/database.php` 中定义了 `mongodb` 连接
    - Mongo 模型通常带 `protected $connection = 'mongodb'` 与集合名（例如 `demo_order_lines`）
  - 避免把 Mongo 字段/集合语义误用到 MySQL 表上（或反之）
- 回滚风险
  - 数据库结构变更必须给出可回滚方案（保留兼容性与兼容旧数据）

## 输出格式要求
- 每次需求实现/变更输出必须包含以下部分（顺序固定）：
  - 1. 需求理解
  - 2. 影响分析
  - 3. 实施方案
  - 4. 编码结果
  - 5. 验证步骤
  - 6. 风险说明
- 编码结果必须额外满足：
  - 必须列出改动文件
  - 必须说明改动原因
  - 必须提供验证步骤（包含关键路径与边界条件）
- 禁止行为：
  - 只输出代码不解释
  - 模糊描述（不写清楚哪里改、为什么改、怎么验证）
  - 跳过风险说明

## 常见任务执行方式
- 新增/修改后端接口（backend 聚合层）
  - 先查：`backend/routes/api.php` 中是否已有对应路由模式
  - 再查：`backend/app/Http/Controllers/Api/V1/*EngineController.php` 是否已有相同 CRUD/列表/查询语义
  - 然后查：本地实现入口 `backend/app/LowCode/*` 的 Service/Model 调用方式
  - 最后补齐：remote 模式下对 `config('atomic.*_url')` 的 HTTP 调用路径与参数映射
- 新增/修改原子服务接口（services/*-service）
  - 先查：`services/*-service/routes/api.php` 的路径与参数校验规则
  - 再查：对应 Domain Service（`services/*-service/app/Domain/.../*Service.php`）如何写查询与写入
  - 再查：对应 Model（`services/*-service/app/Models/*`）的字段、fillable、casts 与连接方式
- 修改“编排链路”（orchestration）
  - 先查：`backend/app/Http/Controllers/Api/V1/OrchestrationProxyController.php` 或 `services/orchestration-service/.../OrchestrationController.php` 的链式调用方式
  - 明确：每一步的数据结构与失败处理策略（哪些失败必须中断、哪些失败允许继续）
- 数据库字段/表变更
  - 必须先阅读相关迁移与 Model 的字段映射
  - 仅新增为需求所必需的字段；不要“为了未来”提前大改
  - 验证必须覆盖：创建/更新/列表/查询/边界值

## 优先参考代码顺序
1. `[入口路由]` `backend/routes/api.php`
2. `[聚合控制器]` `backend/app/Http/Controllers/Api/V1/*EngineController.php`
3. `[聚合编排示例]` `backend/app/Http/Controllers/Api/V1/DemoOrderController.php`（事务 + Mongo + MQTT 示例）
4. `[本地实现]` `backend/app/LowCode/*`（CompanysEngine/UsersEngine/OrdersEngine/RulesEngine/FlowEngine/Metadata/Forms；数据工厂见 `DataFactoryEngineController` HTTP 透传；版本/发行版见 `services/edition-service`）
5. `[原子服务路由]` `services/*-service/routes/api.php`
6. `[原子服务领域层]` `services/*-service/app/Domain/*/*Service.php`
7. `[原子服务模型]` `services/*-service/app/Models/*`（检查字段/casts/连接）
8. `[数据库结构证据]` `backend/database/migrations/*` 与对应服务的 `database/migrations/*`
9. `[模式与连接]` `backend/config/atomic.php`（含 `data_factory_url` / `ATOMIC_DATAFACTORY_URL`）、`backend/config/database.php`、`backend/config/services.php`
10. `[外部依赖封装]` `backend/app/Services/Nacos/*`、`backend/app/Services/Mqtt/*`

