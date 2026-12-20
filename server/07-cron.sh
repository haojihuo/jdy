#!/usr/bin/env bash
# 07：定时任务。幂等。
#   测试环境（JDY2_ENV=test）：每天 0:00（北京时间）自动跟上游更新；update.sh 的登录探测用 06-account.sh 写进 jdy2.conf 的测试账号
#     （本脚本不再往 jdy2.conf 写任何账号口令——原先写的是脚本里的固定值，那个账号还是平台企业的超管）。
#   正式环境（JDY2_ENV=production）：没有测试账号；
#     自动跟上游更新默认不装（上游 master 一有提交当晚就上线，正式环境不合适），要装在 jdy2.conf 写 JDY2_AUTO_UPDATE=1 再跑本脚本；
#     不装时由人在合适的时候手工跑 /opt/jdy2/bin/update.sh。
#   两种环境都装每晚备份（backup.sh --install）：测试环境同样有真实企业的数据，原先只有正式环境装。
#   所有 cron 文件都显式写 CRON_TZ=Asia/Shanghai（服务器系统时区是美东，不写就按美东的钟点触发）。
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
# jdy2-multihost: 数据库机、入口机不放代码，没有下面这些任务，只装每晚备份
if ! code_host; then
  log "这台不放应用代码（角色 $JDY2_ROLES）：只装每晚备份"
  bash "$(dirname "${BASH_SOURCE[0]}")/backup.sh" --install
  exit 0
fi
load_conf
[[ "$(id -u)" == 0 ]] || die "要 root"

AUTO=1
if ! is_single_host; then
  # jdy2-multihost: 多机里各台机器要按顺序一起更新（库 → 任务机 / 应用机 → 入口机），由发布脚本 cluster.sh 统一做，不装每晚自动更新
  AUTO=0
  log "1) 多机布局：不装每晚自动更新（用 cluster.sh release），也不写测试账号"
elif [[ "$JDY2_ENV" == production ]]; then
  AUTO=0; [[ "${JDY2_AUTO_UPDATE:-0}" == 1 ]] && AUTO=1
  log "1) 正式环境：不写测试账号（update.sh 没有 JDY2_DEMO_MOBILE 时跳过登录探测，其余健康检查照做）"
else
  if grep -qE '^JDY2_DEMO_MOBILE=.+' "$JDY2_CONF" && grep -qE '^JDY2_DEMO_PASS=.+' "$JDY2_CONF"; then
    log "1) 测试环境：jdy2.conf 里有测试账号，update.sh 更新后会用它做登录探测"
  else
    log "1) 测试环境：jdy2.conf 里还没有测试账号（先跑 06-account.sh 建一个）；没有时 update.sh 跳过登录探测，其余健康检查照做"
  fi
fi
chmod 600 "$JDY2_CONF"

f=/etc/cron.d/jdy2-update; guard_path "$f"
if (( AUTO )); then
  log "2) $f"
  cron_filter > "$f" <<'EOF'
# jdy2 每日自动从 Gitee 拉取并更新。显式用北京时间（服务器系统时区不一定是）。
SHELL=/bin/bash
PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
CRON_TZ=Asia/Shanghai
0 0 * * * root /opt/jdy2/bin/jdy2-cronwrap.sh update -- /opt/jdy2/bin/update.sh >> /var/log/jdy2-update.log 2>&1
EOF
  chmod 644 "$f"
  touch /var/log/jdy2-update.log
  grep -v '^#' "$f"
else
  log "2) 不装自动更新（jdy2.conf 没有 JDY2_AUTO_UPDATE=1）"
  [[ -f "$f" ]] && { rm -f "$f"; log "   已删掉原有的 $f"; }
fi

