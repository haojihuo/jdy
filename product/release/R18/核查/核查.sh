#!/usr/bin/env bash
# R18 上线前核查总入口：全部只读。要等总控通知才跑：export R18_CHECK=总控已通知
# 用法：./核查.sh all | db | flow | rich | files | conf | dual | staffmap | qr | media | cdn [公开图片路径]
set -uo pipefail
cd "$(dirname "$0")"; E=root@110.42.0.134
[[ "${R18_CHECK:-}" == 总控已通知 ]] || { echo "还没有总控通知，不执行"; exit 1; }
S() { local h=$1; shift; ssh -o BatchMode=yes -o ConnectTimeout=20 -o ControlPath=none -o "ProxyCommand=ssh -o BatchMode=yes -o ControlPath=none -W %h:%p $E" "root@172.16.0.$h" "$@"; }
# PHP 走标准输入，不在服务器上落文件；用该服务自己的系统用户跑，避免留下 root 属主的缓存
php_on() { S "$1" "cd $2 && runuser -u \$(stat -c %U storage) -- nice -n 19 php -d memory_limit=1G -- ${4:-}" < "$3"; }
NC=/opt/jdy2/newcube/services
db() { S 8 'bash -s' < 1-数据库.sh; }
flow() { php_on 9 $NC/workflow-service 2-流程.php; }
rich() { php_on 9 $NC/forms-service 3-单据富文本.php; }
files() { local h; for h in ${FILES_HOSTS:-9}; do echo "## 附件归属（$h 号机本地盘）"; php_on $h $NC/oss-service ../../../../server/xd-file-owner-stats.php --disk; done; }
conf() { local s; s=$(od -An -N16 -tx1 /dev/urandom | tr -d ' \n'); for h in 6 7 9; do { echo "SALT=$s"; cat 4-配置.sh; } | S $h 'bash -s'; done; }
# 上线后通不过的待审单（发起人没登记成员工），要 0 行；平台员工名单
dual() { echo "## 发起人没登记的待审单（类别 单号 账号编号，要没有）"; { echo "SET SESSION TRANSACTION READ ONLY;"; cat ../../../fix-handoff/XF-待审单核对.sql; } | sed -E "s/(SELECT |UNION ALL SELECT )('[^']*')( AS kind)?, (CAST\\(id AS CHAR\\(40\\)\\)|bill_no|review_no)( AS ref)?,/\\1CONVERT(\\2 USING utf8mb4) COLLATE utf8mb4_unicode_ci\\3, CONVERT(\\4 USING utf8mb4) COLLATE utf8mb4_unicode_ci\\5,/" | S 8 'mysql -N -B' && echo "待审单查完" || echo "查不了，不能当成没有"; S 8 'bash -s' < 6-双审员工.sh; }
# 三台员工对照表现状（发布前还是旧版写的，没有停用名单是正常的；看有没有、多久没更新、定时任务在不在）
staffmap() { local h; echo "## 员工对照表"; for h in 6 7 9; do S $h 'f=/opt/jdy2/run/ops/staff-map.json; echo "'$h' 号机 $( [ -f $f ] && echo "$(( $(date +%s) - $(stat -c %Y $f) )) 秒前更新" || echo 没有 )，定时任务 $(grep -cE "^[^#].*ops-schedule " /etc/cron.d/jdy2-ops)，指纹 $(php -r "\$j=json_decode((string)@file_get_contents(\$argv[1]),true);\$u=\$j[\"users\"]??[];ksort(\$u);echo count(\$u),\" 人 \",substr(md5(json_encode(\$u)),0,12);" $f)，时间 $(date +%s)"'; done; }
# 二维码程序包是不是核对过的版本：3 个旧类，加上源码补丁要碰的文件
qr_want() { local u=../../../../upstream/qrstudio/backend m=../../../../server/market-patches/qrstudio/files f
  awk '{h=$1; sub(/^[^ ]+  /,""); print "类\t" h "\t" $0}' ../qrstudio/旧类.md5
  for f in tenant/provision/TenantDatabaseMigrationService tenant/provision/TenantDatabaseProvisionService qrconfig/service/QrConfigService scan/service/ScanMobilePage; do f=src/main/java/com/qrstudio/$f.java; printf '源码\t%s\t%s\n' "$(md5 -q $u/$f)" $f; done
  (cd $m && find main test -name '*.java' ! -name 'TenantFirstInitRecovery*' | sort) | while read -r f; do g="src/${f%%/*}/java/${f#*/}"; [[ -f $u/$g ]] || continue; printf '源码\t%s\t%s\n' "$(md5 -q "$m/$f")" "$g"; done; }   # 补丁新加的文件线上本来就没有，不比（要改的上游文件才比）
qr() { echo "## 二维码程序包"; { echo "WANT = '''"; qr_want; echo "'''"; echo "NEW = '''"; awk 'NR==FNR{o[$2]; next} !($2 in o){print $2}' ../qrstudio/旧类.md5 ../qrstudio/新类.md5; echo "'''"; cat 7-二维码.py; } | S 9 'python3 -I -' || echo "  查不了，不能当成没问题"; }
# 教程引用的图和视频，三台各自在本机算指纹。「随包」的是 R18 发布包会带上的（按 清单-prod.tsv）
media_want() { python3 - <<'PY'
import re, os, hashlib
g = '../../../../ai-service/resources/guide'; need = set()
for f in os.listdir(g + '/kb'):
    if f.endswith('.json') and not f.startswith('._'): need |= set(re.findall(r'"name":\s*"([\w.-]+\.(?:mp4|png|jpe?g|webp|gif|svg))"', open(f'{g}/kb/{f}', encoding='utf8').read()))
pk = {os.path.basename(c[1]) for c in (l.split('\t') for l in open('../清单-prod.tsv', encoding='utf8') if not l.startswith('#')) if len(c) > 1 and c[0] in 'AM' and c[1].startswith('ai-service/resources/guide/img/')}
for n in sorted(need): print(hashlib.md5(open(f'{g}/img/{n}', 'rb').read()).hexdigest(), n, '随包' if n in pk else '要已有', sep='\t')
PY
}
media() { local h w; w=$(media_want) && [[ -n $w ]] || { echo "本机教程文件不齐，查不了"; return 1; }; for h in 6 7 9; do { printf "WANT='%s'\n" "$w"; cat 8-教程文件.sh; } | S $h 'bash -s' || echo "  $h 号机查不了，不能当成齐全"; done; }
cdn() { local m=r18chk$RANDOM$RANDOM; echo "## CDN"; MARK=$m bash 5-CDN.sh jdy.jdyclouds.com "${1:-}"; sleep 3
  echo "  入口机收到的写法（和送出的逐条比，少了或变了就是 CDN 改写、拦下了）"; ssh -o BatchMode=yes $E "tail -q -n 200000 /var/log/nginx/access.log /var/log/nginx/jdy2-domain.access.log 2>/dev/null | grep -oE '\"GET [^ ]*$m[^ ]*' | sort | uniq -c"; }
case "${1:-}" in all) db; flow; rich; files; conf; dual; staffmap; qr; media; cdn "${2:-}" ;; db|flow|rich|files|conf|dual|staffmap|qr|media) "$1" ;; cdn) cdn "${2:-}" ;; *) sed -n 2,3p "$0" ;; esac
