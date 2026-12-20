# 移动 H5 二维码扫码链接规范

> **适用范围（唯一）**  
> PC 管理端 → **二维码配置** → 生成供手机扫描的 URL（系统入口码、表单入口码等）。  
>  
> **不适用**  
> - PC 管理端站内页面跳转  
> - PC 端消息「去处理」跳转（走 PC 自己的路由）  
> - 移动 H5 项目内消息跳转（与本文档无关，另行约定）  
>  
> **H5 浏览器与微信公众号**：同一套移动 H5 地址，**不需要**在配置里区分「H5 跳转」和「微信跳转」，只生成 **一条 URL** 写入二维码即可。

前端参考实现：`utils/core/entry-url.js`（`buildUniappQrUrl` / `buildQueryPath` / `buildUniappH5Url`）。

---

## 0. 后端快速结论（配置页怎么写）

### 0.1 要不要分 H5 / 微信两套链接？

**不要。** 二维码里只存 **一条 URL**：

- 手机浏览器扫 → 打开移动 H5
- 微信里扫 → 打开 **同一个** 移动 H5（登录方式可能走微信 OAuth，**链接本身不变**）

后端「二维码配置」表 **无需** `link_type=h5|wechat` 之类字段；微信 OAuth 回调域由运维在微信公众平台配置，与二维码 URL 生成无关。

### 0.2 配置页一条记录 → 怎么生成链接？

PC「二维码配置」保存/预览时，后端按下面步骤生成二维码内容（完整 URL 字符串）：

```
1. 读系统配置：移动 H5 域名 origin、deployPath（如 /m，根目录则为空）
2. 读当前配置：company_id → cid
3. 读用途 purpose + 关联系统/表单/记录
4. 按 purpose 拼 hash_route（见第 3、10 节）
5. 拼完整 URL：{origin}{deployPath}/?cid={cid}#{hash_route}
6. 将完整 URL 交给二维码库生成图片
```

### 0.3 配置页字段与 URL 参数对照

| 配置页字段（示例） | 写入 URL 的位置 | 说明 |
|-------------------|----------------|------|
| 所属公司 / 租户 | `?cid=`（`#` 前） | 必填，= `company_id` |
| 系统 | hash 内 `systemId` | 系统入口、表单类 purpose 都需要 |
| 表单 / 栏目 | hash 内 `columnId` | `create` / `view_single` / `edit_single` / `view_list` 需要 |
| 用途 | 决定 hash **路径** 与 **mode** | 见下表 |
| 记录（如有） | hash 内 `recordId` | 仅 `view_single` / `edit_single` |
| 配置名称 / 系统名 / 表单名 | hash 内 `systemName` 或 `title` | 可选，用于移动页标题展示 |
| 移动 H5 域名 | URL 的 `origin` + `deployPath` | 来自 **系统配置**，不是每条二维码单独填 |

| 配置页「用途」 | purpose 值 | 生成的 hash 路径要点 |
|---------------|------------|---------------------|
| 系统入口 · 入口码 | `system_entry` | `/pages/column/list?systemId=…&systemName=…` |
| 新建 · 入口码 | `create` | `/pages/single/form/page?…&mode=create&…` |
| 查看 · 入口码 | `view_single` | `/pages/single/form/page?…&mode=view&recordId=…` |
| 编辑 · 入口码 | `edit_single` | `/pages/single/form/page?…&mode=edit&recordId=…` |
| 列表 · 入口码（二期） | `view_list` | `/pages/single/form/list?…` |

**固定写死的 query（表单类 purpose 建议带上）：**

| 参数 | 二维码场景固定值 |
|------|------------------|
| `kind` | `form` |
| `formType` | `normal`（或按表单实际类型） |
| `source` | `cube` |

### 0.4 配置页示例（对应预览「系统入口 · 入口码」）

配置：公司 cid=2，系统 systemId=12，系统名「cy测试(新)」，用途=系统入口。

后端生成：

```
http://localhost:5173/?cid=2#/pages/column/list?systemId=12&systemName=cy%E6%B5%8B%E8%AF%95(%E6%96%B0)
```

将此 **完整字符串** 生成二维码；**无需**再配一条微信专用链接。

---

## 1. URL 总结构

```
{scheme}://{host}{deployPath}/?cid={company_id}#{hash_route}
```

