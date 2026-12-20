cd /root
for d in $(ls -d jdy2-pre*-2026121[6-8]* jdy2-pre*-20261217-* jdy2-preaimouse-20261216 jdy2-preXA-* pt-stage pt2-stage pt3-stage jdy2-*-stage* 2>/dev/null | sort -u) /opt/jdy2/backup/docgen-pre-r2draft-20261217 /opt/jdy2/backup/docgen-pre-dg1-20261217-234325; do
  [ -d "$d" ] || continue
  { find "$d" -type f ! -name '*.sql*' 2>/dev/null
    find "$d" -maxdepth 3 -type f \( -name '*.txt' -o -name '*.sh' \) -size -2M -exec cat {} + 2>/dev/null
    for t in $(find "$d" -maxdepth 3 -type f \( -name '*.tgz' -o -name '*.tar' -o -name '*.tar.gz' \) -size -200M ! -name '*dist*' 2>/dev/null); do tar tf "$t" 2>/dev/null; done
  } | grep -oE '(app|config|database|routes|resources|bootstrap|tests)/[A-Za-z0-9_./-]+\.(php|json|csv|py)' | sort -u | sed "s#^#$(basename $d)\t#"
done
