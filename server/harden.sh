#!/usr/bin/env bash
# harden：jdy2 范围内的文件权限收紧（幂等，可反复跑；update.sh、14-crontab.sh 末尾都会调）。只碰 /opt/jdy2/**。
#   harden.sh           收紧
#   harden.sh --check   只检查、不改，有问题时退出码 1（health.sh 用）
#
#   · 各服务的 .env：640 root:nginx（php-fpm 以 nginx 跑，读得到；jdy2cron / jdy2-qr / mosquitto 等其它用户读不到库口令和内部口令）。
#   · Laravel 的 storage/ 与 bootstrap/cache：属组 nginx、组可写、目录 setgid、去掉 other 位（里面有缓存的 openid / 微信 access_token / 会话；
#     bootstrap/cache 里的 PHP 文件 root 跑 artisan 时会加载，other 可写等于让任何本机用户以 root 执行代码）。
#   · /opt/jdy2/bin：root:root 755，脚本 755。root 的 cron 每分钟执行这里的脚本，原先目录是 777——任何本机用户换掉脚本就拿到 root。
#   · /opt/jdy2/run：root:root 755。里面有 root 的 cron 用的锁文件，目录归运行用户时可以被换成软链，让 root 去截断任意文件。
#     非 root 的 worker 需要的锁文件在这里预先建好（见 lib.sh 的 ensure_run_lock）。
#   · 代码目录（newcube、vueweb、overlay、lib.sh 里 OWN_SERVICES 列的自研服务，含 billing-service）：属主 root，去掉 other 的写权限。原先是 777 / 文件 666，
#     任何本机用户都能改代码、换前端产物。运行时确实要写的地方（storage、bootstrap/cache）按上一条处理。
#   · 备份目录：700，里面是全部企业的库。
#   · 写死系统（hardsys）不在这里管：它的目录、console/.env 的属主和权限由 10-hardsys.sh 负责。
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
[[ "$(id -u)" == 0 ]] || die "要 root"
CHECK=0; [[ "${1:-}" == "--check" ]] && CHECK=1

# ---- 只检查 -------------------------------------------------------------------------------------
check_only() {
  local bad=0 p m
  note() { warn "   $*"; bad=1; }
  for p in "$JDY2_BIN" "$JDY2_ROOT/run"; do
    [[ -d "$p" ]] || continue
    m=$(stat -c '%U:%G %a' "$p")
    [[ "$m" == "root:root 755" ]] || note "$p 应为 root:root 755，现在是 $m"
  done
  [[ -z "$(find "$JDY2_BIN" -maxdepth 1 -type f \( ! -user root -o -perm /022 \) -print -quit 2>/dev/null)" ]] || note "$JDY2_BIN 里有不属于 root 或者别人可写的文件"
  for p in "$JDY2_BE" "$JDY2_FE" "$JDY2_ROOT/overlay" "${OWN_SERVICES[@]/#/$JDY2_ROOT/}"; do
    [[ -d "$p" ]] || continue
    [[ -z "$(find "$p" -maxdepth 0 -perm /002)" ]] || note "$p 对所有用户可写"
  done
  for p in "$JDY2_BAK" "$JDY2_ROOT/backup-daily"; do
    [[ -d "$p" ]] || continue
    [[ -z "$(find "$p" -maxdepth 0 -perm /077)" ]] || note "$p 不是 700（里面是全部企业的库备份）"
  done
  p=$(find "$JDY2_ROOT" -maxdepth 4 \( -name '.env' -o -name '*.env' -o -name 'db.php' -o -name 'jdy2.conf' -o -name '.env.secrets' -o -name 'mysql-root.cnf' \) -perm /o+r \
      -not -path '*/node_modules/*' -not -path '*/.git/*' -not -path '*/vendor/*' -not -name '.env.example' -not -name '*.example' -not -path "$JDY2_FE/.env" 2>/dev/null | head -5 || true)
  [[ -z "$p" ]] || note "密钥文件对所有用户可读：$(echo "$p" | tr '\n' ' ')"
  # jdy2-promo: J1 —— 帧印数据目录（上传素材、成片）不对别人开放
  if [[ -d "$JDY2_ROOT/jianji-data/data" ]]; then
    [[ -z "$(find "$JDY2_ROOT/jianji-data/data" -maxdepth 0 -perm /007)" ]] || note "$JDY2_ROOT/jianji-data/data 对其他用户开放（应 750 jdy2-zhenyin）"
  fi
  # jdy2-multihost: 多机里防火墙该是开着的（单机不看，和原来一样）
  if ! is_single_host && [[ -f "$JDY2_BIN/firewall.sh" ]]; then
    bash "$JDY2_BIN/firewall.sh" --status >/dev/null 2>&1 || note "防火墙没启用（多机里每台都该开）：bash $JDY2_BIN/firewall.sh"
  fi
  if (( bad )); then return 1; fi
  log "权限检查：bin / run / 代码目录 / 备份 / 密钥文件都正常"
}
if (( CHECK )); then check_only; exit $?; fi

