#!/usr/bin/env bash
# 多机：把口令和密钥从一台机器带到另一台（机器之间直接经 ssh 管道走，不落在操作的那台电脑上，也不打印）。幂等。
#   cluster-secrets.sh export              任务机上：整包（标准输出是一个 tar.gz 流）——给别的应用机
#   cluster-secrets.sh export-db           数据库机上：38-db-host.sh 生成的那三个口令——给任务机
#   cluster-secrets.sh export-keys <前缀>…  任意一台：只带 jdy2.conf 里以这些前缀开头的键（帧印单拆一台时来回带它那几个键用）
#   cluster-secrets.sh export-cert         任务机上：只有内网证书（不带私钥）——给入口机
#   cluster-secrets.sh import              任意一台：从标准输入读上面任何一种包并落地
#   cluster-secrets.sh verify              任意一台：每一项输出一行「名字 指纹」，拿各机的输出互相比（cluster.sh verify 做这件事）
# 典型用法（在能登录各机的那台电脑上；cluster.sh 按顺序替你做）：
#   ssh 数据库机 /opt/jdy2/bin/cluster-secrets.sh export-db | ssh 任务机 /opt/jdy2/bin/cluster-secrets.sh import
#   ssh 任务机 /opt/jdy2/bin/cluster-secrets.sh export      | ssh 应用机 /opt/jdy2/bin/cluster-secrets.sh import
#   ssh 任务机 /opt/jdy2/bin/cluster-secrets.sh export-cert | ssh 入口机 /opt/jdy2/bin/cluster-secrets.sh import
#
# 整包里有什么：
#   · jdy2.conf 里各机共用的键（口令、内部口令、开关、拓扑）。每台各写各的那几个键不带：见下面的 LOCAL_KEYS。
#   · 各服务的 .env：对方还没有这个文件 → 整个放过去（随后那台跑安装脚本时会把跟机器有关的地址改成它自己的）；
#     对方已经有 → 对齐 APP_KEY 和 CRON_CALLBACK_SECRET（这两样是生成在 .env 里的，不在 jdy2.conf 里），
#     再把任务机上有值、对方没有或是空的键补上（人后来手工填进任务机 .env 的第三方密钥就是这样带过去的）；对方已经有值的别的键不动。
#     人在任务机上改了一个「已有的」键（比如换了模型密钥）要带到别的机器：导入时加 JDY2_SECRETS_ENV_REPLACE=1，
#     整份 .env 换成任务机的，换完必须在那台重跑各安装脚本（把跟机器有关的地址改回它自己的）：cluster.sh secrets --replace，再 release --from apps。
#     APP_KEY 各机必须一样：登录凭据、加密入库的字段（平台员工的两步验证密钥等）都靠它，不一样就这台加密的那台解不开。
#   · /opt/jdy2/keys（应用市场的发布签名密钥、包加密密钥）。
#   · 内网证书和它的私钥（/opt/jdy2/ssl/inner.*）。
# 不带的：公网证书和私钥（只在入口机）、码云凭据（只有任务机取上游代码）、对象存储的访问密钥 rclone.conf（人工放到要用的那台）、
#        消息中心 / MQTT / 二维码 / 帧印自己的配置文件（这些服务只在一台机器上）。
#
# 不打印任何值：过程中的说明只有键名、文件名、个数，都写到标准错误。verify 输出的指纹是「集群里共用的随机口令 + 名字 + 值」一起算的
# sha256 的前 12 位，拿不到那个口令就没法从指纹反推值；只用来比「各机是不是同一个值」。
# 这个脚本没有在真的多机环境里跑过。
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
[[ "$(id -u)" == 0 ]] || die "要 root"
MODE=${1:-}
# 每台机器各写各的键：不进整包，导入时也不动
LOCAL_KEYS=" JDY2_ROLES JDY2_BIND_ADDR JDY2_TRUSTED_PROXY JDY2_SSL_CERT JDY2_SSL_KEY JDY2_MYSQL_BUFFER_POOL_MB JDY2_MYSQL_MAX_CONNECTIONS JDY2_FIREWALL JDY2_SSH_PORT JDY2_FW_DB_OUT JDY2_ADMIN_CIDRS JDY2_BACKUP_TARGET JDY2_BACKUP_REMOTE JDY2_BACKUP_KEEP_DAYS JDY2_BACKUP_GPG_RECIPIENT "
DB_KEYS=(JDY2_DB_ADMIN_PASS JDY2_DB_ADMIN_USER JDY2_REDIS_PASS JDY2_REDIS_PORT JDY2_ZHENYIN_DB_PASS)
ENV_SYNC_KEYS=(APP_KEY CRON_CALLBACK_SECRET)

