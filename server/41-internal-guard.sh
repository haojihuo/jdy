#!/usr/bin/env bash
# 41：内部口令检查（S19 M2）的状态、日志和切换。设计和切换步骤见 product/security-round/S19-开关打开方案.md。幂等。
#
#   bash 41-internal-guard.sh status          每个服务：哪一档、共用包接上没有、口令配了没有（只报有 / 没有）
#   bash 41-internal-guard.sh report [天数]   最近几天（默认 7）缺口令 / 口令不对的记录，按「谁调了哪个接口」归类
#   bash 41-internal-guard.sh ready  [天数]   能不能切「拦截」：记录满这么多天、一条异常都没有、口令都配好。能切退出 0
#   bash 41-internal-guard.sh apply           把 jdy2.conf 里的档位写进各服务并生效（切换、回退都用它），随后实测
#
# 改档位：先改 jdy2.conf 的 JDY2_INTERNAL_GUARD_MODE / JDY2_INTERNAL_GUARD_MODES，再跑 apply。
# 回退：把它们改回 log，再跑 apply，马上生效，不动数据。
# 多台服务器：每台放代码的机器各跑一遍，日志也各看各的。
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
need_code_host
[[ "$(id -u)" == 0 ]] || die "要 root"
load_conf
CMD="${1:-status}"; DAYS="${2:-7}"
[[ "$DAYS" =~ ^[1-9][0-9]{0,2}$ ]] || die "天数要是正整数"
SINCE=$JDY2_ROOT/run/internal-guard
guard_port() {
  case "$1" in
    oss) echo 9209 ;; datafactory) echo 9210 ;; print) echo 9212 ;; ai) echo "${JDY2_AI_PORT:-9213}" ;; weboffice) echo "${JDY2_WEBOFFICE_PORT:-9214}" ;;
    survey) echo "${JDY2_SURVEY_PORT:-9215}" ;; docgen) echo "${JDY2_DOCGEN_PORT:-9223}" ;; page) echo "${JDY2_PAGE_PORT:-9224}" ;; billing) echo "${JDY2_BILLING_PORT:-9225}" ;;
    market) echo "${JDY2_MARKET_PORT:-9226}" ;; installer) echo "${JDY2_INSTALLER_PORT:-9227}" ;; site) echo "${JDY2_SITE_PORT:-9233}" ;;
  esac
}
# 每个服务挑一条要口令的只读接口来实测
guard_probe_path() {
  case "$1" in
    oss) echo /api/v1/oss/recycle-bin?enterprise_id=0 ;; datafactory) echo /api/v1/connections ;; print) echo /api/v1/print-templates ;; ai) echo /api/v1/ai/meta ;;
    weboffice) echo /api/v1/weboffice/config ;; survey) echo /api/v1/survey/me ;; docgen) echo /api/v1/docgen/rules ;; page) echo /api/v1/pages/catalog ;;
    billing) echo /api/v1/billing/overview ;; market) echo /api/v1/market/home ;; installer) echo /api/v1/internal/installer/tasks/0 ;; site) echo /api/v1/website/site ;;
  esac
}
installed() { [[ -f "$(guard_root "$1")/artisan" && -f "$(guard_root "$1")/.env" ]]; }

status() {   # 有任何一个服务不正常就返回 1
  local svc root out bad=0
  for svc in "${GUARD_SERVICES[@]}"; do
    installed "$svc" || continue
    root=$(guard_root "$svc")
    if ! guard_loaded "$svc"; then warn "$svc：没接上共用包（packages/jdy-internal-guard 没同步，或者服务代码是旧的），现在没有这层检查"; bad=1; continue; fi
    # 退出码非 0 = 主口令没配，切到拦截档正常业务会全部被拒
    if ! out=$(artisan "$root" jdy2:internal-guard 2>&1); then bad=1; fi
    printf '%s\n' "$out" | sed 's/^/   /'
  done
  return $bad
}

