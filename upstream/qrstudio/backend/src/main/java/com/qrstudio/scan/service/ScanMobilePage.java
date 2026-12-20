package com.qrstudio.scan.service;

import java.nio.charset.StandardCharsets;
import org.springframework.http.HttpStatus;
import org.springframework.http.MediaType;
import org.springframework.http.ResponseEntity;
import org.springframework.util.StringUtils;

/**
 * 手机扫码落地页：打印二维码被扫后展示的结果页（停用 / 过期 / 异常 / 失效等）。
 */
public final class ScanMobilePage {

    private ScanMobilePage() {
    }

    public static ResponseEntity<String> fromException(HttpStatus status, String code, String message) {
        PageCopy copy = copyFor(code, message);
        return render(status, copy);
    }

    public static ResponseEntity<String> pendingBusiness(String shortCode) {
        String codeText = StringUtils.hasText(shortCode) ? shortCode.trim() : "-";
        return render(
                HttpStatus.OK,
                new PageCopy(
                        "info",
                        "业务跳转准备中",
                        "二维码有效，业务页面尚未接入。",
                        "短码 " + codeText + " 已校验通过。请联系管理员完成手机端业务跳转配置后重试。",
                        "请稍后重试，或联系管理员"));
    }

    private static PageCopy copyFor(String code, String message) {
        String safeMessage = StringUtils.hasText(message) ? message.trim() : "该二维码当前不可用。";
        return switch (code == null ? "" : code) {
            case "CONFIG_DISABLED" -> new PageCopy(
                    "disabled",
                    "配置已停用",
                    safeMessage,
                    "管理员已停用该二维码配置，扫码暂时无法继续。",
                    "如需使用，请联系管理员重新启用");
            case "FORM_DISABLED" -> new PageCopy(
                    "disabled",
                    "表单已停用",
                    safeMessage,
                    "关联业务表单已停用，按失效规则该二维码已失效。",
                    "请联系管理员检查表单状态或重新配置");
            case "CONFIG_ABNORMAL" -> new PageCopy(
                    "abnormal",
                    "配置异常",
                    safeMessage,
                    "配置依赖的系统、表单或字段不可用，需管理员修复后才能扫码。",
                    "请联系管理员修复并启用配置");
            case "QR_EXPIRED", "CONFIG_EXPIRED" -> new PageCopy(
                    "expired",
                    "二维码已过期",
                    safeMessage,
                    "该二维码已超过有效期，旧打印件不可继续使用。",
                    "请联系管理员重新生成并打印最新二维码");
            case "QR_INVALID", "CONFIG_UPDATED" -> new PageCopy(
                    "invalid",
                    "二维码已失效",
                    safeMessage,
                    "配置已变更或旧码已作废，请使用最新打印的二维码。",
                    "请联系管理员获取最新二维码");
            case "SOURCE_DELETED", "RECORD_DELETED" -> new PageCopy(
                    "abnormal",
                    "上游资源已删除",
                    safeMessage,
                    "该二维码仍可识别，但关联的上游资源已经删除，无法继续跳转。",
                    "请联系管理员确认业务数据状态");
            case "QR_NOT_FOUND", "CONFIG_NOT_FOUND", "INVALID_SHORT_CODE" -> new PageCopy(
                    "invalid",
                    "二维码不存在",
                    safeMessage,
                    "未找到对应二维码，可能已被删除或短码不正确。",
                    "请核对打印件，或联系管理员");
            case "NO_PERMISSION" -> new PageCopy(
                    "permission",
                    "暂无权限",
                    safeMessage,
                    "当前账号无权查看该业务数据，无法继续。",
                    "请更换有权限的账号后重试，或联系管理员授权");
            // NEED_LOGIN：不做成结果页，应对接后 302 跳转宿主登录页（见 VALIDATION_RULES §13.2）
            case "JUMP_URL_INVALID" -> new PageCopy(
                    "invalid",
                    "跳转链接无效",
                    safeMessage,
                    "管理员配置的跳转地址无效，暂时无法打开目标页面。",
                    "请联系管理员重新配置跳转链接");
            case "ENTRY_TARGET_MISSING" -> new PageCopy(
                    "invalid",
                    "无法跳转",
                    safeMessage,
                    "入口码缺少跳转所需信息，不能打开移动页面。",
                    "请联系管理员补全配置后重试");
            default -> new PageCopy(
                    "invalid",
                    "二维码不可用",
                    safeMessage,
                    "当前无法完成扫码访问。",
                    "请联系管理员处理");
        };
    }

