# jdy2 服务商推广的公开入口（契约 product/19 §2；PR.md §3、PV.md §3、RP-review.md）。被 jdy2-front.conf（5174）和 jdy2-domain.conf（域名）各 include 一次。
# 由 /opt/jdy2/bin/30-partner-promo.sh 生成，别手改；04-fpm-nginx.sh 重渲染站点时会保留 include 这一行。
# 只放行 partner-service 的 partner-public/referral、partner-public/promo 两组公开口；/api/v1/internal/** 不对外（走通用 /api → 网关，网关不转发）。
#
# 推广短链 /r/<邀请码>[?s=素材短号] → partner 记点击、签票据、302 到 H5 落地页（相对地址）
location ~ "^/r/([A-Za-z0-9]{4,16})$" {
    limit_req zone=jdy2_promo_pub burst=20 nodelay;
    limit_req_status 429;
    rewrite ^/r/([A-Za-z0-9]+)$ /api/v1/partner-public/referral/r/$1 break;
    proxy_pass http://127.0.0.1:9229;
    proxy_http_version 1.1;
        proxy_set_header Host $http_host;
        proxy_set_header X-Real-IP $remote_addr;
        proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto $scheme;
        proxy_set_header Connection "";
        # 网关 / 服务间身份头只能由网关带：公网进来的一律清掉（partner 的公开口本来不认它们，这里再兜一层）
        proxy_set_header X-Partner-Gateway-Token "";
        proxy_set_header X-Partner-Internal-Token "";
        proxy_set_header X-Service-Name "";
        proxy_set_header X-Company-Id "";
        proxy_set_header X-User-Id "";
        proxy_set_header X-Real-User-Id "";
        proxy_set_header X-Platform-Admin "";
        proxy_set_header X-Company-Role "";
        proxy_set_header X-Delegate-Id "";
    proxy_read_timeout 30s;
}
# 落地页信息 / Logo（免登录，不经网关）
location ^~ /api/v1/partner-public/referral/ {
    limit_req zone=jdy2_promo_pub burst=60 nodelay;
    limit_req_status 429;
    proxy_pass http://127.0.0.1:9229;
    proxy_http_version 1.1;
        proxy_set_header Host $http_host;
        proxy_set_header X-Real-IP $remote_addr;
        proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto $scheme;
        proxy_set_header Connection "";
        # 网关 / 服务间身份头只能由网关带：公网进来的一律清掉（partner 的公开口本来不认它们，这里再兜一层）
        proxy_set_header X-Partner-Gateway-Token "";
        proxy_set_header X-Partner-Internal-Token "";
        proxy_set_header X-Service-Name "";
        proxy_set_header X-Company-Id "";
        proxy_set_header X-User-Id "";
        proxy_set_header X-Real-User-Id "";
        proxy_set_header X-Platform-Admin "";
        proxy_set_header X-Company-Role "";
        proxy_set_header X-Delegate-Id "";
    proxy_read_timeout 30s;
}
# 帧印回调（HMAC 验签 + 投递号防重放）与成片 / 封面签名下载（HMAC、绑定主体、10 分钟）：免登录、不经网关
location ^~ /api/v1/partner-public/promo/ {
    limit_req zone=jdy2_promo_file burst=30 nodelay;
    limit_req_status 429;
    client_max_body_size 1m;
    proxy_pass http://127.0.0.1:9229;
    proxy_http_version 1.1;
        proxy_set_header Host $http_host;
        proxy_set_header X-Real-IP $remote_addr;
        proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto $scheme;
        proxy_set_header Connection "";
        # 网关 / 服务间身份头只能由网关带：公网进来的一律清掉（partner 的公开口本来不认它们，这里再兜一层）
        proxy_set_header X-Partner-Gateway-Token "";
        proxy_set_header X-Partner-Internal-Token "";
        proxy_set_header X-Service-Name "";
        proxy_set_header X-Company-Id "";
        proxy_set_header X-User-Id "";
        proxy_set_header X-Real-User-Id "";
        proxy_set_header X-Platform-Admin "";
        proxy_set_header X-Company-Role "";
        proxy_set_header X-Delegate-Id "";
    proxy_read_timeout 300s;
    proxy_buffering off;
}
# 平台上传底片（经网关鉴权）：放宽本口的请求体与超时；其余平台 / 伙伴接口照通用 /api
location = /api/v1/partner/admin/promo/templates {
    client_max_body_size 20m;
    proxy_pass http://127.0.0.1:8081;
    proxy_http_version 1.1;
    proxy_set_header Host $http_host;
    proxy_set_header X-Real-IP $remote_addr;
    proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
    proxy_set_header X-Forwarded-Proto $scheme;
    proxy_set_header X-Forwarded-Host $http_host;
    proxy_set_header Connection "";
    include /etc/nginx/conf.d/jdy2-strip-headers.inc;
    proxy_read_timeout 600s;
    proxy_send_timeout 600s;
    proxy_request_buffering off;
}
