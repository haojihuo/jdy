#!/usr/bin/env bash
# company_id=1 撞上了 PLATFORM_COMPANY_ID=1（平台公司不参与套餐）。把 1 号改名为平台公司，再让 06 重新建一个普通租户。
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
DB=${DB_PREFIX}newcube_company; guard_db "$DB"
mysql_root -e "UPDATE $DB.companies SET name='津点云平台（jdy2）', code='PLATFORM' WHERE id=1 AND code='UNLIMITED-JDY2'"
mysql_root -e "SELECT id,name,code,plan_id,status FROM $DB.companies"
(cd "$JDY2_BE/services/company-service" && php artisan optimize:clear >/dev/null)
