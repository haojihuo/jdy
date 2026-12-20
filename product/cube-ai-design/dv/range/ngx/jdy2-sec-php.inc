# jdy2 各 Laravel 站点的 server 级安全配置。由 04-fpm-nginx.sh / hotfix-audit-2026-12.sh 生成，别手改。
# 必须写在站点的 `location ~ \.php$` 之前（正则 location 按出现顺序匹配）。
#
# 上传的文件（public/storage → storage/app/public）只当静态文件出，永远不交给 php-fpm：
# 原先这里没有拦截，上传一个 .php 再访问 /storage/<路径> 就能在服务器上执行。
# ^~ 前缀命中后不再看外面的正则 location，所以 `\.php$` 轮不到它。
location ^~ /storage/ {
    try_files $uri =404;
    # 默认一律按「下载」出，不让浏览器当网页渲染（上传的 .html / .svg 会在主站同源里执行脚本）
    types { }
    default_type application/octet-stream;
    add_header X-Content-Type-Options nosniff always;
    add_header Content-Disposition attachment always;
    # 合同附件、付款凭证不能用永久地址公开访问（上游 docker 配置里有这条，这边的模板原先漏了）
    location ~ "^/storage/[0-9]+/company-contract(-voucher)?/" { return 403; }
    # 位图、PDF、音视频按原类型出，页面里才能直接显示 / 预览 / 播放（这几类浏览器不会当脚本执行；svg 不在内，它能带脚本）
    location ~* \.(gif|jpe?g|png|bmp|webp|pdf|mp4|webm|mp3|m4a|wav|ogg)$ {
        types { image/gif gif; image/jpeg jpg jpeg; image/png png; image/bmp bmp; image/webp webp; application/pdf pdf;
                video/mp4 mp4; video/webm webm; audio/mpeg mp3; audio/mp4 m4a; audio/wav wav; audio/ogg ogg; }
        add_header X-Content-Type-Options nosniff always;
    }
}
# Laravel 只有 public/index.php 一个入口，别的 .php 一律不执行
location ~ ^/(?!index\.php$).*\.php(/|$) { return 404; }
