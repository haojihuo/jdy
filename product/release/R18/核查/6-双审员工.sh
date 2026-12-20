# 在数据库机上跑，只读。平台员工名单：只出编号和状态，不出姓名、手机号。「同名组」相同的几行可能是同一个人登记了两次，要人工核
set -uo pipefail; q() { mysql -N -B --init-command='SET SESSION TRANSACTION READ ONLY' -e "$1"; }
echo "## 平台员工（员工编号 账号编号 状态 到期 同名组）"
q "SELECT s.id, s.linked_user_id, s.status, IFNULL(s.expires_at,'-'), IF(COUNT(*) OVER (PARTITION BY TRIM(s.name))>1, DENSE_RANK() OVER (ORDER BY TRIM(s.name)), '-') FROM jdy2_ops.ops_staff s ORDER BY s.id" || echo "查不了，不能当成没有"
echo "## 能审核的员工数（少于 2 就不能发）"
q "SELECT COUNT(*) FROM jdy2_ops.ops_staff WHERE status='active' AND (expires_at IS NULL OR expires_at>NOW())" || echo "查不了，不能当成没有"
