#!/usr/bin/bash
# 开发服务器专用：测试、构建、浏览器走查都经它跑。不以 root 跑，整个系统盘只读，只有自己的工作目录可写。
#   用法：jdy-safe-run <包名> '<命令>'        工作目录 = /srv/jdy-work/<包名>（先用 root 把代码放进去）
#   可选：JDY_MEM=12G  JDY_TIMEOUT=3600（秒）
# 注意：命令结束时，它拉起的后台进程会一起结束；要起服务再测，把两步写在同一条命令里。
# 借用系统自带的 nobody 身份，不新建账号；撤销：删掉本文件和 /srv/jdy-work 即可。
set -euo pipefail
BASE=/srv/jdy-work
[[ $# -eq 2 && "$1" =~ ^[A-Za-z0-9][A-Za-z0-9_-]{0,40}$ && -n "$2" ]] || { echo "用法：jdy-safe-run <包名> '<命令>'" >&2; exit 2; }
D="$BASE/$1"
[[ -d "$D" && ! -L "$D" && "$(/usr/bin/readlink -f "$D")" == "$D" ]] || { echo "没有工作目录 $D" >&2; exit 2; }
# 硬链接会把线上文件一起改属主，发现就拒绝（pnpm / npm 在目录内部自建的硬链接不算：链接数在目录内对得上）
bad=$(/usr/bin/find "$D" -xdev -type f -links +1 -printf '%i %n\n' | /usr/bin/awk '{c[$1]++; n[$1]=$2} END{for(i in c) if(c[i]<n[i]) b++; print b+0}')
[[ "$bad" == 0 ]] || { echo "$D 里有 $bad 个文件硬链接到目录外，请改用 cp -a 复制" >&2; exit 2; }
/usr/bin/mkdir -p "$D/.home" "$D/.tmp"
/usr/bin/chown -RPh nobody:nogroup "$D"
exec /usr/bin/systemd-run --quiet --pipe --wait --collect --uid=nobody --gid=nogroup --working-directory="$D" \
  -p ProtectSystem=strict -p ReadWritePaths="$D" -p PrivateTmp=yes -p ProtectHome=yes -p NoNewPrivileges=yes -p PrivateDevices=yes \
  -p ProtectKernelTunables=yes -p ProtectControlGroups=yes -p RestrictSUIDSGID=yes \
  -p MemoryMax="${JDY_MEM:-12G}" -p RuntimeMaxSec="${JDY_TIMEOUT:-3600}" -p CPUWeight=50 -p UMask=0027 \
  --setenv=HOME="$D/.home" --setenv=TMPDIR="$D/.tmp" --setenv=LANG=C.UTF-8 --setenv=PATH=/usr/local/bin:/usr/bin:/usr/sbin \
  /usr/bin/bash -c "$2" </dev/null
