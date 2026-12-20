# jdy2 手机版 H5（mobile-h5 的构建产物）：<公网地址>/m/。hash 路由（页面路径都在 # 后面），
# 所以只需把 /m/ 下找不到的路径回落到 /m/index.html，刷新不会 404。接口仍走同源 /api → 网关。
# 被 jdy2-front.conf（5174）和 jdy2-domain.conf（域名）各 include 一次。
# 由 /opt/jdy2/bin/29-mobile-h5.sh 生成，别手改；04-fpm-nginx.sh 重渲染站点时会保留 include 这一行。
# 相对 Location（XS / RS H5-P2-3）：不然 nginx 用 Host 头拼绝对地址，入口机转发时会变成 :5174
location = /m { absolute_redirect off; return 301 /m/; }
# 入口页、运行时配置、图片：不缓存（发版后旧的 index.html 会引用已经删掉的分块，表现为白屏）
location ^~ /m/ {
    alias /opt/jdy2/mobile-h5/dist/;
    index index.html;
    try_files $uri $uri/ /m/index.html;
    add_header Cache-Control "no-cache" always;
    add_header Content-Security-Policy "object-src 'none'; base-uri 'self'; form-action 'self'" always;
    add_header Content-Security-Policy-Report-Only "default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob: https:; media-src 'self' blob: https:; font-src 'self' data:; connect-src 'self'; frame-src 'none'; worker-src 'self' blob:; object-src 'none'; base-uri 'self'; form-action 'self'" always;
    add_header Permissions-Policy "camera=(self), geolocation=(self), microphone=(), payment=(), usb=()" always;
    include /etc/nginx/conf.d/jdy2-sec-headers.inc;
}
# 构建产物的文件名带内容哈希，可以长缓存
location ^~ /m/assets/ {
    alias /opt/jdy2/mobile-h5/dist/assets/;
    access_log off;
    expires 1y;
    add_header Cache-Control "public, immutable" always;
    add_header Content-Security-Policy "object-src 'none'; base-uri 'self'; form-action 'self'" always;
    add_header Content-Security-Policy-Report-Only "default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob: https:; media-src 'self' blob: https:; font-src 'self' data:; connect-src 'self'; frame-src 'none'; worker-src 'self' blob:; object-src 'none'; base-uri 'self'; form-action 'self'" always;
    add_header Permissions-Policy "camera=(self), geolocation=(self), microphone=(), payment=(), usb=()" always;
    include /etc/nginx/conf.d/jdy2-sec-headers.inc;
}