| 部分 | 说明 | 示例 |
|------|------|------|
| `scheme` | 生产 `https`，本地 `http` | `https` |
| `host` | 移动 H5 域名（向运维确认） | `cloud.example.com` |
| `deployPath` | 部署子目录；根目录部署时为空 | `/m` 或 `` |
| `cid` | 公司/租户 ID（`company_id`） | `2` |
| `hash_route` | uni-app 路由 + 业务 query | `#/pages/single/form/page?...` |

**本地开发示例：**

```
http://localhost:5173/?cid=2#/pages/column/list?systemId=12&systemName=cy%E6%B5%8B%E8%AF%95(%E6%96%B0)
```

**生产示例子目录部署：**

```
https://cloud.example.com/m/?cid=2#/pages/single/form/page?systemId=12&columnId=8&mode=create&kind=form&formType=normal&source=cube
```

---

## 2. `cid`（公司 ID）

| 项目 | 说明 |
|------|------|
| 含义 | 多租户 **Company ID**，与库表 `company_id` 一致 |
| 作用 | 识别租户；登录时传 `company_id`；数据与权限按租户隔离 |
| **位置** | 必须放在 **`#` 之前** 的 query：`?cid=2` |
| 缺失 | 移动 H5 无法识别公司，登录失败 |

```
✅  https://host/m/?cid=2#/pages/column/list?systemId=12
❌  https://host/m/#/pages/column/list?cid=2&systemId=12
```

---

## 3. 二维码 purpose 与路由映射

PC「二维码配置」中的 **用途（purpose）** 与移动 hash 路由一一对应：

| purpose | 业务含义（配置页） | hash 路由 | 必填参数 |
|---------|-------------------|-----------|----------|
| `system_entry` | 系统入口 · 入口码 | `/pages/column/list` | `systemId` |
| `create` | 新建表单 | `/pages/single/form/page` | `systemId`, `columnId` |
| `view_single` | 查看单条记录 | `/pages/single/form/page` | `systemId`, `columnId`, `recordId` |
| `edit_single` | 编辑单条记录（建议与 create/view 对称） | `/pages/single/form/page` | `systemId`, `columnId`, `recordId` |
| `view_list` | 列表（二期，当前移动页为占位） | `/pages/single/form/list` | `systemId`, `columnId` |

> **对外路径禁止** 使用 `/pages/runtime/form/index`（见第 7 节）。

---

## 4. 表单 `mode` 与参数

| mode | 含义 | 需要 recordId | 移动 H5 行为 |
|------|------|---------------|--------------|
| `create` | 新增 | 否 | 空表单，POST 提交 |
| `view` | 查看 | **是** | 加载记录，只读 |
| `edit` | 编辑 | **是** | 加载记录，PATCH 保存 |

**规则：**

- `create`：固定 `mode=create`，**不要**传 `recordId`
- `view_single`：固定 `mode=view`，**必须**传 `recordId`
- `edit_single`：固定 `mode=edit`，**必须**传 `recordId`
- 不传 `mode` 时，移动 H5 默认按 `create` 处理

`recordId` 为 Mongo 实例 ID，与接口字段 `mongo_instance_id` 一致。

### 4.1 参数字典

| 参数 | 必填 | 说明 |
|------|------|------|
| `systemId` | 视 purpose | 系统 ID |
| `columnId` | 表单类 purpose | 栏目/表单 ID |
| `recordId` | view / edit | 记录实例 ID |
| `mode` | 表单类建议传 | `create` / `view` / `edit` |
| `kind` | 建议 | 固定 `form` |
| `formType` | 建议 | 通常 `normal` |
| `source` | 建议 | 二维码固定 `cube` |
| `title` | 否 | 表单/栏目标题（展示用） |
| `systemName` | 否 | 系统名称（栏目列表页导航标题） |

**别名（移动 H5 兼容读取，后端优先 camelCase）：**

| 标准名 | 别名 |
|--------|------|
| `systemId` | `system_id` |
| `columnId` | `column_id` |
| `recordId` | `record_id` |
| `formType` | `form_type` |
| `systemName` | `system_name`, `menuTitle` |
| `cid` | `companyId` |

空值参数 **不要拼进 URL**。

---

## 5. 编码规则（必遵守）

### 5.1 每个参数值只 encode 一次

使用 UTF-8 的 `encodeURIComponent`（Java：`URLEncoder.encode(..., UTF_8)`）。

```javascript
// ✅ 正确：明文入参，encode 一次
encodeURIComponent('高级字段')
// → %E9%AB%98%E7%BA%A7%E5%AD%97%E6%AE%B5

// ❌ 错误：对已编码字符串再 encode，会出现 %25
encodeURIComponent('%E9%AB%98%E7%BA%A7%E5%AD%97%E6%AE%B5')
// → %25E9%25AB%25...
```

