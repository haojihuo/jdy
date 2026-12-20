# 企业与组织

## 企业

```bash
python scripts/jdy.py auth companies                  # 当前账号可登录的企业
python scripts/jdy.py org companies                   # 企业列表（平台企业 / 超管视角）
python scripts/jdy.py org create-enterprise --name "新企业" --code newco [--contact 张三] [--address ...] [--identity-type ...] [--plan-id 1]
```

`create-enterprise` 用当前手机号+密码先拿「建企前会话」（`POST /auth/prelogin-session`），再 `POST /auth/create-enterprise`，
当前账号成为新企业的超级管理员；新企业默认试用套餐。租户库在后台初始化，1～2 分钟内 `org` 命令可能 409「数据库尚未就绪」。
接口同步耗时较长，nginx 可能 504 —— 之后 `auth companies` 看到新企业即表示成功。
注意：**企业注册（新手机号）要短信验证码**，脚本不做；只支持已有账号再开企业。

## 部门

```bash
python scripts/jdy.py org depts                       # 树：items[0] 是根部门（企业名）
python scripts/jdy.py org dept-add --name "质量部" [--parent-id 1]   # 不给 parent 默认挂根部门（企业只能有一个根）
python scripts/jdy.py org dept-update 2 --name "质量管理部"
python scripts/jdy.py org dept-move 2 --parent-id 3
python scripts/jdy.py org dept-remove 2               # 下面有成员或子部门会被拒
```

## 成员

```bash
python scripts/jdy.py org members [--keyword 张] [--dept-id 2] [--page 1 --page-size 50]
python scripts/jdy.py org member 2                    # iam_user_id
python scripts/jdy.py org member-stats
python scripts/jdy.py org member-add --mobile 139xxxxxxxx --name "张三" --dept-id 2 --level employee [--email ..] [--employee-no E001] [--head]
python scripts/jdy.py org member-update 2 --level admin --status active --dept-id 3 [--head]
python scripts/jdy.py org member-remove 2
```

- 成员 id 用返回体里的 `id`（iam_user_id），不是 `user_id`（平台用户 id）。
- `permission_level`：`super_admin` 超级管理员 / `admin` 管理员 / `employee` 员工。
- `member_status`：`active` / `frozen`。
- 新增成员必须给部门；手机号在平台内唯一，已有账号的手机号会直接把该用户加入企业。
- 审批流、表单成员字段、发布范围里的「用户 id」都是 iam_user_id。

## 角色（已停用）

`org roles` / `org role-add` / `org role-remove` 已停用：网关把遗留的 `/role` 接口当平台内部接口拦掉了（404），
命令现在直接返回 `UNSUPPORTED`（退出码 5），不再发请求。角色原本也只是标签，审批流不支持按角色选人。

## 管理员权限组（admin-perm）

控制「管理员」能进哪些后台功能。两个域：`cloud`（云平台系统）、`basic`（基础设置）。

```bash
python scripts/jdy.py org perm-catalog [--domain basic]    # domains + 每个域的权限项 perm_key
python scripts/jdy.py org perm-groups [--domain basic]
python scripts/jdy.py org perm-group-add --domain basic --name "搭建组"
python scripts/jdy.py org perm-group-members 1 --users 2,5
python scripts/jdy.py org perm-group-items 1 --json '[{"perm_key":"approvalFlow","access_level":"edit"},{"perm_key":"dataFactory","access_level":"view"}]'
python scripts/jdy.py org perm-group-scope 1 --mode all | --mode custom --json '{"scopes":[{"system_app_id":2}]}'
python scripts/jdy.py org perm-group-remove 1
```

`access_level`：`none` / `view` / `edit`。
basic 域的 perm_key 示例：`formDesignerSystem`（可搭建的系统范围，配合 build-scope）、`formDesignerMaintain`、`approvalFlow`、`dataFactory`、`messagePush`、`qrCodeSettings`。

## 员工菜单授权（member-menu-grants）

给 **employee** 开放个别后台菜单（admin / super_admin 不适用，会 422「only employee can receive member menu grants」）。

```bash
python scripts/jdy.py org menu-catalog                      # route_key 列表
python scripts/jdy.py org menu-grant 7
python scripts/jdy.py org menu-grant-set 7 --routes basic-settings_approval-flow,basic-settings_data-factory
```

## 系统可见成员

```bash
python scripts/jdy.py system members 2
python scripts/jdy.py system set-members 2 --users 2,5      # 整份替换
```

这是系统级入口可见性；表单数据权限由 `column publish` 的 scopes 决定（见 build.md）。

## 批量操作提醒

- 批量加人 / 改权限 / 删人前，先把名单列给用户确认。
- 删除部门、移除成员不可逆；移除成员不会删平台账号，只是退出企业。
