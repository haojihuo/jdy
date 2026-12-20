# jdy2-market：应用市场内部口不对公网开放（由 /opt/jdy2/bin/27-market-installer.sh 生成，别手改）。
# 被 jdy2-front.conf（5174）和 jdy2-domain.conf（域名）各 include 一次。前缀比 /qr/、/crontab/ 长，按最长前缀优先命中。
location ^~ /qr/internal/ { return 404; }
location ^~ /crontab/web/jdy2_market { return 404; }