**自检：** 生成的 URL 中不应出现 `%25`（除非业务数据本身含 `%`）。

### 5.2 后端拼链接 vs 移动 App 内部跳转

| 场景 | 编码方式 |
|------|----------|
| **PC 生成二维码 URL（本文档）** | hash 内 query：**每个 value encode 一次** |
| 移动 App 内部 `navigateTo` | 由移动前端自行处理，**后端无需关心** |

后端 **只需** 实现「encode 一次」的 `buildQueryPath` 逻辑，**不要**照搬移动前端的 `buildUniappPageUrl`（那是 App 内部防二次编码用的）。

---

## 6. 完整 URL 示例

### 6.1 系统入口（`system_entry`）

对应配置页：「系统入口 · 入口码」。

```
https://cloud.example.com/m/?cid=2#/pages/column/list?systemId=12&systemName=cy%E6%B5%8B%E8%AF%95(%E6%96%B0)
```

### 6.2 新建表单（`create`）

```
https://cloud.example.com/m/?cid=2#/pages/single/form/page?systemId=12&columnId=8&mode=create&kind=form&formType=normal&source=cube&title=%E9%AB%98%E7%BA%A7%E5%AD%97%E6%AE%B5
```

### 6.3 查看单条（`view_single`）

```
https://cloud.example.com/m/?cid=2#/pages/single/form/page?systemId=12&columnId=8&mode=view&recordId=67890abcdef123456789&kind=form&formType=normal&source=cube
```

### 6.4 编辑单条（`edit_single`）

```
https://cloud.example.com/m/?cid=2#/pages/single/form/page?systemId=12&columnId=8&mode=edit&recordId=67890abcdef123456789&kind=form&formType=normal&source=cube
```

### 6.5 列表（`view_list`，二期）

```
https://cloud.example.com/m/?cid=2#/pages/single/form/list?systemId=12&columnId=8&title=%E9%AB%98%E7%BA%A7%E5%AD%97%E6%AE%B5
```

---

## 7. 扫码后的页面跳转（测试必读）

表单类二维码生成的 hash 路径为 **`/pages/single/form/page`**。用户扫码打开后，移动 H5 会 **自动跳转** 到内部实现页：

```
后端生成（二维码内）:
  #/pages/single/form/page?systemId=12&columnId=8&mode=create&...

用户手机浏览器最终可能显示:
  #/pages/runtime/form/index?systemId=12&columnId=8&mode=create&...
```

| 现象 | 是否正常 |
|------|----------|
| 短暂显示「正在跳转…」 | ✅ 正常 |
| 地址栏变为 `runtime/form/index`，参数仍在 | ✅ 正常 |
| 表单能加载、可提交 | ✅ 正常 |
| 一直停在「正在跳转…」 | ❌ 检查 `systemId` / `columnId` 是否缺失 |
| 标题乱码 `%E6%B5%8B` 字面显示 | ❌ 编码重复，见第 5 节 |

**结论：** 后端 **只生成** `single/form/page`；变成 `runtime/form/index` 由移动 H5 自动完成，**不是 Bug**。

---

## 8. 微信公众号说明（与 H5 共用链接，后端无需双配）

| 问题 | 答案 |
|------|------|
| 要不要配两套跳转链接？ | **不要**，二维码只存一条 URL |
| 微信里扫和浏览器扫 URL 一样吗？ | **一样** |
| 微信里登录方式不同怎么办？ | 移动 H5 内部自动处理 OAuth，**不改二维码 URL** |
| 后端要额外做什么？ | 无；OAuth 回调域由运维在微信公众平台配 `host` |

回调地址示例（运维配置用，**不是**二维码内容）：

```
https://cloud.example.com/m/?cid=2#/pages/login/wechat-callback
```

`deployPath` 由运维/部署决定，后端生成二维码时需与 **实际移动 H5 访问地址** 一致。

---

## 9. 后端拼 URL 参考（Java）

