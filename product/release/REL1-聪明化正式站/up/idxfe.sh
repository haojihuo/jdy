cd /root
for d in jdy2-preaimouse-20261216 jdy2-preXA-20261216-225004 jdy2-preAI1-20261217-1251 jdy2-preEnter-20261217-0348 jdy2-prePLAN-20261217-054010 jdy2-prePLANFE-20261217-073021 jdy2-preN111-20261217-080918 jdy2-preR3-20261217-104012 jdy2-R3-stage-20261217 jdy2-prePT-20261217-104509 pt-fe-stage jdy2-preR1FE-20261217-111241 jdy2-preR1FE-20261217-121221 jdy2-preR3bFE-20261217-114729 jdy2-R3b-stage jdy2-prePT3fe-20261217-113258 jdy2-preCOST-20261217-224352 jdy2-preR4-20261217-104245 jdy2-preR4b-20261217-122001 jdy2-preMERGEFE-20261217-121717 jdy2-MERGE-stage jdy2-preF2FE-20261217-134918 jdy2-F2-stage jdy2-preF3FE-20261217-143035 jdy2-F3-stage jdy2-preF4FE-20261218-000722 jdy2-F4-stage jdy2-R1-stage-20261217; do
 [ -d $d ] || continue
 n=$(echo $d | sed -E 's/jdy2-(pre)?//; s/-?(stage)?-?2026121[0-9].*//; s/-stage$//')
 { find $d -type f ! -path '*/dist*' ! -path '*node_modules*' 2>/dev/null
   find $d -maxdepth 2 -type f \( -name '*.txt' -o -name '*.patch' -o -name '*.sh' \) -size -3M 2>/dev/null | xargs cat 2>/dev/null
   for t in $(find $d -maxdepth 3 -type f \( -name '*.tgz' -o -name '*.tar' \) ! -name '*dist*' ! -name 'dirs.tgz' ! -name 'tests.tgz' -size -60M 2>/dev/null); do tar tf $t 2>/dev/null; done
 } | grep -oE '(components|jdy2|service|views|utils|store|router|layouts|locales|typings|features)/[A-Za-z0-9_./@-]+\.(vue|ts|scss|css)' | sort -u | sed "s#^#$n\t#"
done
