# 旧回单从公开目录搬到私有目录：receipt.sh count | go | back。只在对外提供 oss 的那台跑（多机是第一台应用机）。清单放 run/r18-receipt/（0700），里面有路径，不打印
source "$(dirname "$0")/common.sh"; S=$J/newcube/services/oss-service; P=$J/run/r18-receipt; T=$X/tree/server/xd-receipt-private.php
bash -c 'source '"$J"'/bin/lib.sh; svc_here oss' r18 >/dev/null 2>&1 || { echo "$ME 不对外提供 oss，不在这台搬"; exit 1; }
U=$(stat -c %U "$S/storage"); as() { (cd "$S"; runuser -u "$U" -- php "$T" "$@" </dev/null); }
case "${1:?}" in
  count) as count;;
  go)
    [[ -f $B/ngx/on ]] || { echo "$ME nginx 还没换新，搬了以后回单打不开，停"; exit 1; }
    n=$(cd "$J/billing-service"; php "$X/guard.php" receipts </dev/null) || { echo "查不了充值单，停"; exit 1; }
    [[ $n == 0 ]] || { echo "还有 $n 笔充值单只有回单地址、没有文件编号，搬了平台就看不到，先补编号"; exit 1; }
    install -d -m 700 "$P"; chown "$U" "$P"; as count
    if [[ ! -f $B/receipt.tgz ]]; then (umask 077; cd "$S/storage/app/public"; find . -type f -path '*/billing-receipt/*' -print0 | tar czf "$B/receipt.tgz.t" --null -T -; mv "$B/receipt.tgz.t" "$B/receipt.tgz"); fi
    echo "原件已另存 $(tar tzf "$B/receipt.tgz" | wc -l) 个"
    as apply "$P/plan.jsonl" || { echo "有没搬成的，看上面的编号。已搬的正常可用；查清后再跑一次会接着做，或者 receipt-back"; exit 1; }
    [[ -s $P/plan.jsonl ]] || rm -f "$P/plan.jsonl"
    as count | tee "$B/receipt.out"; grep -q '公开目录里的回单=0' "$B/receipt.out" || { echo "公开目录里还有，停"; exit 1; }; echo "$ME 回单搬完。记得清 CDN 上 /storage/ 的缓存";;
  back)
    [[ -s $P/plan.jsonl ]] || { echo "$ME 回单没搬过"; exit 0; }
    as rollback "$P/plan.jsonl" || { echo "有没搬回去的，停"; exit 1; }; mv "$P/plan.jsonl" "$B/receipt-plan.$(date +%s)"; as count; echo "$ME 回单已搬回公开目录";;
  *) exit 2;;
esac
