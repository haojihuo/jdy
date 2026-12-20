<?php

namespace App\Http\Controllers;

use Illuminate\Http\Response;

/**
 * 落地页 / 错误页：bridge-service 自己渲染的极简 HTML（同源 5174，才能写 vueweb 的 localStorage）。
 * 不用 Blade，省掉 views 目录；文案里不出现 token / 手机号。
 */
final class LandingPage
{
    /** 有 ticket：页面自己 POST /sso/redeem，把 token / companyId 按 vueweb 的方式写进 localStorage 后跳首页 */
    public static function redeem(string $home, string $storagePrefix): Response
    {
        $cfg = json_encode(['home' => $home, 'prefix' => $storagePrefix], JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        $body = <<<HTML
<div class="card" id="card">
  <div class="spin" id="spin"></div>
  <h1 id="title">正在进入津点云…</h1>
  <p id="msg" class="muted">请稍候，正在为你准备登录态。</p>
  <p id="actions" class="hidden"><a id="login" href="{$home}">用密码登录</a></p>
  <p id="framed" class="hidden"><button id="open" type="button" class="btn">点击进入津点云</button></p>
</div>
<script>
(function () {
  var cfg = {$cfg};
  var qs = new URLSearchParams(location.search);
  var ticket = qs.get('ticket') || '';
  var el = function (id) { return document.getElementById(id); };
  function fail(text) {
    el('spin').className = 'hidden';
    el('title').textContent = '无法进入津点云';
    el('msg').textContent = text || '请回到普惠智巡重新点击「进入」。';
    el('msg').className = 'err';
    el('actions').className = '';
  }
  if (!ticket) { fail('缺少兑换票，请从普惠智巡的「外部系统」里进入。'); return; }
  // 内嵌在普惠智巡的 iframe 里时，也直接在 iframe 内兑换并跳津点云首页：本页与 vueweb 同源、同一顶层站点，
  // 共用同一份（按顶层站点分区的）localStorage，vueweb 在 iframe 里照样读得到 token。
  // 只有浏览器彻底禁止第三方上下文写存储（Chrome「阻止第三方 Cookie」/ 无痕模式等）时，才退到「新窗口打开」。
  var framed = false;
  try { framed = window.top !== window.self; } catch (e) { framed = true; }
  function storageOk() {
    try { var k = cfg.prefix + '__probe'; localStorage.setItem(k, '1'); localStorage.removeItem(k); return true; } catch (e) { return false; }
  }
  function openInNewWindow() {
    var full = location.href;
    el('spin').className = 'hidden';
    el('title').textContent = '请在新窗口中打开';
    el('msg').textContent = '当前浏览器禁止内嵌页面保存登录状态，请点击按钮在新窗口进入津点云。';
    el('framed').className = '';
    el('open').onclick = function () {
      var w = null;
      try { w = window.open(full, '_blank', 'noopener'); } catch (e) {}
      if (!w) { try { window.top.location.href = full; } catch (e) { location.href = full; } }
      else { el('title').textContent = '已在新窗口打开'; el('msg').textContent = '可以关闭这个页面了。'; el('framed').className = 'hidden'; }
    };
  }
  if (framed && !storageOk()) { openInNewWindow(); return; }
  // 地址栏里的 ticket 立刻抹掉（即使兑换失败也不留）
  try { history.replaceState(null, '', location.pathname); } catch (e) {}
  var redeemUrl = location.pathname.replace(/\\/sso\\/landing\\/?\$/, '/sso/redeem');
  fetch(redeemUrl, {
    method: 'POST', credentials: 'omit', cache: 'no-store',
    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
    body: JSON.stringify({ ticket: ticket })
  }).then(function (r) { return r.json().then(function (d) { d.__status = r.status; return d; }); })
    .then(function (d) {
      if (!d || !d.ok || !d.token) { throw new Error((d && d.message) || '兑换失败'); }
      var P = cfg.prefix;
      try {
        // 与 vueweb loginByToken 一致：token / companyId 以 JSON 形式写入，refreshToken 移除
        localStorage.setItem(P + 'token', JSON.stringify(String(d.token)));
        localStorage.setItem(P + 'companyId', JSON.stringify(Number(d.company_id)));
        localStorage.setItem(P + 'lastLoginUserId', JSON.stringify(String(d.user_id)));
        localStorage.removeItem(P + 'refreshToken');
      } catch (e) { throw new Error('浏览器禁止写入本地存储（隐私模式 / 阻止第三方 Cookie？）'); }
      el('title').textContent = '登录成功，正在跳转…';
      location.replace(cfg.home || '/');
    })
    .catch(function (e) { fail(e && e.message ? e.message : '兑换失败'); });
})();
</script>
HTML;

        return self::wrap($body, 200);
    }

    public static function error(string $title, string $message, int $status, string $home): Response
    {
        $t = e($title);
        $m = e($message);
        $body = <<<HTML
<div class="card">
  <h1>{$t}</h1>
  <p class="err">{$m}</p>
  <p><a href="{$home}">用密码登录津点云</a></p>
</div>
HTML;

        return self::wrap($body, $status);
    }

    private static function wrap(string $body, int $status): Response
    {
        $html = <<<HTML
<!doctype html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="referrer" content="no-referrer">
<meta name="robots" content="noindex, nofollow">
<title>津点云 · 身份桥</title>
<style>
  html,body{margin:0;height:100%;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI","PingFang SC","Microsoft YaHei",sans-serif;background:#f5f7fb;color:#1f2d3d}
  body{display:flex;align-items:center;justify-content:center}
  .card{background:#fff;border-radius:12px;box-shadow:0 6px 24px rgba(31,45,61,.08);padding:36px 40px;max-width:420px;width:90%;text-align:center}
  h1{font-size:18px;margin:12px 0 8px;font-weight:600}
  p{margin:8px 0;font-size:14px;line-height:1.6}
  .muted{color:#7a8599}.err{color:#c0392b}.hidden{display:none}
  a{color:#2f6bff;text-decoration:none}a:hover{text-decoration:underline}
  .btn{background:#2f6bff;color:#fff;border:0;border-radius:8px;padding:10px 24px;font-size:15px;cursor:pointer;margin-top:8px}.btn:hover{background:#2558d6}
  .spin{width:32px;height:32px;border:3px solid #e3e8f0;border-top-color:#2f6bff;border-radius:50%;margin:0 auto;animation:r .8s linear infinite}
  @keyframes r{to{transform:rotate(360deg)}}
</style>
</head>
<body>
{$body}
</body>
</html>
HTML;

        return new Response($html, $status, [
            'Content-Type' => 'text/html; charset=utf-8',
            'Cache-Control' => 'no-store, no-cache, must-revalidate, private',
            'Referrer-Policy' => 'no-referrer',
            // X-Frame-Options / CSP frame-ancestors 由 NoStoreHeaders 中间件按路由决定
        ]);
    }
}
