#!/usr/bin/env bash
# 在 jdy-safe-run DV 里实测：真用户服务里把账号停用（user_companies.member_status=frozen）后，ai:cube-prune --sweep 停掉他的搭建
# 用超管 101（权限完整，停用前巡查不停）；复制 1-three 的搭建造一条「在跑」的记录、执行权过期
# 先巡查一次（权限还在，不该停）→ 停用 → 再巡查（该停）→ 恢复 active、删掉造的记录
set -uo pipefail; D=/srv/jdy-work/DV; set -a; . $D/run/db.env; set +a
my() { MYSQL_PWD=$DB_PASSWORD mysql -h127.0.0.1 -u"$DB_USERNAME" -N "wrap_DV_$1" -e "$2"; }
# 企业 11 的授权名单可能为空（按默认规则走），所以逐个试企业 11 的在职非超管，停用前巡查后仍在跑的才是「权限完整」的人
# 别的人都没有这个系统的搭建范围（停用前巡查就会被停），所以用发起这次搭建的超管 101：巡查对停用账号不看级别，超管也停
cands=101
echo "试的人：$cands"
src=$(my newcube_ai "select id from ai_cube_runs where company_id=11 and user_id=101 order by id desc limit 1"); sys=$(my newcube_ai "select system_app_id from ai_cube_runs where id=$src")
cols=$(my newcube_ai "select group_concat(column_name order by ordinal_position) from information_schema.columns where table_schema='wrap_DV_newcube_ai' and table_name='ai_cube_runs' and column_name not in ('id','user_id','status','client_id','finished_at')")
U=; for u in $cands; do lv=$(my newcube_users "select concat(permission_level,'/',member_status) from user_companies where company_id=11 and user_id=$u"); [[ $lv != */active ]] && continue
  my newcube_ai "delete from ai_cube_runs where client_id='dv-frozen'; insert into ai_cube_runs ($cols,user_id,status,client_id) select $cols,$u,'running','dv-frozen' from ai_cube_runs where id=$src"
  my newcube_ai "update ai_cube_systems set lease_expires_at=now()-interval 1 hour where company_id=11 and system_app_id=$sys"
  (cd $D/app/ai-service && php artisan ai:cube-prune --sweep >/dev/null); st=$(my newcube_ai "select status from ai_cube_runs where client_id='dv-frozen'")
  echo "试 $u（$lv）：停用前巡查后 $st"; [[ $st == running ]] && { U=$u; break; }; done
[[ -n $U ]] || { my newcube_ai "delete from ai_cube_runs where client_id='dv-frozen'"; echo "找不到权限完整的人"; exit 1; }
my newcube_users "update user_companies set member_status='frozen' where company_id=11 and user_id=$U"; echo "已停用 $U：$(my newcube_users "select member_status from user_companies where company_id=11 and user_id=$U")"
(cd $D/app/ai-service && php artisan ai:cube-prune --sweep); st=$(my newcube_ai "select status from ai_cube_runs where client_id='dv-frozen'"); echo "停用后巡查：$st"
my newcube_users "update user_companies set member_status='active' where company_id=11 and user_id=$U"; my newcube_ai "delete from ai_cube_runs where client_id='dv-frozen'"
echo "已恢复 $U：$(my newcube_users "select member_status from user_companies where company_id=11 and user_id=$U")；造的记录剩 $(my newcube_ai "select count(*) from ai_cube_runs where client_id='dv-frozen'")"
[[ $st == stopped ]] && echo "结果对" || { echo "结果不对"; exit 1; }
