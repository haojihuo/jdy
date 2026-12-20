# 业务模块说明（business-modules.md）

> 本文件用于帮助 AI（Cursor）理解项目的业务结构、数据关系和业务规则。
> 所有业务开发必须参考此文件，避免错误理解业务。

---

## 一、系统概述
本系统是一个基于 PHP 的业务平台，支持多用户、多企业、多角色的业务协同系统。

核心特点：
- 支持多企业 / 多租户
- 用户可以属于多个企业
- 存在组织架构与角色权限体系
- 数据存在隔离规则
- 系统支持业务模块扩展

---

## 二、核心业务模型

### 1. 用户（User）
- 系统登录主体
- 一个用户可以属于多个企业
- 登录时可以选择企业身份

### 2. 企业（Enterprise）
- 业务数据的主要归属单位
- 所有核心数据通常按企业隔离

### 3. 组织架构（Organization）
- 企业内部结构
- 包括部门、岗位等
- 用于控制数据范围

### 4. 角色（Role）
- 权限控制核心
- 控制菜单权限、接口权限、数据权限

### 5. 权限（Permission）
- 菜单权限
- 操作权限（按钮级）
- 数据权限（范围控制）

---

## 三、核心业务模块（根据实际项目补充）

### 示例模块（可根据项目实际调整）

#### 1. 客户管理
- 客户信息维护
- 客户等级
- 客户归属企业

#### 2. 订单管理
- 订单创建
- 订单查询
- 订单状态流转
- 与客户关联

#### 3. 工单/任务管理
- 工单创建
- 分配执行人
- 状态流转
- 审批或处理流程

#### 4. 设备/资产管理（如有）
- 设备信息
- 设备状态
- 维护记录

#### 5. 审批流（如有）
- 提交审批
- 多级审批
- 审批状态

#### 6. 统一文件（OSS，基础设施）
- 由 **`services/oss-service`** 提供：`/api/v1/oss/*`（上传、详情、临时链接、回收等）
- 平台网关 **`backend`** 在 `ATOMIC_MODE=remote` 时通过 **`ATOMIC_OSS_URL`** 转发；`local` 时使用 `App\LowCode\OssEngine`
- 文件元数据建议落在**平台主库**（如 `oss_files` / `oss_file_variants`），业务表仅存 `file_id`
- 详见 [oss-service-implementation.md](oss-service-implementation.md)、[gateway-route-map.md](gateway-route-map.md)

#### 7. 数据工厂（datafactory-service）
- 由 **`services/datafactory-service`** 提供：`/api/v1/data-factory/*`（连接、流水线定义、手动执行 Run 等）
- 平台网关 **`backend`** 通过 **`DataFactoryEngineController`** 将 `/api/v1/data-factory/...` **HTTP 透传**至 `ATOMIC_DATAFACTORY_URL`（默认 `http://datafactory-nginx`）；元数据表前缀 `df_`，按请求头 **`X-Company-Id`** 隔离
- 详见 [gateway-route-map.md](gateway-route-map.md)

#### 8. 版本/发行版（edition-service）
- 由 **`services/edition-service`** 提供：`GET/POST /api/v1/editions`（版本/发行版列表与注册，`key` + `name`）
- 默认宿主机端口 **9111**；健康检查 `GET /health`
- 当前网关尚未代理 `editions` 域，联调时需直连原子服务或后续在 `backend` 增加 `ATOMIC_EDITION_URL` 转发
- 详见 [services/edition-service/README.md](../services/edition-service/README.md)、[gateway-route-map.md](gateway-route-map.md)

---

## 四、数据隔离规则（非常重要）

- 所有业务数据默认按企业隔离
- 用户只能访问自己企业的数据
- 部分场景受角色和组织架构限制
- 查询数据时必须考虑：
  - 企业ID（tenant_id / enterprise_id）
  - 用户ID
  - 角色权限
  - 组织范围

---

## 五、通用业务规则

- 列表接口必须支持分页
- 查询必须支持筛选条件
- 删除操作优先使用“软删除”
- 状态字段优先使用枚举或固定值
- 所有写操作必须考虑权限
- 所有查询必须考虑数据隔离

---

## 六、开发新需求必须确认

开发任何新功能前，必须确认：

1. 是否涉及企业隔离
2. 是否涉及用户权限
3. 是否涉及组织数据范围
4. 是否涉及审批流程
5. 是否涉及日志记录
6. 是否涉及消息通知
7. 是否影响已有模块

---

## 七、相似功能复用原则

新增需求时优先寻找：

1. 相似列表页
2. 相似表单页
3. 相似接口
4. 相似 Service 逻辑
5. 相似 SQL 查询
6. 相似导出逻辑

严禁直接新写一套完全不同的实现。

---

## 八、AI（Cursor）必须遵守

- 不允许臆造业务关系
- 不允许擅自新增核心字段
- 不允许忽略数据隔离
- 不允许绕过权限体系
- 所有实现必须基于现有代码