# say <话>：说明写到标准错误（标准输出在 export 时是包本身）。
say() { printf '[jdy2] %s\n' "$*" >&2; }

# sec_tmp：在 /run（内存盘）建一个只有 root 能进的临时目录，脚本退出时删掉；目录名放进全局变量 TMP。
sec_tmp() {
  TMP=$(umask 077 && mktemp -d /run/jdy2-secrets.XXXXXX) || die "建不了临时目录"
  trap 'rm -rf "$TMP"' EXIT
  trap 'exit 129' HUP; trap 'exit 130' INT; trap 'exit 143' TERM
}

# env_files：这台机器上各 Laravel 服务的 .env，一行一个（相对 /opt/jdy2 的路径）。只认目录里有 artisan 的；
# 写死系统、帧印、消息中心、二维码、前端不算（它们只在一台机器上，或者配置跟机器有关）。
env_files() {
  local f d
  for f in "$JDY2_BE/backend/.env" "$JDY2_BE"/services/*/.env "$JDY2_ROOT"/*/.env; do
    [[ -f "$f" ]] || continue
    d=$(dirname "$f")
    [[ -f "$d/artisan" ]] || continue
    printf '%s\n' "${f#"$JDY2_ROOT"/}"
  done | sort -u
}

# conf_shared：jdy2.conf 里各机共用的键（KEY=值 的行，去掉 LOCAL_KEYS），原样输出到标准输出。同一个键写了多行时只留最后一行。
conf_shared() {
  local line k
  declare -A last=()
  local order=()
  while IFS= read -r line || [[ -n "$line" ]]; do
    [[ "$line" =~ ^([A-Z][A-Z0-9_]*)= ]] || continue
    k=${BASH_REMATCH[1]}
    [[ "$LOCAL_KEYS" == *" $k "* ]] && continue
    [[ -n "${last[$k]+x}" ]] || order+=("$k")
    last[$k]=$line
  done < "$JDY2_CONF"
  for k in "${order[@]}"; do printf '%s\n' "${last[$k]}"; done
}

# conf_pick <键或前缀>...：jdy2.conf 里键名等于或以这些词开头的行（每个键只留最后一行）。
conf_pick() {
  local line k p hit
  declare -A last=()
  local order=()
  while IFS= read -r line || [[ -n "$line" ]]; do
    [[ "$line" =~ ^([A-Z][A-Z0-9_]*)= ]] || continue
    k=${BASH_REMATCH[1]}; hit=0
    for p in "$@"; do [[ "$k" == "$p"* ]] && hit=1; done
    (( hit )) || continue
    [[ -n "${last[$k]+x}" ]] || order+=("$k")
    last[$k]=$line
  done < "$JDY2_CONF"
  for k in "${order[@]}"; do printf '%s\n' "${last[$k]}"; done
}

# pack <种类>：把 $TMP/b 打成 tar.gz 写到标准输出。标准输出是终端时拒绝（密钥会刷在屏幕上）。
pack() {
  [[ -t 1 ]] && die "标准输出是终端：这个命令的输出要接到 ssh 管道里（见脚本开头的用法）"
  printf '%s\n' "$1" > "$TMP/b/kind"
  tar -czf - -C "$TMP/b" .
}

# fp <名字>：标准输入的内容和集群共用的口令、名字一起算指纹（12 位十六进制）。口令只经 bash 内建进管道，不上命令行。
fp() {
  { printf '%s\n%s\n' "$FP_KEY" "$1"; cat; } | sha256sum | cut -c1-12
}

