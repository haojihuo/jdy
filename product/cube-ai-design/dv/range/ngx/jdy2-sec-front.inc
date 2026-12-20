# jdy2 公网站点（5174、域名 443）的 server 级安全配置。由 04-fpm-nginx.sh / hotfix-audit-2026-12.sh 生成，别手改。
include /etc/nginx/conf.d/jdy2-sec-headers.inc;
if ($jdy2_deny) { return 404; }
# 登录 / 注册 / 重置密码 / 建企业、发短信、其余接口：三档限速（速率在 jdy2-00-security.conf）
limit_req zone=jdy2_auth burst=60 nodelay;
limit_req zone=jdy2_sms burst=5 nodelay;
limit_req zone=jdy2_api burst=300 nodelay;
limit_conn jdy2_stream 20;
# 文本类响应压缩（入口 JS 2.6MB，压完约四分之一）。事件流（text/event-stream）不在列表里，不受影响。
gzip on;
gzip_min_length 1024;
gzip_comp_level 5;
gzip_vary on;
gzip_proxied any;
gzip_types text/plain text/css text/xml application/json application/javascript application/xml image/svg+xml;
