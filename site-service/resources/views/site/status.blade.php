{{-- 公开访问的兜底页（nginx @site_fallback → /site-api/v1/fallback）：404 / 维护中 / 已下线。不带任何站点内容。 --}}
<!DOCTYPE html>
<html lang="zh-CN">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex"><title>{{ $title }}</title>
<style>body{margin:0;font-family:-apple-system,"PingFang SC","Microsoft YaHei",sans-serif;background:#f4f7fb;color:#1f2329;display:flex;min-height:100vh;align-items:center;justify-content:center}div{text-align:center;padding:24px}h1{font-size:22px;margin:0 0 8px}p{color:#5b6472;margin:0}</style></head>
<body><div><h1>{{ $title }}</h1><p>{{ $message }}</p></div></body>
</html>
