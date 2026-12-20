cd /root
emit(){ grep -oE '(app|config|database|routes|resources|bootstrap)/[A-Za-z0-9_./-]+\.(php|json|csv|py)' | sort -u | sed "s#^#$1\t#"; }
for b in bak bak2 bak3; do cat jdy2-preaimouse-20261216/$b/had jdy2-preaimouse-20261216/$b/new | grep ai-service/ | sed 's#.*ai-service/##' | emit aimouse-$b; done
cat jdy2-prePT-20261217-104509/ai-files.txt | emit PT1
grep '^ai-service/' jdy2-prePT2-20261217-111412/files.txt | sed 's#^ai-service/##' | emit PT2
cat jdy2-MERGE-stage/merge-new.txt jdy2-MERGE-stage/merge-mod.txt | emit MERGE
for d in jdy2-preXA-20261216-225004 jdy2-preAI1-20261217-1251 jdy2-preAI2-20261217-1317 jdy2-preAI3-20261217-0457 jdy2-prePLAN-20261217-054010 jdy2-preD5-20261217-055714 jdy2-prePLANSEC-20261217-061806 jdy2-prePLANTRIAL-20261217-071124 jdy2-preN111-20261217-080918 jdy2-preR1-20261217-103942 jdy2-preR3-20261217-104012 jdy2-preR3b-20261217-111157 jdy2-prePT3-20261217-112531 jdy2-preCOST-20261217-224352 jdy2-preR4-20261217-104245 jdy2-preR4b-20261217-122001 jdy2-preR1b-20261217-120525 jdy2-preR1c-20261217-121603 jdy2-preR1d-20261217-123924 jdy2-preR1M-20261217-112735 jdy2-preR1M-20261217-115714 jdy2-preFIX18-20261217-131506 jdy2-preF2-20261217-134909 jdy2-preF3-20261217-143026 jdy2-preF4-20261218-000714 jdy2-preF5-20261218-015550 jdy2-preF5b-20261218-020251 jdy2-preF5c-20261218-021919 jdy2-R1-stage-20261217 jdy2-R1b-stage-20261217 jdy2-R1d-stage-20261217 jdy2-R3-stage-20261217 jdy2-R3b-stage jdy2-AI3-stage-20261217-0457 jdy2-PLAN-stage-20261217 jdy2-N111-stage-20261217; do
  [ -d $d ] || continue
  n=$(echo $d | sed -E 's/jdy2-(pre)?//; s/-?(stage)?-?2026121[0-9].*//; s/-stage$//')
  { find $d -type f ! -name '*.sql*' ! -path '*dist*' ! -path '*vueweb*' 2>/dev/null | grep -E 'ai-service|/app/|/config/|/routes/|/database/|/resources/' | grep -v -E 'billing-service|company-service|survey-service|page-service|workflow-service|site-service|docgen|forms-service|newcube'
    find $d -maxdepth 2 -type f -name '*.txt' -size -1M 2>/dev/null | xargs cat 2>/dev/null | grep -v -E 'billing-service|company-service|survey-service|page-service|workflow-service|site-service|docgen|forms-service|newcube|vueweb'
    for t in $(find $d -maxdepth 3 -type f \( -name '*.tgz' -o -name '*.tar' \) ! -name '*dist*' ! -name 'tests.tgz' -size -50M 2>/dev/null); do tar tf $t 2>/dev/null | grep -v -E 'billing-service|company-service|survey-service|page-service|workflow-service|site-service|docgen|forms-service|newcube|vueweb'; done
  } | sed -E 's#.*ai-service/##' | emit $n
done
