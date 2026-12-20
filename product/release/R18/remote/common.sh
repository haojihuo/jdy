# 在服务器上被其他脚本 source。发布包已解开在 /root/r18/x。
set -euo pipefail; export LC_ALL=C.UTF-8
B=${R18_B:-/root/r18}; J=${R18_J:-/opt/jdy2}; CR=${R18_CRON:-/etc/cron.d}; X=$B/x   # 两个变量只给隔离演练用
[[ -f "$X/sums" && -d "$J" ]] || { echo "没有发布包或目录不对"; exit 1; }
(cd "$X" && md5sum -c --quiet sums) || { echo "发布包校验不过"; exit 1; }
ME=$(hostname -I | tr ' ' '\n' | grep -m1 '^172\.16\.0\.' || hostname)
WORKER=0; if ! grep -q '^JDY2_ROLES=' $J/jdy2.conf || grep -qE '^JDY2_ROLES=.*worker' $J/jdy2.conf; then WORKER=1; fi
list() { grep -v '^#' "$X/list.tsv" | awk -F'\t' -v p="$1" '$1!="-" && index($2,p)==1'; }   # 动作 路径 旧指纹 新指纹 …
sum() { if [[ -f "$1" ]]; then md5sum < "$1" | cut -d' ' -f1; else echo -; fi; }
# 只在开发服分段预演时用：R18_SKIP='partner-service market-service' 表示这几个服务这次不动
skip() { local x; for x in ${R18_SKIP:-}; do [[ $1 != $x/* && $1 != $x ]] || return 0; done; return 1; }
KIT=packages/jdy-tenant-kit/   # 安装器用的是自己 vendor 里的一份拷贝，不是软链：只换 packages/ 不生效，两处要一起换
kit() { [[ $1 == $KIT* ]] && echo "installer-service/vendor/jdy2/tenant-kit/${1#$KIT}" || true; }
OWN=""; [[ $(id -u) != 0 ]] || OWN="-o root -g root"
put() { install -D $OWN -m 644 "$1" "$2.r18tmp" && mv -f "$2.r18tmp" "$2"; }   # 先写临时名再改名，运行中的请求不会读到半个文件
drop() { [[ "$1" == "$J"/?*/?* && "$1" != *..* ]] || { echo "不该删 $1"; exit 1; }; mkdir -p "$B/删掉的"; [[ ! -f "$1" ]] || mv -f "$1" "$B/删掉的/$(echo "$1" | tr / _)"; }   # 删除一律是挪走
aside() { [[ "$1" == "$B"/?* || "$1" == "$J"/*/dist.* ]] || { echo "不该挪 $1"; exit 1; }; mkdir -p "$B/旧"; [[ ! -e "$1" ]] || mv "$1" "$B/旧/$(basename "$1")-$(date +%s%N)"; }
SAMESTAFF=packages/jdy-ops-client/src/SameStaff.php   # 第二批才换（见 migrate.sh、service.sh）
