# jdy2 自定义页面：页面文件和沙箱运行库的地址（/pg/），带内容安全策略头。只有静态文件，不进 PHP。
# 被 jdy2-front.conf（5174）和 jdy2-domain.conf（域名）各 include 一次。
# 由 /opt/jdy2/bin/22-page-service.sh 生成，别手改；重跑 04-fpm-nginx.sh 以后要再跑一遍 22（include 那一行会被冲掉）。
location ^~ /pg/ {
    access_log /var/log/nginx/jdy2-page-static.access.log jdy2_main;

    # 转发页
    location ~ "^/pg/rt/([0-9][0-9A-Za-z.-]{0,31})/shell\.html$" {
        alias /opt/jdy2/page-service/toolchain/dist/pg/rt/$1/shell.html;
        default_type text/html;
        charset utf-8;
        add_header Content-Security-Policy "default-src 'none'; script-src $scheme://$http_host/pg/rt/; style-src 'unsafe-inline'; frame-src $scheme://$http_host/pg/rt/; base-uri 'none'; form-action 'none'; frame-ancestors $scheme://$http_host" always;
        add_header X-Content-Type-Options nosniff always;
        add_header Referrer-Policy no-referrer always;
        add_header Cache-Control "no-cache" always;
    }
    # 跑页面的那一层
    location ~ "^/pg/rt/([0-9][0-9A-Za-z.-]{0,31})/frame\.html$" {
        alias /opt/jdy2/page-service/toolchain/dist/pg/rt/$1/frame.html;
        default_type text/html;
        charset utf-8;
        add_header Content-Security-Policy "default-src 'none'; script-src $scheme://$http_host/pg/rt/ $scheme://$http_host/pg/b/; style-src $scheme://$http_host/pg/rt/ $scheme://$http_host/pg/b/ 'unsafe-inline'; img-src $scheme://$http_host/storage/ data: blob:; font-src data:; connect-src 'none'; frame-src 'none'; child-src 'none'; worker-src 'none'; media-src 'none'; object-src 'none'; manifest-src 'none'; base-uri 'none'; form-action 'none'; webrtc 'block'" always;
        add_header X-DNS-Prefetch-Control off always;
        add_header Permissions-Policy "camera=(), microphone=(), geolocation=(), payment=(), usb=(), clipboard-read=(), display-capture=()" always;
        add_header X-Content-Type-Options nosniff always;
        add_header Referrer-Policy no-referrer always;
        add_header Cache-Control "no-cache" always;
    }
    # 运行库（地址里带版本和内容摘要，内容变了地址就变，可以长期缓存）
    location ~ "^/pg/rt/([0-9][0-9A-Za-z.-]{0,31})/(runtime\.js|runtime\.css|shell\.js)$" {
        alias /opt/jdy2/page-service/toolchain/dist/pg/rt/$1/$2;
        charset utf-8;
        gzip on;
        gzip_types application/javascript text/css;
        add_header X-Content-Type-Options nosniff always;
        add_header Referrer-Policy no-referrer always;
        add_header Cache-Control "public, max-age=31536000, immutable" always;
    }
    # 页面编译出来的文件（编号是随机的，一个编号的内容不会变）
    location ~ "^/pg/b/([a-f0-9]{32})/(page\.js|page\.css)$" {
        alias /opt/jdy2/page-service/storage/app/bundles/$1/$2;
        charset utf-8;
        gzip on;
        gzip_types application/javascript text/css;
        add_header X-Content-Type-Options nosniff always;
        add_header Referrer-Policy no-referrer always;
        add_header Cache-Control "public, max-age=31536000, immutable" always;
    }
    return 404;
}