# cron 以 root 执行这个目录里的脚本：目录和脚本都只能 root 写（原先目录是 777，任何本机用户都能换掉脚本拿到 root）
chown root:root "$JDY2_BIN" "$JDY2_BIN"/*.sh; chmod 755 "$JDY2_BIN" "$JDY2_BIN"/*.sh
ensure_cron_running || true
printf '   cron 服务=%s   系统时区=%s   现在北京时间=%s\n' "$(cron_service || echo 未运行)" "$(timedatectl show -p Timezone --value 2>/dev/null)" "$(TZ=Asia/Shanghai date '+%F %T')"

log "3) 每晚备份"
# jdy2-multihost: 每台机器都装每晚备份，各备各有的（库在数据库机上导，配置 / 密钥 / 上传的文件在放代码的机器上）
bash "$JDY2_BIN/backup.sh" --install
# 计费库（钱包、订单、支付回调）：backup.sh 按 jdy2_% 取全部库，billing-service 的 .env 随 lib.sh 的 OWN_SERVICES 进密钥包，
# 不用另配。这里只核对一下它真在范围内（库名不合规会被 backup.sh 跳过）。
if mysql_root -N -e "SHOW DATABASES LIKE '${DB_PREFIX}billing'" | grep -x "${DB_PREFIX}billing" >/dev/null; then
  log "   计费库 ${DB_PREFIX}billing 在每晚备份范围内；.env 在密钥包里：$(printf '%s\n' "${OWN_SERVICES[@]}" | grep -x billing-service >/dev/null && echo 是 || echo 否！)"
elif [[ -f "$JDY2_ROOT/billing-service/artisan" ]]; then
  warn "   billing-service 已放上来但还没有 ${DB_PREFIX}billing 库：先跑 23-billing-service.sh"
fi
# 合作伙伴库 / 安装器库（24 / 25）：同样按 jdy2_% 进每晚备份，.env 随 OWN_SERVICES 进密钥包。这里只核对。
# jdy2-admin: FD3 —— 日志库 / 客户中心库（31 / 32）一并核对
for _svc in partner:24-partner-service.sh installer:25-installer-service.sh log:31-log-service.sh custops:32-custops-service.sh; do
  _n=${_svc%%:*}; _s=${_svc#*:}
  if mysql_root -N -e "SHOW DATABASES LIKE '${DB_PREFIX}${_n}'" | grep -x "${DB_PREFIX}${_n}" >/dev/null; then
    log "   ${DB_PREFIX}${_n} 在每晚备份范围内；.env 在密钥包里：$(printf '%s\n' "${OWN_SERVICES[@]}" | grep -x "${_n}-service" >/dev/null && echo 是 || echo 否！)"
  elif [[ -f "$JDY2_ROOT/${_n}-service/artisan" ]]; then
    warn "   ${_n}-service 已放上来但还没有 ${DB_PREFIX}${_n} 库：先跑 $_s"
  fi
done

# jdy2-market: MD —— 应用市场库（26）同样按 jdy2_% 进每晚备份，.env 随 OWN_SERVICES 进密钥包；
# installer 的包仓库（storage/app/packages，市场发布的 .jdpkg）和发布签名 / 包加密密钥（/opt/jdy2/keys/market）不是库，这里另打一份 tar（700，留 14 份）
if mysql_root -N -e "SHOW DATABASES LIKE '${DB_PREFIX}market'" | grep -x "${DB_PREFIX}market" >/dev/null; then
  log "   ${DB_PREFIX}market 在每晚备份范围内；.env 在密钥包里：$(printf '%s\n' "${OWN_SERVICES[@]}" | grep -x market-service >/dev/null && echo 是 || echo 否！)"
elif [[ -f "$JDY2_ROOT/market-service/artisan" ]]; then
  warn "   market-service 已放上来但还没有 ${DB_PREFIX}market 库：先跑 26-market-service.sh"
fi
mkt_bk="$JDY2_BIN/market-backup.sh"; guard_path "$mkt_bk"
cat > "$mkt_bk" <<MKTEOF
#!/usr/bin/env bash
# jdy2：应用市场包仓库 + 签名 / 加密密钥的每晚备份（库在 backup.sh 里）。由 /etc/cron.d/jdy2-market-backup 拉起；由 07-cron.sh 生成，别手改。
set -euo pipefail
dst=$JDY2_BAK/market-files
install -d -m 700 "\$dst"
src=()
[[ -d $JDY2_ROOT/installer-service/storage/app/packages ]] && src+=(installer-service/storage/app/packages)
[[ -d $JDY2_ROOT/keys/market ]] && src+=(keys/market)
(( \${#src[@]} )) || exit 0
f="\$dst/market-files-\$(date +%Y%m%d).tar.gz"
( umask 077; tar -C $JDY2_ROOT -czf "\$f.tmp" "\${src[@]}" ) && mv -f "\$f.tmp" "\$f"
ls -1t "\$dst"/market-files-*.tar.gz 2>/dev/null | tail -n +15 | xargs -r rm -f
MKTEOF
chown root:root "$mkt_bk"; chmod 755 "$mkt_bk"
if [[ -d "$JDY2_ROOT/installer-service/storage/app/packages" || -d "$JDY2_ROOT/keys/market" ]]; then
  f=/etc/cron.d/jdy2-market-backup; guard_path "$f"
  printf '# jdy2 应用市场包仓库与密钥的每晚备份。由 /opt/jdy2/bin/07-cron.sh 生成，别手改。\nSHELL=/bin/bash\nPATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin\nCRON_TZ=Asia/Shanghai\n50 2 * * * root %s market-backup -- %s >> %s/market-backup.log 2>&1\n' "$JDY2_BIN/jdy2-cronwrap.sh" "$mkt_bk" "$JDY2_LOG" | cron_filter > "$f"
  chmod 644 "$f"
  log "   市场包仓库 / 密钥：每晚 02:50 打包到 $JDY2_BAK/market-files（留 14 份；不随 backup.sh 送备份机，需要异地另配）"
fi

log "4) 维护任务（审计修复带来的三条命令；overlay 叠上之后才有，没叠时这些任务只会在日志里留一行找不到命令）"
# 表单对账要按企业逐个跑，forms-service 自己不知道有哪些企业：由这个脚本从企业库取 id 循环。
# 先只出报告、不带 --apply：看几天报告、确认没有误判之后，再由人把下面生成的脚本里的 RECONCILE_APPLY 改成 1
# （或在 jdy2.conf 写 JDY2_FORMS_RECONCILE_APPLY=1 后重跑本脚本）。
runner="$JDY2_BIN/forms-reconcile.sh"; guard_path "$runner"
cat > "$runner" <<EOF
#!/usr/bin/env bash
# jdy2：表单对账（清理写到一半的单据、补状态）。由 /etc/cron.d/jdy2-maintenance 每天拉起。由 07-cron.sh 生成，别手改。
source "$JDY2_BIN/lib.sh"
RECONCILE_APPLY=${JDY2_FORMS_RECONCILE_APPLY:-0}
forms="$JDY2_BE/services/forms-service"
[[ -f "\$forms/artisan" ]] || exit 0
exec 7>/run/jdy2-forms-reconcile.lock; flock -n 7 || exit 0
args=(); (( RECONCILE_APPLY )) && args+=(--apply)
echo "===== \$(date '+%F %T') 表单对账（\$( (( RECONCILE_APPLY )) && echo 实际处理 || echo 只报告 )）"
while IFS= read -r id; do
  [[ "\$id" =~ ^[0-9]+\$ ]] || continue
  echo "--- 企业 \$id"
  (cd "\$forms" && runuser -u $RUN_USER -- /usr/bin/php artisan jdy2:forms-reconcile "\$id" "\${args[@]}" --no-interaction </dev/null) || echo "企业 \$id 对账失败"
done < <(mysql_root -N -e "SELECT id FROM \\\`${DB_PREFIX}newcube_company\\\`.companies WHERE provision_status='ready' ORDER BY id" || true)
EOF
chown root:root "$runner"; chmod 755 "$runner"
f=/etc/cron.d/jdy2-maintenance; guard_path "$f"
cron_filter > "$f" <<EOF
# jdy2 维护任务。由 /opt/jdy2/bin/07-cron.sh 生成，别手改。时间都是北京时间。
SHELL=/bin/bash
PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
CRON_TZ=Asia/Shanghai
# 清理过期的登录 token（users-service）：每天 3:10
10 3 * * * $RUN_USER $JDY2_BIN/jdy2-cronwrap.sh users-prune-tokens -d $JDY2_BE/services/users-service -- /usr/bin/php artisan jdy2:prune-tokens --no-interaction >> $JDY2_LOG/maintenance.log 2>&1
# 开通卡在半路的企业自动重试（company-service）：每 5 分钟
*/5 * * * * $RUN_USER $JDY2_BIN/jdy2-cronwrap.sh company-retry-provision -d $JDY2_BE/services/company-service -k 75 -- flock -n -E 75 $JDY2_ROOT/run/retry-provision.lock /usr/bin/php artisan jdy2:retry-provision --no-interaction >> $JDY2_LOG/maintenance.log 2>&1
# 表单对账：每天 3:40（默认只出报告）
40 3 * * * root $JDY2_BIN/jdy2-cronwrap.sh forms-reconcile -- $runner >> $JDY2_LOG/forms-reconcile.log 2>&1
# 网关委托审计落库（F 包 jdy2:delegation-audit-flush）：网关把委托会话的审计先写本地 spool，每分钟批量推给 partner-service。
# 网关没有 schedule:run，所以单独挂；委托没开时 spool 是空的，命令空跑即退出。overlay 没叠时只在日志里留一行找不到命令
* * * * * $RUN_USER $JDY2_BIN/jdy2-cronwrap.sh gateway-delegation-audit-flush -d $JDY2_BE/backend -k 75 -- flock -n -E 75 $JDY2_ROOT/run/delegation-audit-flush.lock /usr/bin/php artisan jdy2:delegation-audit-flush --no-interaction >> $JDY2_LOG/delegation-audit.log 2>&1
# 委托会话上报补发（W3 jdy2:delegation-session-flush）：users-service 报不上 partner 的会话事件进 jdy2_delegate_session_outbox，
# 每分钟按序补报（指数退避，7 天过期）。users-service 没有 schedule:run，单独挂；队列空时空跑即退出
* * * * * $RUN_USER $JDY2_BIN/jdy2-cronwrap.sh users-delegation-session-flush -d $JDY2_BE/services/users-service -k 75 -- flock -n -E 75 $JDY2_ROOT/run/delegation-session-flush.lock /usr/bin/php artisan jdy2:delegation-session-flush --no-interaction >> $JDY2_LOG/delegation-session.log 2>&1
# jdy2-promo: RP —— 服务商推广（PR2）：网关通知 partner 失败的 attach-user / bind 先写本地 spool（storage/app/jdy2-referral-spool），每分钟重投。
# 必须和 php-fpm 同一个用户（$RUN_USER）：spool 目录两边都要写，root 跑会留下 root 的分钟文件，php-fpm 之后追加不进去。网关没有 schedule:run，单独挂
* * * * * $RUN_USER $JDY2_BIN/jdy2-cronwrap.sh gateway-referral-spool-flush -d $JDY2_BE/backend -k 75 -- flock -n -E 75 $JDY2_ROOT/run/referral-spool-flush.lock /usr/bin/php artisan jdy2:referral-spool-flush --no-interaction >> $JDY2_LOG/referral-spool.log 2>&1
EOF
chmod 644 "$f"
ensure_run_lock retry-provision.lock
ensure_run_lock delegation-audit-flush.lock
ensure_run_lock delegation-session-flush.lock
ensure_run_lock referral-spool-flush.lock     # jdy2-promo: RP
touch "$JDY2_LOG/referral-spool.log"; chown "$RUN_USER:$RUN_GROUP" "$JDY2_LOG/referral-spool.log"     # jdy2-promo: RP
touch "$JDY2_LOG/maintenance.log" "$JDY2_LOG/forms-reconcile.log" "$JDY2_LOG/delegation-audit.log" "$JDY2_LOG/delegation-session.log"
chown "$RUN_USER:$RUN_GROUP" "$JDY2_LOG/maintenance.log" "$JDY2_LOG/delegation-audit.log" "$JDY2_LOG/delegation-session.log"
grep -v '^#' "$f"
log "完成"