case "$MODE" in
# ------------------------------------------------------------------------------------------------
export)
  is_single_host && die "单机布局没有要带走的东西"
  is_master || die "整包只能从任务机导出（口令和 APP_KEY 是它生成的）；这台是 $JDY2_ROLES / ${JDY2_BIND_ADDR:-?}"
  [[ -f "$JDY2_CONF" ]] || die "缺 $JDY2_CONF"
  sec_tmp; mkdir -p "$TMP/b"
  conf_shared > "$TMP/b/conf"
  n=0
  while IFS= read -r rel; do
    grep -qE '^APP_KEY=base64:' "$JDY2_ROOT/$rel" || { say "   注意：$rel 里还没有 APP_KEY（这个服务在任务机上还没装完？），没带"; continue; }
    mkdir -p "$TMP/b/env/$(dirname "$rel")"
    cp "$JDY2_ROOT/$rel" "$TMP/b/env/$rel"; n=$((n+1))
  done < <(env_files)
  (( n )) || die "任务机上一个装好的服务都没有：先在任务机上装完再导出"
  if [[ -d "$JDY2_ROOT/keys" ]]; then cp -r "$JDY2_ROOT/keys" "$TMP/b/keys"; fi
  if [[ -f "$JDY2_INNER_CERT" && -f "$JDY2_INNER_KEY" ]]; then
    mkdir -p "$TMP/b/ssl"; cp "$JDY2_INNER_CERT" "$JDY2_INNER_KEY" "$TMP/b/ssl/"
  else
    say "   注意：任务机上还没有内网证书（04-fpm-nginx.sh 生成），包里没带"
  fi
  say "导出整包：jdy2.conf 共用的键 $(wc -l < "$TMP/b/conf") 个，.env $n 份，密钥文件 $(find "$TMP/b/keys" -type f 2>/dev/null | wc -l) 个，内网证书 $([[ -d "$TMP/b/ssl" ]] && echo 有 || echo 没有)"
  pack full
  ;;