```java
import java.net.URLEncoder;
import java.nio.charset.StandardCharsets;
import java.util.*;

public final class UniappQrUrl {

    /** hash 内路径：每个 value encode 一次 */
    public static String buildQueryPath(String path, Map<String, String> params) {
        List<String> pairs = new ArrayList<>();
        for (Map.Entry<String, String> e : params.entrySet()) {
            String v = e.getValue();
            if (v == null || v.isBlank()) continue;
            pairs.add(URLEncoder.encode(e.getKey(), StandardCharsets.UTF_8) + "="
                    + URLEncoder.encode(v, StandardCharsets.UTF_8));
        }
        String p = path.startsWith("/") ? path : "/" + path;
        return pairs.isEmpty() ? p : p + "?" + String.join("&", pairs);
    }

    /** 完整扫码 URL */
    public static String buildH5Url(String origin, String deployPath, String cid, String hashPath) {
        String base = origin.replaceAll("/+$", "")
                + (deployPath == null || deployPath.isBlank() ? "" : deployPath) + "/";
        String hash = hashPath.startsWith("/") ? hashPath : "/" + hashPath;
        return base + "?cid=" + URLEncoder.encode(cid, StandardCharsets.UTF_8) + "#" + hash;
    }

    /** purpose → hash 路径（不含 origin / cid） */
    public static String buildHashPath(String purpose, Map<String, String> p) {
        String systemId = p.getOrDefault("systemId", "");
        String columnId = p.getOrDefault("columnId", "");
        String recordId = p.getOrDefault("recordId", "");
        String kind = p.getOrDefault("kind", "form");
        String formType = p.getOrDefault("formType", "normal");
        String source = p.getOrDefault("source", "cube");

        return switch (purpose) {
            case "system_entry" -> buildQueryPath("/pages/column/list", Map.of(
                    "systemId", systemId,
                    "systemName", nullToEmpty(p.get("systemName"))
            ));
            case "create" -> buildQueryPath("/pages/single/form/page", filter(Map.of(
                    "systemId", systemId,
                    "columnId", columnId,
                    "mode", "create",
                    "kind", kind,
                    "formType", formType,
                    "source", source,
                    "title", nullToEmpty(p.get("title"))
            )));
            case "view_single" -> buildQueryPath("/pages/single/form/page", filter(Map.of(
                    "systemId", systemId,
                    "columnId", columnId,
                    "mode", "view",
                    "recordId", recordId,
                    "kind", kind,
                    "formType", formType,
                    "source", source,
                    "title", nullToEmpty(p.get("title"))
            )));
            case "edit_single" -> buildQueryPath("/pages/single/form/page", filter(Map.of(
                    "systemId", systemId,
                    "columnId", columnId,
                    "mode", "edit",
                    "recordId", recordId,
                    "kind", kind,
                    "formType", formType,
                    "source", source,
                    "title", nullToEmpty(p.get("title"))
            )));
            case "view_list" -> buildQueryPath("/pages/single/form/list", filter(Map.of(
                    "systemId", systemId,
                    "columnId", columnId,
                    "title", nullToEmpty(p.get("title"))
            )));
            default -> "";
        };
    }

    private static String nullToEmpty(String s) { return s == null ? "" : s; }

    private static Map<String, String> filter(Map<String, String> m) {
        Map<String, String> out = new LinkedHashMap<>();
        m.forEach((k, v) -> { if (v != null && !v.isBlank()) out.put(k, v); });
        return out;
    }
}
```

---

## 10. purpose 速查（配置页 → URL）

```
system_entry:
  /pages/column/list?systemId={systemId}&systemName={可选}

create:
  /pages/single/form/page?systemId={}&columnId={}&mode=create&kind=form&formType=normal&source=cube&title={可选}

view_single:
  /pages/single/form/page?systemId={}&columnId={}&mode=view&recordId={}&kind=form&formType=normal&source=cube

edit_single:
  /pages/single/form/page?systemId={}&columnId={}&mode=edit&recordId={}&kind=form&formType=normal&source=cube

view_list:
  /pages/single/form/list?systemId={}&columnId={}&title={可选}
```

完整 URL = `{origin}{deployPath}/?cid={cid}#` + 上表 hash 路径。

---

## 11. 上线前自检清单

- [ ] 链接含 `?cid=` 且在 `#` 之前
- [ ] hash 以 `/pages/single/form/page` 或 `/pages/column/list` 等 **对外路由** 开头
- [ ] 中文参数为 `%E6...`，**无** `%25E6...`
- [ ] `create` 无 `recordId`；`view` / `edit` 有 `recordId`
- [ ] `source=cube`（二维码场景）
- [ ] `host` + `deployPath` 与移动 H5 实际部署一致
- [ ] 扫码后表单能打开（最终地址可能是 `runtime/form/index`，属正常）

---

## 12. 修订记录

| 日期 | 说明 |
|------|------|
| 2026-09-17 | 初版：仅覆盖 PC 二维码配置 → 移动 H5 扫码 |
| 2026-09-17 | 补充第 0 节：配置页字段对照、H5/微信不双配 |