fix() {   # fix <mode> <owner:group> <file...>
  local mode="$1" og="$2"; shift 2
  local f
  for f in "$@"; do
    [[ -e "$f" ]] || continue
    guard_path "$f"
    chown "$og" "$f"; chmod "$mode" "$f"
  done
}

# 代码目录：去掉 other 的写权限。storage、bootstrap/cache（另行处理）、node_modules、.git 不进去。
# 运行用户（php-fpm）自己建的文件属主是它自己，去掉 other 位不影响它继续读写；
# 但它在 root 的 777 目录里建过文件的地方（说明运行时确实要往那写），目录的 other 位一去它就建不了新文件了——
# 这些目录改成「属组 = 运行组、组可写、setgid」，并打印出来给人看一眼。
tighten_tree() {   # <dir>
  local d="$1" parents n
  [[ -d "$d" ]] || return 0
  guard_path "$d"
  parents=$(find "$d" -xdev \( -name node_modules -o -name .git -o -path '*/storage' -o -path '*/bootstrap/cache' \) -prune -o \
              -user "$RUN_USER" -printf '%h\n' 2>/dev/null | sort -u || true)
  n=$(find "$d" -xdev \( -name node_modules -o -name .git -o -path '*/storage' -o -path '*/bootstrap/cache' \) -prune -o \
        -perm /002 ! -type l -print 2>/dev/null | wc -l)
  find "$d" -xdev \( -name node_modules -o -name .git -o -path '*/storage' -o -path '*/bootstrap/cache' \) -prune -o \
        -perm /002 ! -type l -exec chmod o-w {} + 2>/dev/null || true
  chown root:root "$d"; chmod u+rwx,go-w "$d"
  if [[ -n "$parents" ]]; then
    while IFS= read -r p; do
      [[ -d "$p" && "$(stat -c %U "$p")" == root ]] || continue
      chgrp "$RUN_GROUP" "$p"; chmod g+rwxs "$p"
      echo "   保留组可写（运行用户在这里建过文件）：$p"
    done <<<"$parents"
  fi
  echo "   $d：去掉 other 写权限 $n 项"
}