# ------------------------------------------------------------------------------------------------
export-db|export-keys)
  [[ -f "$JDY2_CONF" ]] || die "缺 $JDY2_CONF"
  if [[ "$MODE" == export-db ]]; then
    has_role db || die "export-db 在数据库机上跑（这台是 $JDY2_ROLES）"
    picks=("${DB_KEYS[@]}")
  else
    shift
    (( $# )) || die "用法：cluster-secrets.sh export-keys <键或前缀>…（如 JDY2_PROMO_ZHENYIN_）"
    for p in "$@"; do [[ "$p" =~ ^JDY2_[A-Z0-9_]+$ ]] || die "前缀要以 JDY2_ 开头，只含大写字母、数字、下划线：$p"; done
    picks=("$@")
  fi
  sec_tmp; mkdir -p "$TMP/b"
  conf_pick "${picks[@]}" > "$TMP/b/conf"
  [[ -s "$TMP/b/conf" ]] || die "jdy2.conf 里没有这些键（$(printf '%s ' "${picks[@]}")）$([[ "$MODE" == export-db ]] && echo '：先跑 38-db-host.sh')"
  say "导出 $(wc -l < "$TMP/b/conf") 个键：$(cut -d= -f1 "$TMP/b/conf" | paste -sd' ')"
  pack keys
  ;;
# ------------------------------------------------------------------------------------------------
export-cert)
  [[ -f "$JDY2_INNER_CERT" ]] || die "这台没有内网证书 $JDY2_INNER_CERT（任务机上跑过 04-fpm-nginx.sh 才有）"
  sec_tmp; mkdir -p "$TMP/b/ssl"
  cp "$JDY2_INNER_CERT" "$TMP/b/ssl/"
  say "导出内网证书（不带私钥）"
  pack cert
  ;;
# ------------------------------------------------------------------------------------------------
import)
  [[ -t 0 ]] && die "标准输入是终端：包要从 ssh 管道里来（见脚本开头的用法）"
  [[ -f "$JDY2_CONF" ]] || die "缺 $JDY2_CONF：这台先放好自己的 jdy2.conf（JDY2_ROLES、JDY2_BIND_ADDR 和整套拓扑）"
  sec_tmp
  head -c $((32 * 1024 * 1024 + 1)) > "$TMP/in.tgz"
  [[ -s "$TMP/in.tgz" ]] || die "标准输入是空的（上一段 export 失败了？）"
  (( $(stat -c %s "$TMP/in.tgz") <= 32 * 1024 * 1024 )) || die "包超过 32 MB，不像是密钥包"
  # 先看清单再解：只认约定的路径，只认普通文件和目录
  list=$(tar -tvzf "$TMP/in.tgz" 2>/dev/null) || die "读不了这个包（不是 tar.gz）"
  while IFS= read -r l; do
    [[ -n "$l" ]] || continue
    t=${l:0:1}; name=${l##* }; name=${name#./}; name=${name%/}
    [[ "$t" == "-" || "$t" == "d" ]] || die "包里有不是普通文件 / 目录的东西：$name"
    [[ -z "$name" || "$name" == "." ]] && continue
    [[ "$name" != *..* ]] || die "包里有不该有的路径：$name"
    [[ "$name" =~ ^(kind|conf|env(/[A-Za-z0-9._-]+)*|keys(/[A-Za-z0-9._-]+)*|ssl(/inner\.(crt|key))?)$ ]] || die "包里有不认识的东西：$name"
  done <<<"$list"
  mkdir "$TMP/b"
  tar -xzf "$TMP/in.tgz" -C "$TMP/b" --no-same-owner --no-same-permissions || die "解包失败"
  rm -f "$TMP/in.tgz"
  kind=$(head -1 "$TMP/b/kind" 2>/dev/null || true)
  case "$kind" in full|keys|cert) ;; *) die "包里没有种类记号（不是 cluster-secrets.sh 导出的？）" ;; esac
  if [[ "$kind" == full ]]; then
    is_single_host && die "单机布局不导入整包"
    is_master && die "这台是任务机：整包是从它导出去的，不往回导"
    code_host || die "整包只给放代码的机器（应用机）；这台是 $JDY2_ROLES。入口机用 export-cert，卫星机用 export-keys"
  fi

  # 1) jdy2.conf：逐键对齐（只动包里有的键；LOCAL_KEYS 不动）
  nset=0; nsame=0
  if [[ -f "$TMP/b/conf" ]]; then
    chmod 600 "$JDY2_CONF"
    while IFS= read -r line || [[ -n "$line" ]]; do
      [[ "$line" =~ ^([A-Z][A-Z0-9_]*)=(.*)$ ]] || continue
      k=${BASH_REMATCH[1]}; v=${BASH_REMATCH[2]}
      [[ "$LOCAL_KEYS" == *" $k "* ]] && continue
      cur=$(grep -E "^$k=" "$JDY2_CONF" | tail -1 || true)
      if [[ "$cur" == "$k=$v" ]]; then nsame=$((nsame+1)); continue; fi
      (
        flock 200
        set_env "$JDY2_CONF" "$k" "$v"
      ) 200>/run/jdy2-conf.lock || die "写 jdy2.conf 的 $k 失败"
      nset=$((nset+1))
    done < "$TMP/b/conf"
    chown root:root "$JDY2_CONF"; chmod 600 "$JDY2_CONF"
    say "jdy2.conf：写入 / 更新 $nset 个键，本来就一样的 $nsame 个"
  fi

  # 2) 各服务的 .env
  if [[ -d "$TMP/b/env" ]]; then
    seeded=0; synced=0; same=0; missing=()
    while IFS= read -r src; do
      rel=${src#"$TMP/b/env/"}; dst=$JDY2_ROOT/$rel
      guard_path "$dst"
      if [[ ! -d "$(dirname "$dst")" ]]; then
        # 只在别的机器上跑的服务（比如没有共享盘时的官网 site-service 只在任务机）：这台本来就不放它的代码，跳过
        svc=$(basename "$(dirname "$rel")"); svc=${svc%-service}
        if svc_role "$svc" >/dev/null 2>&1 && ! svc_here "$svc"; then continue; fi
        missing+=("$(dirname "$rel")"); continue
      fi
      if [[ ! -f "$dst" ]]; then
        install -m 640 -o root -g "$RUN_GROUP" "$src" "$dst"; seeded=$((seeded+1)); continue
      fi
      if [[ "${JDY2_SECRETS_ENV_REPLACE:-0}" == 1 ]]; then
        # 整份换成任务机的（人在任务机上改过已有的键、要带到这台时用）；换完必须在这台重跑各安装脚本，把跟机器有关的地址改回来
        if cmp -s "$src" "$dst"; then same=$((same+1)); else install -m 640 -o root -g "$RUN_GROUP" "$src" "$dst"; synced=$((synced+1)); fi
        continue
      fi
      changed=0
      for k in "${ENV_SYNC_KEYS[@]}"; do
        want=$(grep -E "^$k=.+" "$src" | tail -1 || true)
        [[ -n "$want" ]] || continue
        have=$(grep -E "^$k=" "$dst" | tail -1 || true)
        [[ "$want" == "$have" ]] && continue
        set_env "$dst" "$k" "${want#*=}" || die "写 $rel 的 $k 失败"
        changed=1
      done
      # 任务机上有值、这台没有或是空的键（人后来手工填进 .env 的，比如第三方的访问密钥）：补上。这台已经有值的不动。
      while IFS= read -r line || [[ -n "$line" ]]; do
        [[ "$line" =~ ^([A-Za-z_][A-Za-z0-9_]*)=(.+)$ ]] || continue
        k=${BASH_REMATCH[1]}
        grep -qE "^$k=.+" "$dst" && continue
        set_env "$dst" "$k" "${BASH_REMATCH[2]}" || die "写 $rel 的 $k 失败"
        changed=1
      done < "$src"
      if (( changed )); then synced=$((synced+1)); else same=$((same+1)); fi
    done < <(find "$TMP/b/env" -type f -name .env | sort)
    say ".env：新放 $seeded 份，对齐了密钥的 $synced 份，本来就一样的 $same 份"
    if (( ${#missing[@]} )); then
      say "这些服务的代码目录还不在这台上，.env 没放：$(printf '%s ' "${missing[@]}")"
      die "先把代码同步到这台（sync-src.sh、上游代码的镜像）再导入；这次不留「已导入」记号"
    fi
  fi

  # 3) 密钥文件（应用市场的签名 / 包加密密钥）
  if [[ -d "$TMP/b/keys" ]]; then
    nk=0
    while IFS= read -r src; do
      rel=${src#"$TMP/b/"}; dst=$JDY2_ROOT/$rel
      guard_path "$dst"
      install -d -m 750 -o root -g "$RUN_GROUP" "$(dirname "$dst")"
      if [[ -f "$dst" ]] && cmp -s "$src" "$dst"; then continue; fi
      case "$dst" in
        *.pub) install -m 644 -o root -g root "$src" "$dst" ;;
        *)     install -m 600 -o "$RUN_USER" -g "$RUN_GROUP" "$src" "$dst" ;;
      esac
      nk=$((nk+1))
    done < <(find "$TMP/b/keys" -type f | sort)
    chown root:"$RUN_GROUP" "$JDY2_ROOT/keys" 2>/dev/null || true; chmod 750 "$JDY2_ROOT/keys" 2>/dev/null || true
    say "密钥文件：放了 / 更新了 $nk 个"
  fi

  # 4) 内网证书（私钥只在整包里有）
  if [[ -f "$TMP/b/ssl/inner.crt" ]]; then
    openssl x509 -in "$TMP/b/ssl/inner.crt" -noout >/dev/null 2>&1 || die "包里的内网证书读不了"
    install -d -m 700 -o root -g root "$JDY2_ROOT/ssl"
    install -m 644 -o root -g root "$TMP/b/ssl/inner.crt" "$JDY2_INNER_CERT"
    if [[ -f "$TMP/b/ssl/inner.key" ]]; then install -m 600 -o root -g root "$TMP/b/ssl/inner.key" "$JDY2_INNER_KEY"; fi
    say "内网证书：已放（私钥 $([[ -f "$TMP/b/ssl/inner.key" ]] && echo 有 || echo 没带)）；04-fpm-nginx.sh 会把它装进系统的信任证书"
  fi

  if [[ "$kind" == full ]]; then
    ( umask 077; date '+%F %T' > "$JDY2_SECRETS_MARK" )
    say "整包导入完成，已留记号 $JDY2_SECRETS_MARK。接着在这台上跑各安装脚本（.env 里跟机器有关的地址会改成这台自己的）"
  else
    say "导入完成（$kind）"
  fi
  echo JDY2_SECRETS_IMPORT_DONE >&2
  ;;
# ------------------------------------------------------------------------------------------------
verify)
  # 入口机、数据库机上没有应用连库的口令：只报内网证书（公开的东西，直接给 sha256）
  if [[ -f "$JDY2_INNER_CERT" ]]; then printf 'cert:inner.crt %s\n' "$(sha256sum < "$JDY2_INNER_CERT" | cut -c1-12)"; fi
  [[ -f "$JDY2_CONF" ]] || exit 0
  FP_KEY=$(grep -E '^JDY2_DB_PASS=.+' "$JDY2_CONF" | tail -1 | cut -d= -f2- || true)
  if [[ -z "$FP_KEY" ]]; then
    # 数据库机：只有它生成的那几个口令，用其中的管理口令当指纹的底
    FP_KEY=$(grep -E '^JDY2_DB_ADMIN_PASS=.+' "$JDY2_CONF" | tail -1 | cut -d= -f2- || true)
    [[ -n "$FP_KEY" ]] || exit 0
    while IFS= read -r line; do k=${line%%=*}; printf 'dbkey:%s %s\n' "$k" "$(printf '%s' "${line#*=}" | fp "$k")"; done < <(conf_pick "${DB_KEYS[@]}")
    exit 0
  fi
  FP_ADMIN=$(grep -E '^JDY2_DB_ADMIN_PASS=.+' "$JDY2_CONF" | tail -1 | cut -d= -f2- || true)
  if [[ -n "$FP_ADMIN" ]]; then
    # 和数据库机对得上的那一组：用同一个底（管理口令）算
    FP_SAVE=$FP_KEY; FP_KEY=$FP_ADMIN
    while IFS= read -r line; do k=${line%%=*}; printf 'dbkey:%s %s\n' "$k" "$(printf '%s' "${line#*=}" | fp "$k")"; done < <(conf_pick "${DB_KEYS[@]}")
    FP_KEY=$FP_SAVE
  fi
  while IFS= read -r line; do k=${line%%=*}; printf 'conf:%s %s\n' "$k" "$(printf '%s' "${line#*=}" | fp "$k")"; done < <(conf_shared)
  while IFS= read -r rel; do
    for k in "${ENV_SYNC_KEYS[@]}"; do
      v=$(grep -E "^$k=.+" "$JDY2_ROOT/$rel" | tail -1 || true)
      [[ -n "$v" ]] || continue
      printf 'env:%s:%s %s\n' "$rel" "$k" "$(printf '%s' "${v#*=}" | fp "$rel:$k")"
    done
  done < <(env_files)
  if [[ -d "$JDY2_ROOT/keys" ]]; then
    while IFS= read -r f; do printf 'file:%s %s\n' "${f#"$JDY2_ROOT"/}" "$(fp "${f#"$JDY2_ROOT"/}" < "$f")"; done < <(find "$JDY2_ROOT/keys" -type f | sort)
  fi
  if [[ -f "$JDY2_INNER_KEY" ]]; then printf 'file:ssl/inner.key %s\n' "$(fp ssl/inner.key < "$JDY2_INNER_KEY")"; fi
  if ! is_single_host && ! is_master && code_host; then printf 'mark:imported %s\n' "$([[ -f "$JDY2_SECRETS_MARK" ]] && echo yes || echo no)"; fi
  ;;
*)
  die "用法：cluster-secrets.sh export | export-db | export-keys <前缀>… | export-cert | import | verify"
  ;;
esac
