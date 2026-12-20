# jdy2 帧印（视频模板编辑器 / 出片 API / 签名下载）的公网入口。由 /opt/jdy2/bin/35-jianji.sh 生成，别手改。
# 前缀 /zhenyin/ 剥掉后转给本机帧印（它的页面、接口都按根路径写，前缀由 PUBLIC_BASE_URL 告诉它）。
# 帧印自己有 API Key 鉴权、编辑链接（一次性令牌换 HttpOnly 会话）、签名下载、按租户 / IP 限流和安全响应头（CSP frame-ancestors 'none'）。
location = /zhenyin { return 301 /zhenyin/; }
location ^~ /zhenyin/ {
    proxy_pass http://127.0.0.1:9240/;
    proxy_http_version 1.1;
    proxy_set_header Host $http_host;
    proxy_set_header X-Real-IP $remote_addr;
    proxy_set_header X-Forwarded-For $remote_addr;
    proxy_set_header X-Forwarded-Proto $scheme;
    proxy_set_header X-Forwarded-Host $http_host;
    proxy_set_header Connection "";
    # 网关 / 服务间身份头不往帧印带
    proxy_set_header X-Partner-Gateway-Token "";
    proxy_set_header X-Partner-Internal-Token "";
    proxy_set_header X-Service-Name "";
    proxy_set_header X-User-Id "";
    proxy_set_header X-Company-Id "";
    proxy_set_header X-Platform-Admin "";
    # 安全响应头由帧印自己发（CSP frame-ancestors 'none'、X-Frame-Options DENY、Referrer-Policy no-referrer、nosniff）；
    # 本 location 写了 add_header，server 级 jdy2-sec-headers.inc 的那几条就不再叠加（叠加会出现两条 Referrer-Policy，后者更松），只补 HSTS
    add_header Strict-Transport-Security "max-age=15552000" always;
    # 底片（视频素材）最大 500MB，编辑器里直接上传
    client_max_body_size 520m;
    proxy_request_buffering off;
    proxy_buffering off;
    proxy_read_timeout 900s;
    proxy_send_timeout 900s;
}