log "1) .env / 密钥文件"
n=0
for f in "$JDY2_BE/backend/.env" "$JDY2_BE"/services/*/.env "${OWN_SERVICES[@]/#/$JDY2_ROOT/}"; do
  [[ "$f" == *.env ]] || f="$f/.env"
  [[ -f "$f" ]] || continue
  fix 640 "root:$RUN_GROUP" "$f"; n=$((n+1))
done
log "   $n 个服务的 .env → 640 root:$RUN_GROUP"
fix 640 "root:$RUN_GROUP" "$JDY2_ROOT/crontab/configs/db.php" "$JDY2_ROOT/crontab/mqtt/config.php"
[[ -f "$JDY2_ROOT/qrstudio/conf/qrstudio.env" ]] && fix 640 "root:jdy2-qr" "$JDY2_ROOT/qrstudio/conf/qrstudio.env" "$JDY2_ROOT/qrstudio/conf/application-local.yml"
fix 600 root:root "$JDY2_CONF" "$JDY2_GIT_CRED" "$JDY2_MYSQL_ROOT_CNF" "$JDY2_FE/.env.local"   # .env.local 只有前端地址（MQTT 账号口令不再写入），构建以 root 跑，600 即可
fix 600 root:root "$JDY2_ROOT/rclone.conf" "$JDY2_INNER_KEY"   # jdy2-multihost: 异地备份的凭据、内网证书的私钥（有才改）
for f in "$JDY2_ROOT"/jdy2.conf.bak-*; do [[ -f "$f" ]] && fix 600 root:root "$f"; done
[[ -d "$JDY2_ROOT/ssl" ]] && chmod 700 "$JDY2_ROOT/ssl"

log "2) storage / bootstrap/cache：属组 $RUN_GROUP、g+rwX、目录 setgid、去掉 other 位"
for d in "$JDY2_BE/backend" "$JDY2_BE"/services/*/ "${OWN_SERVICES[@]/#/$JDY2_ROOT/}"; do
  d=${d%/}
  [[ -d "$d/storage" || -d "$d/bootstrap/cache" ]] || continue
  fix_runtime_perms "$d"
done

log "3) 脚本目录 $JDY2_BIN：root:root 755"
if [[ -d "$JDY2_BIN" ]]; then
  chown root:root "$JDY2_BIN"; chmod 755 "$JDY2_BIN"
  find "$JDY2_BIN" -xdev ! -type l -exec chown root:root {} +
  find "$JDY2_BIN" -xdev -type d -exec chmod 755 {} +
  find "$JDY2_BIN" -xdev -type f -name '*.sh' -exec chmod 755 {} +
  find "$JDY2_BIN" -xdev -type f ! -name '*.sh' -exec chmod go-w {} +
fi

log "4) 锁文件目录 $JDY2_ROOT/run：root:root 755，worker 的锁文件预先建好"
if [[ -d "$JDY2_ROOT/run" ]]; then
  chown root:root "$JDY2_ROOT/run"; chmod 755 "$JDY2_ROOT/run"
  # 目录归过运行用户：里面要是有软链，一律删掉（正常只有空的锁文件和一次性的输出文件）
  find "$JDY2_ROOT/run" -maxdepth 1 -type l -print -delete | sed 's/^/   删除软链：/' || true
