# 由 43-sitebox-push.sh 生成，别手改
if ($request_method != POST) { return 444; }
proxy_pass @UPSTREAM@;
proxy_http_version 1.1;
proxy_pass_request_headers off;
proxy_set_header Host $server_addr;
proxy_set_header Connection "";
proxy_set_header Content-Type $content_type;
proxy_set_header Content-Length $content_length;
proxy_set_header Accept $http_accept;
proxy_set_header User-Agent sitebox-relay;
proxy_set_header X-Real-IP $remote_addr;
proxy_set_header X-Forwarded-For $remote_addr;
proxy_set_header X-Site-Origin-Version $http_x_site_origin_version;
proxy_set_header X-Site-Origin-Site $http_x_site_origin_site;
proxy_set_header X-Site-Origin-Host $http_x_site_origin_host;
proxy_set_header X-Site-Origin-Ip $http_x_site_origin_ip;
proxy_set_header X-Site-Origin-Ts $http_x_site_origin_ts;
proxy_set_header X-Site-Origin-Nonce $http_x_site_origin_nonce;
proxy_set_header X-Site-Origin-Sign $http_x_site_origin_sign;
proxy_connect_timeout 3s;
proxy_read_timeout 35s;
