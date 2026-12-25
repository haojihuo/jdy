# 和平台上 /site/ 入口的安全响应头一致（只紧不松）
add_header Content-Security-Policy "default-src 'self'; img-src 'self' https: data:; media-src 'self' https:; script-src 'self' https://hm.baidu.com https://js.users.51.la; style-src 'self' 'unsafe-inline'; font-src 'self' data:; connect-src 'self' https://hm.baidu.com; frame-src 'none'; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'self'" always;
add_header X-Content-Type-Options nosniff always;
add_header Referrer-Policy strict-origin-when-cross-origin always;
add_header X-Frame-Options SAMEORIGIN always;
add_header Strict-Transport-Security "max-age=15552000" always;
