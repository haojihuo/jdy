# XF 证件登记（R18 第二包）。opsid.sh key-ensure | key-get | key-put | key-fp | auto <true|false> | auto-show | identities
#   key-*：员工证件摘要密钥 JDY2_OPS_IDENTITY_KEY。三台必须同一把：任务机没有就生成，另两台从标准输入收。值不打印，只打指纹
#   auto：平台超管自动登记成员工的开关，jdy2.conf 和 ops 的 .env 两处一起写，重建 ops 配置缓存
#   identities（只读，任务机）：在职超管里登记了证件的人数，和登记了证件的员工总数
source "$(dirname "$0")/common.sh"; O=$J/ops-service; C=$J/jdy2.conf
lib() { bash -c 'source '"$J"'/bin/lib.sh; load_conf; '"$1" r18 "${@:2}"; }
val() { grep -E "^$2=" "$1" 2>/dev/null | tail -1 | cut -d= -f2- || true; }
ok() { [[ $1 =~ ^[A-Za-z0-9]{32,}$ ]]; }
cache() { u=$(stat -c %U "$O/storage"); (cd "$O"; php artisan config:cache --no-interaction </dev/null >/dev/null) && lib 'fix_runtime_perms "$1"' "$O" && php-fpm8.3 -t >/dev/null 2>&1 && systemctl reload php8.3-fpm; }
both() { R18_K="$1" bash -c 'source '"$J"'/bin/lib.sh; load_conf; set_env "$1" JDY2_OPS_IDENTITY_KEY "$R18_K" && set_env "$2" OPS_IDENTITY_KEY "$R18_K"' r18 "$C" "$O/.env"; }   # 值走环境变量，不进命令行参数
case "${1:?}" in
  # 回退会把 jdy2.conf 退回没有密钥的样子，但库里已登记的证件摘要是用这把算的：留一份在 $B（只有 root 能读），重发时用回同一把，不重新生成
  key-ensure) (( WORKER )) || { echo "只在任务机生成"; exit 1; }; k=$(val "$C" JDY2_OPS_IDENTITY_KEY); ok "$k" || k=$(cat "$B/ops-id.key" 2>/dev/null || true); ok "$k" || k=$(openssl rand -hex 24); ok "$k" || exit 1
    [[ -f $B/ops-id.key ]] || (umask 077; printf %s "$k" > "$B/ops-id.key"); [[ "$(cat "$B/ops-id.key")" == "$k" ]] || { echo "$ME jdy2.conf 里的证件密钥和留底的不一样，停"; exit 1; }; both "$k" && echo "$ME 证件密钥已就位，指纹 $(printf %s "$k" | md5sum | cut -c1-8)";;
  key-get) (( WORKER )) || exit 1; k=$(val "$C" JDY2_OPS_IDENTITY_KEY); ok "$k" || exit 1; printf %s "$k";;
  key-put) IFS= read -r k || true; ok "$k" || { echo "$ME 收到的密钥不对"; exit 1; }; both "$k" && echo "$ME 证件密钥已就位，指纹 $(printf %s "$k" | md5sum | cut -c1-8)";;
  key-fp) a=$(val "$C" JDY2_OPS_IDENTITY_KEY); b=$(val "$O/.env" OPS_IDENTITY_KEY); echo "$ME 证件密钥 jdy2.conf $( ok "$a" && printf %s "$a" | md5sum | cut -c1-8 || echo 没有) ops $( ok "$b" && printf %s "$b" | md5sum | cut -c1-8 || echo 没有)";;
  auto) [[ ${2:-} == true || ${2:-} == false ]] || exit 2; lib 'set_env "$1" JDY2_OPS_AUTO_ENROLL_SUPER "$3" && set_env "$2" OPS_AUTO_ENROLL_SUPER "$3"' "$C" "$O/.env" "$2" && cache && echo "$ME 超管自动登记：$(val "$O/.env" OPS_AUTO_ENROLL_SUPER)";;
  auto-show) e=$(cd "$O"; php -r '$c=@include "bootstrap/cache/config.php"; echo is_array($c) ? var_export($c["ops"]["auto_enroll_super"] ?? null, true) : "没有缓存";'); echo "$ME 超管自动登记 jdy2.conf=$(val "$C" JDY2_OPS_AUTO_ENROLL_SUPER) .env=$(val "$O/.env" OPS_AUTO_ENROLL_SUPER) 生效=$e";;
  identities) (( WORKER )) || exit 1; u=$(stat -c %U "$O/storage"); cd "$O" && runuser -u "$u" -- php -r '
    require "vendor/autoload.php"; $a = require "bootstrap/app.php"; $a->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); $db = Illuminate\Support\Facades\DB::connection();
    if (! Illuminate\Support\Facades\Schema::hasColumn("ops_staff", "identity_digest")) { echo "没有证件列（迁移没跑）\n"; exit(1); }
    $s = App\Rbac\Directory::superRoleId(); $sup = $db->table("ops_staff as s")->join("ops_staff_roles as r", "r.staff_id", "=", "s.id")->where("r.role_id", $s)->where("s.status", "active")->whereNotNull("s.identity_digest")->distinct()->count("s.id");
    $all = $db->table("ops_staff")->where("status", "active")->whereNotNull("identity_digest")->count(); $act = $db->table("ops_staff")->where("status", "active")->count();
    echo "在职超管登记了证件 $sup 人；在职员工 $act 人，登记了证件 $all 人\n";';;
  *) exit 2;; esac
