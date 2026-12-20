#!/usr/bin/env bash
# 20：数据工厂的定时刷新 —— 每分钟跑一次 datafactory-service 的 `artisan schedule:run`。幂等，可反复跑。
#     上游的设计（services/datafactory-service/bootstrap/app.php、config/datafactory.php）：CRON_SYNC_ENABLED=false（缺省值，
#     这套实例也是）时，数据流的定时由本服务的 data-factory:run-schedules 去扫 df_flow_schedules 里到期的来执行；这条命令挂在
#     Laravel 的调度器上（每分钟一次），得有人每分钟跑 schedule:run。原先的安装脚本漏了这一条：界面上定时能设、能存，
#     到点没人跑，仪表盘的数停在最后一次手工发布数据流那一刻（2026-12-03 在 5174 上发现，16 条定时的 last_scheduled_at 全是空）。
#     不走另一条路（CRON_SYNC_ENABLED=true，把每条定时登记到消息中心的 cron 上再回调）：多一段跨服务的口令和回调地址，
#     而且要经消息中心的 Api.addfactorymessage（见 14-crontab.sh 里对它的白名单说明），没有必要。
#     只写 /opt/jdy2/** 和 /etc/cron.d/jdy2-df-schedule；不改数据工厂的代码和 .env，不碰 php-fpm / nginx，不碰现网。
#     撤掉：rm /etc/cron.d/jdy2-df-schedule
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
need_code_host   # jdy2-multihost: 只有应用机、任务机放代码（定时只在任务机跑，见 lib.sh 的 cron_filter）
[[ "$(id -u)" == 0 ]] || die "要 root"
load_conf

DF_ROOT=$JDY2_BE/services/datafactory-service
DF_DB=${DB_PREFIX}newcube_data_factory
guard_path "$DF_ROOT"; guard_db "$DF_DB"
[[ -f "$DF_ROOT/artisan" ]] || die "缺 $DF_ROOT（先跑 02-clone.sh、03-backend.sh）"

# ---- 1. 调度器里确实有这条命令 -------------------------------------------------------
listed=$(cd "$DF_ROOT" && runuser -u $RUN_USER -- /usr/bin/php artisan schedule:list --no-interaction </dev/null 2>&1 || true)
if grep -q 'data-factory:run-schedules' <<<"$listed"; then
  log "调度器：data-factory:run-schedules 每分钟一次"
else
  warn "调度器里没有 data-factory:run-schedules（.env 里 CRON_SYNC_ENABLED=true？上游改了？）。cron 照装，但数据流的定时不会由它执行："
  printf '%s\n' "$listed" >&2
fi

# ---- 2. 执行脚本 + cron -------------------------------------------------------------
# flock：上一分钟的还没跑完（一次最多执行 40 条到期的定时，每条是一次全量重算）就跳过这一分钟；timeout 兜住卡死的。
# 用运行用户执行：它写的日志、缓存文件和 php-fpm 写的是同一个属主。
runner="$JDY2_BIN/df-schedule.sh"; guard_path "$runner"
logf="$JDY2_LOG/df-schedule.log"
cat > "$runner" <<EOF
#!/usr/bin/env bash
# jdy2 数据工厂定时：跑一次 Laravel 调度器（里面是 data-factory:run-schedules）。由 /etc/cron.d/jdy2-df-schedule 每分钟拉起。
# 由 20-df-schedule.sh 生成，别手改。
logf="$logf"
[[ -f "\$logf" && \$(stat -c %s "\$logf") -gt 5242880 ]] && : > "\$logf"     # 每分钟都有几行，过 5 MB 就清空重记
exec flock -n $JDY2_ROOT/run/df-schedule.lock \\
  timeout 1500 /usr/bin/php -d memory_limit=512M $DF_ROOT/artisan schedule:run --no-interaction >> "\$logf" 2>&1
EOF
chmod 755 "$runner"

cron="/etc/cron.d/jdy2-df-schedule"; guard_path "$cron"
cron_filter > "$cron" <<EOF
# jdy2：数据工厂定时刷新 —— 每分钟跑一次 datafactory-service 的调度器（到期的数据流定时由它执行）。由 20-df-schedule.sh 生成，别手改。
SHELL=/bin/bash
PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
CRON_TZ=Asia/Shanghai
* * * * * $RUN_USER $JDY2_BIN/jdy2-cronwrap.sh df-schedule -k 1 -- $runner
EOF
chmod 644 "$cron"
# 锁文件目录归 root（见 lib.sh 的 ensure_run_lock）：运行用户的锁文件由这里预先建好
ensure_run_lock df-schedule.lock
touch "$logf"; chown $RUN_USER:$RUN_GROUP "$logf"
ensure_cron_running || true

# ---- 3. 现在跑一次，看结果 -----------------------------------------------------------
# df_flow_schedules.next_run_at 存的是 UTC（服务的 APP_TIMEZONE），所以和 utc_timestamp() 比。
due_sql="SELECT COUNT(*) FROM df_flow_schedules WHERE is_enabled=1 AND next_run_at IS NOT NULL AND next_run_at <= UTC_TIMESTAMP()"
before=$(mysql_jdy2 -N "$DF_DB" -e "$due_sql" || echo '?')
log "到期没跑的定时：$before 条；现在跑一次（cron 那边同时在跑的话这一次会直接让开）"
runuser -u $RUN_USER -- "$runner" </dev/null || true
after=$(mysql_jdy2 -N "$DF_DB" -e "$due_sql" || echo '?')
ran=$(mysql_jdy2 -N "$DF_DB" -e "SELECT COUNT(*) FROM df_flow_schedules WHERE last_scheduled_at IS NOT NULL" || echo '?')
log "跑完：到期没跑的还有 $after 条；执行过的定时共 $ran 条"
log "日志最后几行（$logf）："; tail -n 8 "$logf" || true
log "现网回归（只读）：gateway 8080 /up=$(http_code http://127.0.0.1:8080/up)"
echo JDY2_20_DONE
