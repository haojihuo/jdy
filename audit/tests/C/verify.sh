#!/bin/bash
# C 包验收：在 /tmp/jdy2-fix-C 里从干净上游重新叠 overlay、打两遍补丁、语法检查、跑冒烟
cd /tmp/jdy2-fix-C || exit 1
rsync -a overlay/newcube/ newcube/ && rsync -a overlay/vueweb/ vueweb/
node --check overlay/patch-upstream.mjs || exit 1
for f in overlay/patches.d/*.mjs; do node --check "$f" || echo "CHECK FAIL $f"; done
node overlay/patch-upstream.mjs --newcube newcube --vueweb vueweb > patch-1.log 2>&1; echo "patch run1 exit=$? $(tail -1 patch-1.log)"
node overlay/patch-upstream.mjs --newcube newcube --vueweb vueweb > patch-2.log 2>&1; echo "patch run2 exit=$? $(tail -1 patch-2.log)"
echo "C 第一遍：$(sed -n '/30-forms-workflow/,/40-dataplane/p' patch-1.log | grep -c '已打上') 处新打；第二遍：$(sed -n '/30-forms-workflow/,/40-dataplane/p' patch-2.log | grep -c '已打过') 处已打过、$(sed -n '/30-forms-workflow/,/40-dataplane/p' patch-2.log | grep -c '已打上') 处新打"
{ find overlay/newcube/services/forms-service overlay/newcube/services/workflow-service -name '*.php' | sed 's|^overlay/||'
  ls overlay/newcube/backend/app/Http/Middleware/Jdy2Forms*.php overlay/newcube/backend/app/Http/Middleware/Jdy2Approval*.php overlay/newcube/backend/app/Providers/Jdy2FormsGuardServiceProvider.php | sed 's|^overlay/||'
  sed -n '/30-forms-workflow/,/40-dataplane/p' patch-1.log | grep -o 'newcube/[^ （]*\.php'; } | sort -u > c-files.txt
echo "php -l：$(wc -l < c-files.txt) 个文件，有问题的：$(xargs -n1 php -l < c-files.txt 2>&1 | grep -vc '^No syntax errors')"
xargs -n1 php -l < c-files.txt 2>&1 | grep -v '^No syntax errors'
F=newcube/services/forms-service/app/Domain/Forms/FormInstanceService.php
W=newcube/services/workflow-service/app/Domain/Workflow/Runtime/ApprovalRuntimeService.php
echo "原有 marker：docgen(param)=$(grep -c 'jdy2-overlay: docgen readonly mode (param)' $F) docgen(use)=$(grep -c 'jdy2-overlay: docgen readonly mode (use)' $F) initiator=$(grep -c 'jdy2-overlay: initiator editable fields' $W)"
for d in backend services/forms-service services/workflow-service; do mkdir -p newcube/$d/bootstrap/cache newcube/$d/storage/framework/{cache,views,sessions} newcube/$d/storage/logs; done
run() { (cd "$1" && php /tmp/jdy2-fix-C/smoke/$2.php "$PWD" > /tmp/jdy2-fix-C/smoke-$2.log 2>&1; echo "smoke $2 exit=$? $(grep '^RESULT' /tmp/jdy2-fix-C/smoke-$2.log)"; grep -v '^  ok\|testing\.\(WARNING\|INFO\|NOTICE\)' /tmp/jdy2-fix-C/smoke-$2.log | grep -v '^\[.*\] [^F]' | grep 'FAIL\|rror\|xception' | cut -c1-900 | head -12); }
run newcube/services/forms-service forms
run newcube/services/workflow-service workflow
run newcube/backend gateway
if [ -S /tmp/jdy2-fix-C/my/run/s.sock ]; then
  mysql --no-defaults -uroot -S /tmp/jdy2-fix-C/my/run/s.sock -e 'drop database if exists company_1; drop database if exists smoke; create database smoke;'
  mongosh --quiet --port 37017 --eval 'db.getSiblingDB("company_1").dropDatabase().ok' >/dev/null
  run newcube/services/forms-service forms-e2e
  [ -f smoke/workflow-e2e.php ] && run newcube/services/workflow-service workflow-e2e
fi
