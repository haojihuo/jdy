#!/usr/bin/env bash
# 03b：company-service 的上游迁移 2025_03_27_000001_create_companies_table 在空库上会失败
#      （a220c02 在 CREATE TABLE 里用了 ->after()，同事的环境都是老库升级上来的所以没炸）。
#      绕法（不改上游代码）：把一份现成的**表结构 + migrations 表记录**灌进 jdy2_newcube_company，
#      之后 php artisan migrate 自然「Nothing to migrate」，后续上游新迁移照常增量执行。
#      来源：本机有现网库 newcube_company（老机器）就从它只读导出（mysqldump --skip-lock-tables，不写）；
#            没有（新机器）就用脚本旁边的 seed/company-schema.sql（2026-11-18 从老机器 jdy2_newcube_company 导出，不含业务数据）。
#      只能在刚装、还没有企业数据时跑：它会重建库里的表。
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
need_master   # jdy2-multihost: 给企业库补结构，全集群做一次（在任务机上）
load_conf
SRC=newcube_company
DST=${DB_PREFIX}newcube_company
SEED="$(dirname "${BASH_SOURCE[0]}")/seed/company-schema.sql"
guard_db "$DST"
ROOT=$JDY2_BE/services/company-service

# 表还不存在（全新的库）才当 0 行；查询本身出错（root 连不上等）必须停——后面的导入里有十几条 DROP TABLE
has_tbl=$(mysql_root -N -e "SHOW TABLES FROM \`$DST\` LIKE 'companies'") || die "查不了 $DST（MySQL root 连不上？库还没建？），停"
if [[ -n "$has_tbl" ]]; then
  rows=$(mysql_root -N -e "SELECT COUNT(*) FROM \`$DST\`.companies") || die "数不了 $DST.companies 的行数，停"
else
  rows=0
fi
[[ "${rows:-0}" == 0 ]] || die "$DST.companies 里已经有 $rows 家企业：03b 会重建这个库的表，拒绝执行"

HAVE_SRC=0
if [[ -n "$(mysql_root -N -e "SHOW DATABASES LIKE '$SRC'")" ]]; then
  HAVE_SRC=1
  log "1) 只读导出现网 $SRC 结构 + migrations 记录"
  mysqldump_root --no-data --no-tablespaces --skip-triggers --skip-lock-tables --routines=false --events=false "$SRC" 2>/dev/null \
    | sed -E 's/ AUTO_INCREMENT=[0-9]+//' > /tmp/jdy2-company-schema.sql
  mysqldump_root --no-create-info --no-tablespaces --skip-triggers --skip-lock-tables "$SRC" migrations 2>/dev/null > /tmp/jdy2-company-migrations.sql
else
  [[ -s "$SEED" ]] || die "本机没有 $SRC 库，也没有种子文件 $SEED（把仓库的 server/seed 目录拷到 $JDY2_BIN/seed）"
  log "1) 本机没有 $SRC 库（新机器）：用种子文件 $SEED（结构和 migrations 记录在同一个文件里）"
  cp "$SEED" /tmp/jdy2-company-schema.sql
  : > /tmp/jdy2-company-migrations.sql
fi
echo "   schema: $(grep -c 'CREATE TABLE' /tmp/jdy2-company-schema.sql || true) 张表；INSERT: $(cat /tmp/jdy2-company-schema.sql /tmp/jdy2-company-migrations.sql | grep -c 'INSERT INTO' || true) 条"

log "2) 灌入 $DST（会 DROP/CREATE 其中的表，这些表目前只有空的框架表）"
mysql_root "$DST" < /tmp/jdy2-company-schema.sql || die "灌结构失败（MySQL root 连不上？手工执行一遍看报错）"
mysql_root "$DST" < /tmp/jdy2-company-migrations.sql || die "灌 migrations 记录失败"
echo "   $DST 表数: $(mysql_root -N -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$DST'")"
echo "   migrations 行数: $(mysql_root -N -e "SELECT COUNT(*) FROM $DST.migrations")"

log "3) 上游 migrate 应为 Nothing to migrate（种子比上游旧时会补跑后来新加的迁移）"
artisan "$ROOT" migrate --force 2>&1 | grep -v '^\s*$' | tail -3
artisan "$ROOT" optimize:clear >/dev/null

if (( HAVE_SRC )); then
  log "4) 现网 $SRC 完好自检（只读）"
  mysql_root -N -e "SELECT COUNT(*) FROM $SRC.companies; SELECT COUNT(*) FROM $SRC.migrations"
fi
rm -f /tmp/jdy2-company-schema.sql /tmp/jdy2-company-migrations.sql
log "完成"