fi
# 已经装了的 worker 才建它的锁（看对应的 cron 文件在不在）；个数取上限，多建几个空文件无妨
if [[ -f /etc/cron.d/jdy2-ai-worker ]]; then ensure_run_lock ai-worker.lock; for i in 1 2 3 4; do ensure_run_lock "ai-worker-$i.lock"; done; fi
if [[ -f /etc/cron.d/jdy2-ai-tool-worker ]]; then for i in 1 2 3 4 5 6 7 8; do ensure_run_lock "ai-tool-worker-$i.lock"; done; fi
if [[ -f /etc/cron.d/jdy2-docgen-worker ]]; then for i in 1 2 3 4; do ensure_run_lock "docgen-worker-$i.lock"; done; fi
if [[ -f /etc/cron.d/jdy2-df-schedule ]]; then ensure_run_lock df-schedule.lock; fi
if [[ -f /etc/cron.d/jdy2-maintenance ]]; then ensure_run_lock retry-provision.lock; fi
if [[ -f /etc/cron.d/jdy2-billing ]]; then for t in settle lifecycle reconcile pay-timeout pay-sync; do ensure_run_lock "billing-$t.lock"; done; fi
if [[ -f /etc/cron.d/jdy2-partner ]]; then ensure_run_lock partner-schedule.lock; fi
if [[ -f /etc/cron.d/jdy2-installer ]]; then ensure_run_lock installer-work.lock; fi
# jdy2-market: MD —— 应用市场（26 / 27）的定时任务锁
if [[ -f /etc/cron.d/jdy2-market ]]; then for t in schedule billing-outbox billing-settlement; do ensure_run_lock "market-$t.lock"; done; fi
if [[ -f /etc/cron.d/jdy2-market-installer ]]; then for t in events lane-market lane-review; do ensure_run_lock "market-installer-$t.lock"; done; fi
# jdy2-admin: FD3 —— 日志中心（31：log-service schedule:run、网关 jdy2:log-flush）、客户中心（32：schedule:run）的定时任务锁
if [[ -f /etc/cron.d/jdy2-log ]]; then for t in schedule flush; do ensure_run_lock "log-$t.lock"; done; fi
if [[ -f /etc/cron.d/jdy2-custops ]]; then ensure_run_lock custops-schedule.lock; fi
# jdy2-admin: FD4 —— 第二波：ai / page / survey 审计投递（08 / 22 / 11 的 jdy-log:flush）锁
for t in ai page survey; do if [[ -f "/etc/cron.d/jdy2-$t-log-flush" ]]; then ensure_run_lock "$t-log-flush.lock"; fi; done
# jdy2-admin: FD5 —— 第三波：ops-service（36）schedule:run 锁；员工映射目录 run/ops（ops-service 以运行用户重写 staff-map.json，各服务只读）
if [[ -f /etc/cron.d/jdy2-ops ]]; then ensure_run_lock ops-schedule.lock; fi
if [[ -d "$JDY2_ROOT/run/ops" && ! -L "$JDY2_ROOT/run/ops" ]]; then
  chown "$RUN_USER:$RUN_GROUP" "$JDY2_ROOT/run/ops"; chmod 755 "$JDY2_ROOT/run/ops"
  find "$JDY2_ROOT/run/ops" -maxdepth 1 -type l -print -delete | sed 's/^/   删除软链：/' || true
  # 映射文件由运行用户改权限（root 的 chmod 会跟随软链，目录归运行用户时不能由 root 动里面的文件）
  [[ -f "$JDY2_ROOT/run/ops/staff-map.json" && ! -L "$JDY2_ROOT/run/ops/staff-map.json" ]] && sudo -u "$RUN_USER" chmod 644 "$JDY2_ROOT/run/ops/staff-map.json" 2>/dev/null || true
fi
# 写死系统的 worker 锁已经挪到它自己的 storage 目录（10-hardsys.sh），这里不用管
# 上面没列到、但目录里已经有的锁文件保持原属主（flock 打开已有文件不需要目录写权限）

log "5) 代码目录：属主 root，去掉 other 写权限"
for d in "$JDY2_BE" "$JDY2_FE" "$JDY2_ROOT/overlay" "${OWN_SERVICES[@]/#/$JDY2_ROOT/}" "$JDY2_ROOT/packages"; do
  tighten_tree "$d"
done
# 沙箱授权助手（25）：它经 sudo 以 root 跑，脚本本身和 sudoers 片段必须只有 root 能改
if [[ -f "$JDY2_BIN/jdy2-sandbox-grant" ]]; then
  chown root:root "$JDY2_BIN/jdy2-sandbox-grant"; chmod 755 "$JDY2_BIN/jdy2-sandbox-grant"
  [[ "$(stat -c '%U' "$JDY2_BIN")" == root ]] && ! find "$JDY2_BIN" -maxdepth 0 -perm /022 | grep . >/dev/null || warn "   $JDY2_BIN 不是 root 独占可写：sudo 放行的授权助手可能被换掉，先修目录权限"
fi
if [[ -f /etc/sudoers.d/jdy2-installer ]]; then
  chown root:root /etc/sudoers.d/jdy2-installer; chmod 440 /etc/sudoers.d/jdy2-installer
  visudo -c >/dev/null 2>&1 || warn "   sudoers 整体校验失败：看 /etc/sudoers.d/jdy2-installer"
fi