# scan <天数>：每行「次数 <TAB> 服务 <TAB> 原因 <TAB> 接口 <TAB> 调用方 <TAB> 来源程序 <TAB> 是不是自检」。
# 同一条每分钟最多记一次，所以次数是「有多少个一分钟里出现过」，不是请求总数。
scan() {
  local svc root dirs=()
  for svc in "${GUARD_SERVICES[@]}"; do root=$(guard_root "$svc"); [[ -d "$root/storage/logs" ]] && dirs+=("$root/storage/logs"); done
  (( ${#dirs[@]} )) || return 0
  php -r '
    $from = date("Y-m-d H:i:s", time() - 86400 * (int) $argv[1]); $n = [];
    foreach (array_slice($argv, 2) as $dir) foreach (glob("$dir/laravel*.log") ?: [] as $f) {
      if (filemtime($f) < strtotime($from)) continue;
      $h = fopen($f, "r"); if (!$h) { fwrite(STDERR, "读不了 $f\n"); exit(3); }
      while (($l = fgets($h)) !== false) {
        if (!str_contains($l, "internal_guard.") || !preg_match("/^\[([0-9-]{10}[T ][0-9:]{8})[^\]]*\] \S+ internal_guard\.(missing|mismatch|not_configured)(.*)/", $l, $m)) continue;
        if (str_replace("T", " ", $m[1]) < $from) continue;
        // 接口名里本来就有 {id}、来源程序名是对方随便写的，所以花括号只认字符串外面的；解析不了的记成「?」，ready 见到就不放行
        $j = preg_match("/^ (\{(?:[^\"{}]|\"(?:[^\"\\\\]|\\\\.)*\")*\})/", $m[3], $q) ? (json_decode($q[1], true) ?: []) : [];
        $k = implode("\t", array_map(fn ($v) => str_replace(["\t", "\n"], " ", (string) $v), [$j["service"] ?? "?", $m[2], $j["route"] ?? "?", $j["caller"] ?? "", $j["agent"] ?? "", str_starts_with((string) ($j["agent"] ?? ""), "curl/") ? "自检" : ""]));
        $n[$k] = ($n[$k] ?? 0) + 1;
      }
      fclose($h);
    }
    arsort($n); foreach ($n as $k => $c) echo $c, "\t", $k, "\n";' -- "$DAYS" "${dirs[@]}"
}

report() {
  local rows; rows=$(scan) || die "日志读不全"
  if [[ -z "$rows" ]]; then log "最近 $DAYS 天没有缺口令的记录"; return 0; fi
  log "最近 $DAYS 天的记录（次数 = 有多少个一分钟里出现过）。来源程序是 curl 的是部署脚本 / health.sh 故意不带口令的自检，不算："
  printf '%s\n' "$rows" | awk -F'\t' '{printf "   %6s  %-20s %-15s %-60s 调用方=%s 程序=%s %s\n",$1,$2,$3,$4,($5==""?"（没写）":$5),($6==""?"（没写）":$6),$7}'
}

ready() {
  local svc root rows bad=0 t lvl
  rows=$(scan) || die "日志读不全"
  for svc in "${GUARD_SERVICES[@]}"; do
    installed "$svc" || continue
    root=$(guard_root "$svc")
    if ! guard_loaded "$svc" || ! artisan "$root" jdy2:internal-guard >/dev/null 2>&1; then warn "$svc：没接上或主口令没配（看 status）"; bad=1; continue; fi
    lvl=$(grep -E '^LOG_LEVEL=' "$root/.env" | tail -1 | cut -d= -f2 || true)
    if [[ "$lvl" =~ ^(error|critical|alert|emergency)$ ]]; then warn "$svc：LOG_LEVEL=$lvl，告警没写进日志，「没有记录」不算数"; bad=1; continue; fi
    t=$(date -d "$(cat "$SINCE/$svc.since" 2>/dev/null)" +%s 2>/dev/null || echo 0)
    if [[ ! -s "$SINCE/$svc.since" ]] || (( $(date +%s) - t < DAYS * 86400 )); then warn "$svc：开始记录还不满 $DAYS 天（$(cat "$SINCE/$svc.since" 2>/dev/null || echo 没开始)）"; bad=1; continue; fi
    if awk -F'\t' -v s="$(basename "$root")" '$2==s && $7!="自检"{f=1} END{exit !f}' <<<"$rows"; then warn "$svc：还有缺口令 / 口令不对的调用（看 report），先修调用方"; bad=1; continue; fi
    log "$svc：可以切"
  done
  if awk -F'\t' '$2=="?"{f=1} END{exit !f}' <<<"$rows"; then warn "有看不懂的记录（report 里服务名是 ?），分不清是哪个服务的，先查清楚"; bad=1; fi
  local n; n=$(awk -F'\t' '$7=="自检"{n+=$1} END{print n+0}' <<<"$rows")
  (( n == 0 )) || log "另有 $n 条来自 curl 命令行（部署脚本、health.sh 的自检），没有算进来；自己写过用 curl 调这些服务的脚本就看一眼 report"
  return $bad
}

# 实测：不带口令打一条要口令的接口。拦截档必须 403；只记录档不该是这层的 403。
# 刚写完的配置要等 opcache 发现文件变了（缺省 2 秒）才生效，所以不对就再试几次
probe_one() {   # probe_one <服务> <档位>
  local body
  body=$(curl -s -m 10 -H 'Accept: application/json' "http://127.0.0.1:$(guard_port "$1")$(guard_probe_path "$1")" || true)
  if [[ "$body" == *'"INTERNAL_TOKEN_REQUIRED"'* ]]; then [[ "$2" == enforce ]]; else [[ "$2" != enforce ]]; fi
}
probe() {
  local svc mode i bad=0
  for svc in "${GUARD_SERVICES[@]}"; do
    installed "$svc" && svc_here "$svc" || continue   # 多机里有的服务代码在、但由别的机器提供，本机没有端口可测
    mode=$(guard_mode "$svc")
    for i in 1 2 3 4 5 6; do if probe_one "$svc" "$mode"; then break; fi; sleep 2; done
    if probe_one "$svc" "$mode"; then log "$svc：$([[ "$mode" == enforce ]] && echo 拦截已生效 || echo "$mode")"
    else warn "$svc：应该是 $mode，实测不是（$([[ "$mode" == enforce ]] && echo 没拦住 || echo 还在拦)）"; bad=1; fi
  done
  return $bad
}

case "$CMD" in
  status) status || warn "上面有不正常的服务" ;;
  report) report ;;
  ready)  if ready; then log "满 $DAYS 天没有异常，可以切到拦截"; else die "还不能切"; fi ;;
  apply)
    for s in "${GUARD_SERVICES[@]}"; do installed "$s" || continue
      m=$(guard_mode "$s") || exit 1
      # 没接上、口令没配好的服务不许切到拦截：前者等于没拦，后者会把正常业务全拦掉
      if [[ "$m" == enforce ]]; then guard_loaded "$s" && artisan "$(guard_root "$s")" jdy2:internal-guard >/dev/null 2>&1 || die "$s 现在不能切拦截：没接上共用包，或主口令没配（跑 status 看）。什么都没改"; fi
    done
    guard_write_env
    probe || die "实测和设定不一致。回退：jdy2.conf 改回 log 再跑一次本命令" ;;
  *) die "用法：41-internal-guard.sh status | report [天数] | ready [天数] | apply" ;;
esac
echo JDY2_41_DONE