    private static ResponseEntity<String> render(HttpStatus status, PageCopy copy) {
        String body = """
                <!DOCTYPE html>
                <html lang="zh-CN">
                <head>
                  <meta charset="UTF-8"/>
                  <meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover"/>
                  <meta name="format-detection" content="telephone=no"/>
                  <title>%s</title>
                  <style>
                    :root{
                      --bg:#eef1f4;--card:#fff;--text:#18212f;--muted:#5b6573;--line:#e6ebf0;
                      --accent:#1f6feb;--ok:#0f7b4c;--warn:#b54708;--bad:#c4322d;--soft:#6b7280;
                    }
                    *{box-sizing:border-box}
                    body{
                      margin:0;min-height:100vh;min-height:100dvh;
                      font-family:"PingFang SC","Hiragino Sans GB","Microsoft YaHei",sans-serif;
                      color:var(--text);
                      background:
                        radial-gradient(120%% 80%% at 50%% -10%%,#d9e4f2 0%%,transparent 55%%),
                        linear-gradient(180deg,#f5f7fa 0%%,var(--bg) 100%%);
                      display:flex;flex-direction:column;
                    }
                    .wrap{flex:1;display:flex;align-items:center;justify-content:center;padding:28px 18px 36px}
                    .card{
                      width:100%%;max-width:420px;background:var(--card);border:1px solid var(--line);
                      border-radius:20px;padding:28px 22px 24px;
                      box-shadow:0 18px 40px rgba(24,33,47,.08);
                      text-align:center;
                    }
                    .badge{
                      width:64px;height:64px;margin:0 auto 16px;border-radius:50%%;
                      display:grid;place-items:center;font-size:28px;font-weight:700;line-height:1;
                    }
                    .badge.disabled,.badge.abnormal,.badge.invalid{background:#fdecec;color:var(--bad)}
                    .badge.expired{background:#fff4e5;color:var(--warn)}
                    .badge.permission{background:#eef4ff;color:var(--accent)}
                    .badge.info{background:#eaf7f0;color:var(--ok)}
                    h1{margin:0 0 10px;font-size:22px;letter-spacing:.02em}
                    .msg{margin:0 0 10px;font-size:15px;line-height:1.65;color:var(--text)}
                    .desc{margin:0 0 18px;font-size:13px;line-height:1.6;color:var(--muted)}
                    .hint{
                      margin:0;padding:12px 14px;border-radius:12px;background:#f7f9fb;
                      border:1px solid var(--line);font-size:13px;color:var(--soft);line-height:1.5
                    }
                    .brand{margin-top:18px;font-size:12px;color:#9aa3af;letter-spacing:.08em}
                  </style>
                </head>
                <body>
                  <div class="wrap">
                    <main class="card" role="main">
                      <div class="badge %s" aria-hidden="true">%s</div>
                      <h1>%s</h1>
                      <p class="msg">%s</p>
                      <p class="desc">%s</p>
                      <p class="hint">%s</p>
                      <div class="brand">QRStudio</div>
                    </main>
                  </div>
                </body>
                </html>
                """.formatted(
                escape(copy.title()),
                escape(copy.kind()),
                iconFor(copy.kind()),
                escape(copy.title()),
                escape(copy.message()),
                escape(copy.description()),
                escape(copy.hint()));
        return ResponseEntity.status(status)
                .contentType(new MediaType("text", "html", StandardCharsets.UTF_8))
                .body(body);
    }

    private static String iconFor(String kind) {
        return switch (kind) {
            case "expired" -> "!";
            case "permission" -> "?";
            case "info" -> "i";
            default -> "×";
        };
    }

    private static String escape(String value) {
        if (value == null) {
            return "";
        }
        return value
                .replace("&", "&amp;")
                .replace("<", "&lt;")
                .replace(">", "&gt;")
                .replace("\"", "&quot;");
    }

    private record PageCopy(String kind, String title, String message, String description, String hint) {
    }
}
