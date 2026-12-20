#!/usr/bin/env bash
# 在 jdy-safe-run DV 里实测 ai:cube-prune --sweep：复制 1-three 搭完的那次搭建，造两条「在跑」的记录（超管 101、没有 AI 权限的员工 105），
# 执行权设成早已过期，跑一次巡查：应只停 105 那条。跑完把造的两条删掉
set -uo pipefail; D=/srv/jdy-work/DV; set -a; . $D/run/db.env; set +a; DB=wrap_DV_newcube_ai
my() { MYSQL_PWD=$DB_PASSWORD mysql -h127.0.0.1 -u"$DB_USERNAME" -N "$DB" -e "$1"; }
src=$(my "select id from ai_cube_runs where company_id=11 and user_id=101 order by id desc limit 1"); [ -n "$src" ] || { echo "没有可复制的搭建"; exit 1; }
cols=$(my "select group_concat(column_name order by ordinal_position) from information_schema.columns where table_schema='$DB' and table_name='ai_cube_runs' and column_name not in ('id','user_id','status','client_id','finished_at')")
for u in 101 105; do my "insert into ai_cube_runs ($cols,user_id,status,client_id) select $cols,$u,'running','dv-sweep-$u' from ai_cube_runs where id=$src"; done
sys=$(my "select system_app_id from ai_cube_runs where id=$src"); my "update ai_cube_systems set lease_expires_at=now()-interval 1 hour where company_id=11 and system_app_id=$sys"
echo "造好：系统 $sys，$(my "select group_concat(concat(user_id,':',status)) from ai_cube_runs where client_id like 'dv-sweep-%'")"
cd $D/app/ai-service && php artisan ai:cube-prune --sweep; echo "rc=$?"
r=$(my "select group_concat(concat(user_id,':',status) order by user_id) from ai_cube_runs where client_id like 'dv-sweep-%'"); echo "之后：$r"
[[ $r == "101:running,105:stopped" ]] && echo "结果对：没权限的 105 被停，超管 101 不动" || echo "结果不对"
my "delete from ai_cube_runs where client_id like 'dv-sweep-%'"; echo "造的两条已删：剩 $(my "select count(*) from ai_cube_runs where client_id like 'dv-sweep-%'")"