# jdy2-market: MD —— 发布签名私钥、托管包加密密钥（27 生成）：目录 root:nginx 750，私钥 nginx 600（installer 以 nginx 读），公钥 644；
# installer 的包仓库 / 导出 / 快照目录 nginx 700（客户企业结构和导出数据）
if [[ -d "$JDY2_ROOT/keys/market" ]]; then
  guard_path "$JDY2_ROOT/keys/market"
  chown root:"$RUN_GROUP" "$JDY2_ROOT/keys" "$JDY2_ROOT/keys/market" 2>/dev/null || true
  chmod 750 "$JDY2_ROOT/keys/market"
  find "$JDY2_ROOT/keys/market" -maxdepth 1 -type f -name '*.key' -exec chown "$RUN_USER:$RUN_GROUP" {} + -exec chmod 600 {} +
  find "$JDY2_ROOT/keys/market" -maxdepth 1 -type f -name '*.pub' -exec chmod 644 {} +
fi
for d in packages market-exports market-snapshots; do
  if [[ -d "$JDY2_ROOT/installer-service/storage/app/$d" ]]; then chmod 700 "$JDY2_ROOT/installer-service/storage/app/$d"; fi
done

# jdy2-admin: FD3 —— 网关审计 spool（W1 Jdy2AuditTap，登录日志 / 审计先落这里再投 log-service）：0750 nginx，别人看不到
if [[ -d "$JDY2_BE/backend/storage/app/jdy2-log-spool" ]]; then
  guard_path "$JDY2_BE/backend/storage/app/jdy2-log-spool"
  chown "$RUN_USER:$RUN_GROUP" "$JDY2_BE/backend/storage/app/jdy2-log-spool"; chmod 750 "$JDY2_BE/backend/storage/app/jdy2-log-spool"
  find "$JDY2_BE/backend/storage/app/jdy2-log-spool" -maxdepth 1 -type f -name '*.jsonl' -exec chmod o-rwx {} + 2>/dev/null || true
fi
# jdy2-admin: FD4 —— 网关日志导出（X2，24 小时临时 CSV）0750 nginx；root 系统日志摘要器（X1 34）只有 root 能读写执行
if [[ -d "$JDY2_BE/backend/storage/app/jdy2-log-export" ]]; then
  guard_path "$JDY2_BE/backend/storage/app/jdy2-log-export"
  chown "$RUN_USER:$RUN_GROUP" "$JDY2_BE/backend/storage/app/jdy2-log-export"; chmod 750 "$JDY2_BE/backend/storage/app/jdy2-log-export"
  find "$JDY2_BE/backend/storage/app/jdy2-log-export" -maxdepth 1 -type f -exec chmod o-rwx {} + 2>/dev/null || true
fi
if [[ -f "$JDY2_BIN/log-digest.php" && ! -L "$JDY2_BIN/log-digest.php" ]]; then chown root:root "$JDY2_BIN/log-digest.php"; chmod 700 "$JDY2_BIN/log-digest.php"; fi
# jdy2-admin: FD5 —— 第三波 Y5：日志哈希链库外锚点 / 链节归档（log-service 以运行用户写）nginx 750、文件去掉 other；
# 配置变更执行器（root，37）：备份目录 / 执行日志目录 root 700，cron 文件 root 644
# 只动顶层目录（上级 /opt/jdy2 归 root，不会被换成软链）；里面归运行用户，root 不跟进去改属主 / 权限（防软链）——顶层 750 已挡住其他人
if [[ -d "$JDY2_ROOT/log-chain" && ! -L "$JDY2_ROOT/log-chain" ]]; then
  guard_path "$JDY2_ROOT/log-chain"
  chown "$RUN_USER:$RUN_GROUP" "$JDY2_ROOT/log-chain"; chmod 750 "$JDY2_ROOT/log-chain"
