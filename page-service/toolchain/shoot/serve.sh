#!/usr/bin/env bash
# 截图单元的入口：systemd 每来一个连接拉起一次（jdy2-page-shoot@.service，以截图专用的系统用户跑），
# 标准输入输出就是那条连接。页面服务往里写一行：
#     <任务号 24 位十六进制> <页面文件编号 32 位十六进制> <运行库版本>
# 这里核对格式、核对几个目录都在，然后起一个用完即走的容器（没有网、文件系统只读、去掉全部特权）跑 shoot.mjs，
# 图和检查结果写回任务目录，最后回一行 ok / failed。
# 传进来的三样只用来拼目录名，格式不对直接拒绝；容器里看得见的只有：这一个任务的目录（可写）、
# 这一版运行库、这一个页面的编译结果、截图脚本自己的目录（都只读）。
# 环境变量由单元文件给：PG_SHOT_JOBS、PG_SHOT_RT、PG_SHOT_BUNDLES、PG_SHOT_TOOL、PG_SHOT_IMAGE、PG_SHOT_TIMEOUT。
set -u
umask 0007
say() { printf '%s\n' "$1"; }

IFS= read -r -t 5 line || { say "failed no-input"; exit 0; }
if [[ ! "$line" =~ ^([a-f0-9]{24})\ ([a-f0-9]{32})\ ([0-9][0-9A-Za-z.-]{0,31})$ ]]; then
  say "failed bad-request"; exit 0
fi
job=${BASH_REMATCH[1]}; key=${BASH_REMATCH[2]}; rt=${BASH_REMATCH[3]}
[[ "$rt" != *..* ]] || { say "failed bad-request"; exit 0; }

job_dir=$PG_SHOT_JOBS/$job
rt_dir=$PG_SHOT_RT/$rt
bundle_dir=$PG_SHOT_BUNDLES/$key
[[ -d "$job_dir" && ! -L "$job_dir" && -f "$job_dir/in.json" ]] || { say "failed no-job"; exit 0; }
[[ -f "$rt_dir/frame.html" && -f "$rt_dir/runtime.js" ]] || { say "failed no-runtime"; exit 0; }
[[ -f "$bundle_dir/page.js" ]] || { say "failed no-bundle"; exit 0; }
[[ -f "$PG_SHOT_TOOL/shoot.mjs" && -d "$PG_SHOT_TOOL/node_modules/playwright-core" ]] || { say "failed no-tool"; exit 0; }

uid=$(id -u)
export HOME=${HOME:-$(getent passwd "$uid" | cut -d: -f6)}
export XDG_RUNTIME_DIR=/run/user/$uid
export DBUS_SESSION_BUS_ADDRESS=unix:path=/run/user/$uid/bus
cd /

timeout=${PG_SHOT_TIMEOUT:-120}
name=pgshot-$job
timeout --signal=TERM --kill-after=10 "$timeout" podman run --rm --name "$name" \
  --network none --read-only --cap-drop ALL --security-opt no-new-privileges --userns keep-id \
  --cpus 1 --memory 1536m --memory-swap 1536m --pids-limit 512 \
  --tmpfs /tmp:rw,noexec,nosuid,size=768m,mode=1777 \
  -e HOME=/tmp -e PLAYWRIGHT_BROWSERS_PATH=/ms-playwright -e NODE_OPTIONS=--max-old-space-size=512 \
  -v "$job_dir":/job:rw \
  -v "$rt_dir":/rt:ro \
  -v "$bundle_dir":/bundle:ro \
  -v "$PG_SHOT_TOOL":/tool:ro \
  -w /tool \
  "$PG_SHOT_IMAGE" \
  node /tool/shoot.mjs --job /job --rt /rt --bundle /bundle --key "$key" --runtime "$rt" >&2
code=$?
if [[ $code -ne 0 ]]; then
  # 超时或者容器没起来：把可能还在的容器清掉
  podman rm -f "$name" >/dev/null 2>&1 || true
fi
# 页面服务是另一个用户、不在这个组里：文件放开成谁都能读。任务目录本身是 770（属主是页面服务的用户），
# 别的用户进不来，所以读得到的还是只有它；它是目录的属主，读完自己删。
chmod -f a+r "$job_dir/result.json" "$job_dir/shot.png" 2>/dev/null || true
if [[ -f "$job_dir/result.json" ]]; then say "ok $code"; else say "failed exit-$code"; fi
exit 0
