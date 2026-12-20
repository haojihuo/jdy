# jdy2 安全响应头。由 04-fpm-nginx.sh / hotfix-audit-2026-12.sh 生成，别手改。
# HSTS 只在 HTTPS 下起作用，5174 明文入口带上它浏览器会忽略，所以两个入口共用这一份。
add_header Strict-Transport-Security "max-age=15552000" always;
add_header X-Content-Type-Options "nosniff" always;
add_header Referrer-Policy "strict-origin-when-cross-origin" always;
# 允许嵌入本站的外站来自 jdy2.conf 的 JDY2_FRAME_ANCESTORS（没写而装了身份桥时用对接约定里的默认值）
add_header Content-Security-Policy "frame-ancestors 'self' https://snap1.diandianjfb.cn https://snap.jdyclouds.com" always;
add_header Content-Security-Policy-Report-Only "default-src 'self'; script-src 'self' 'unsafe-inline' 'unsafe-eval' blob: https://res.wx.qq.com https://*.amap.com; style-src 'self' 'unsafe-inline' https://*.amap.com; img-src 'self' data: blob: https:; font-src 'self' data:; connect-src 'self' ws: wss: https://*.amap.com; frame-src 'self' blob: https://open.weixin.qq.com https://*.wps.cn https://*.kdocs.cn; worker-src 'self' blob:; object-src 'none'; base-uri 'self'" always;
