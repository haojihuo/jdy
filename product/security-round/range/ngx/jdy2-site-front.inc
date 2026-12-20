# jdy2 企业官网公网入口（路径模式 /site/<slug>/）。由 40-site-service.sh 生成，别手改。发布根 /opt/jdy2/site-publish。
location = /site/ { return 404; }
location ~ "^/site/([a-z0-9-]{3,32})$" { return 301 /site/$1/; }
# 页面地址（最后一段没有点）不带斜杠 → 补斜杠
location ~ "^/site/([a-z0-9-]{3,32})/((?:[A-Za-z0-9_-]+/)*[A-Za-z0-9_-]+)$" { return 301 /site/$1/$2/; }
location ~ "^/site/(?<site_slug>[a-z0-9-]{3,32})/(?<site_path>.*)$" {
        root /opt/jdy2/site-publish/_live;
        autoindex off;
        if ($site_path ~ "(^|/)\.") { return 404; }
        try_files /$site_slug/$site_path /$site_slug/$site_path/index.html @site_fallback;
        access_log /var/log/nginx/jdy2-site-public.access.log jdy2_main;
        # 页面 no-cache；_assets 带 ?v=<哈希>、_media 文件名是内容哈希，浏览器按 Last-Modified 复验即可
        add_header Cache-Control "no-cache";
        add_header Content-Security-Policy "default-src 'self'; img-src 'self' https: data:; media-src 'self' https:; script-src 'self' https://hm.baidu.com https://js.users.51.la; style-src 'self' 'unsafe-inline'; font-src 'self' data:; connect-src 'self' https://hm.baidu.com; frame-src 'none'; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'self'" always;
        add_header X-Content-Type-Options nosniff always;
        add_header Referrer-Policy strict-origin-when-cross-origin always;
        add_header X-Frame-Options SAMEORIGIN always;
        add_header Strict-Transport-Security "max-age=15552000" always;
}
location @site_fallback {
        proxy_pass http://127.0.0.1:9233/site-api/v1/fallback?slug=$site_slug&path=$site_path;
        proxy_http_version 1.1;
        proxy_set_header Host $host;
        proxy_set_header X-Real-IP $remote_addr;
        proxy_set_header X-Forwarded-For $remote_addr;
        proxy_set_header X-Forwarded-Proto $scheme;
        proxy_set_header Connection "";
        proxy_set_header X-Site-Gateway-Token "";
        proxy_set_header X-Company-Id "";
        proxy_set_header X-User-Id "";
        proxy_set_header X-Platform-Admin "";
        proxy_set_header X-Internal-Service-Token "";
        proxy_set_header Cookie "";
        proxy_set_header Authorization "";
}
# 公开接口：留言、访问统计、加载更多（站点页面用相对 /site-api/ 调）
location ^~ /site-api/ {
        proxy_pass http://127.0.0.1:9233;
        proxy_http_version 1.1;
        proxy_set_header Host $host;
        proxy_set_header X-Real-IP $remote_addr;
        proxy_set_header X-Forwarded-For $remote_addr;
        proxy_set_header X-Forwarded-Proto $scheme;
        proxy_set_header Connection "";
        proxy_set_header X-Site-Gateway-Token "";
        proxy_set_header X-Company-Id "";
        proxy_set_header X-User-Id "";
        proxy_set_header X-Platform-Admin "";
        proxy_set_header X-Internal-Service-Token "";
        proxy_set_header Cookie "";
        proxy_set_header Authorization "";
        client_max_body_size 64k;
}
# 预览（iframe；响应头 CSP sandbox 由 site-service 自己发）
location ^~ /site-preview/ {
        proxy_pass http://127.0.0.1:9233;
        proxy_http_version 1.1;
        proxy_set_header Host $host;
        proxy_set_header X-Real-IP $remote_addr;
        proxy_set_header X-Forwarded-For $remote_addr;
        proxy_set_header X-Forwarded-Proto $scheme;
        proxy_set_header Connection "";
        proxy_set_header X-Site-Gateway-Token "";
        proxy_set_header X-Company-Id "";
        proxy_set_header X-User-Id "";
        proxy_set_header X-Platform-Admin "";
        proxy_set_header X-Internal-Service-Token "";
        proxy_set_header Cookie "";
        proxy_set_header Authorization "";
        client_max_body_size 1k;
        add_header X-Jdy2-None "";
}
# 编辑器里看素材缩略图（文件名是内容哈希，不可猜）
location ~ "^/site-media/([0-9]{1,18})/media/([a-f0-9]{32}(?:-[0-9]{2,4})?\.(?:jpg|png|webp|gif|pdf|doc|docx|xls|xlsx))$" {
        alias /opt/jdy2/site-publish/$1/media/$2;
        expires 30d;
        add_header Content-Security-Policy "default-src 'none'; sandbox" always;
        add_header X-Content-Type-Options nosniff always;
}