fi
for d in "$JDY2_BAK/config-changes" "$JDY2_LOG/config-executor"; do
  [[ -d "$d" && ! -L "$d" ]] && { chown root:root "$d"; chmod 700 "$d"; find "$d" -maxdepth 1 -type f -exec chmod 600 {} + 2>/dev/null || true; }
done
[[ -f /etc/cron.d/jdy2-config-executor ]] && { chown root:root /etc/cron.d/jdy2-config-executor; chmod 644 /etc/cron.d/jdy2-config-executor; }

# jdy2-promo: J1 —— 帧印（35-jianji.sh）：数据目录（上传素材、成片）只给运行用户 jdy2-zhenyin，750；字体目录 root 755
if [[ -d "$JDY2_ROOT/jianji-data/data" ]] && id jdy2-zhenyin >/dev/null 2>&1; then
  guard_path "$JDY2_ROOT/jianji-data"
  chown root:root "$JDY2_ROOT/jianji-data"; chmod 755 "$JDY2_ROOT/jianji-data"
  chown jdy2-zhenyin:jdy2-zhenyin "$JDY2_ROOT/jianji-data/data"; chmod 750 "$JDY2_ROOT/jianji-data/data"
  find "$JDY2_ROOT/jianji-data/data" -xdev ! -type l -perm /007 -exec chmod o-rwx {} + 2>/dev/null || true
  [[ -d "$JDY2_ROOT/jianji-data/fonts" ]] && { chown -R root:root "$JDY2_ROOT/jianji-data/fonts"; chmod -R go-w "$JDY2_ROOT/jianji-data/fonts"; }
fi

log "6) 备份目录：700"
for d in "$JDY2_BAK" "$JDY2_ROOT/backup-daily"; do
  [[ -d "$d" ]] || continue
  guard_path "$d"
  chown root:root "$d"; chmod 700 "$d"
  # 上线脚本自己的备份（hotfix-audit-*，目录本身是 700）不进去：里面是要原样还原的文件副本
  find "$d" -xdev -name 'hotfix-audit-*' -prune -o ! -type l -perm /077 -exec chmod go-rwx {} + 2>/dev/null || true
done

# jdy2-multihost: 防火墙（多机默认开；单机要 jdy2.conf 写 JDY2_FIREWALL=1 才动，见 firewall.sh）
if ! is_single_host || [[ "$(_mh_conf JDY2_FIREWALL)" == 1 ]]; then
  log "7) 防火墙"
  if [[ "${JDY2_HARDEN_SKIP_FIREWALL:-0}" == 1 ]]; then
    log "   JDY2_HARDEN_SKIP_FIREWALL=1：这次不动防火墙"
  else
    bash "$(dirname "${BASH_SOURCE[0]}")/firewall.sh" || warn "防火墙没有启用（原因见上）：这台现在只靠各服务的监听地址挡着"
  fi
fi
# jdy2-multihost: 不放代码的机器（数据库机、入口机、卫星机）没有 php-fpm 和网关，下面那行自检不适用
if ! code_host; then
  check_only || warn "复查仍有问题（见上）"
  echo JDY2_HARDEN_DONE
  exit 0
fi

# 复查
check_only || warn "复查仍有问题（见上）"
log "php-fpm 仍能读网关 .env：$(sudo -u "$RUN_USER" test -r "$JDY2_BE/backend/.env" && echo yes || echo NO!)   仍能写网关 storage：$(sudo -u "$RUN_USER" test -w "$JDY2_BE/backend/storage/logs" && echo yes || echo NO!)   jdy2cron 读不到：$(id jdy2cron >/dev/null 2>&1 && { sudo -u jdy2cron test -r "$JDY2_BE/backend/.env" && echo 'CAN READ!' || echo ok; } || echo n/a)"
for p in "$JDY2_ROOT"/dl "$JDY2_ROOT"/vueweb-dist-* "$JDY2_FE/dist.prev" "$JDY2_FE/dist.bad"; do
  [[ -e "$p" ]] && warn "遗留物（确认没用后手工删）：$p"
done
echo JDY2_HARDEN_DONE
