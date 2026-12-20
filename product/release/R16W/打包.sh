#!/usr/bin/env bash
# 打包.sh <R16 正式站产物目录> <热修产物目录> <SDK 目录>：只装有变化的文件
set -euo pipefail; export LC_ALL=C; cd "$(dirname "$0")"; old=$1 new=$2 sdk=$3; W=${R16W_WORK:-$HOME/.jdy2-r16w}; mkdir -p -m 700 "$W"; P=$(mktemp -d "$W/pk.XXXXXX")
[[ "$(md5 -q "$sdk/web-office-sdk-solution.es.js")" == 0cc57d6a06c1ea820973859be9bd1209 && "$(md5 -q "$sdk/web-office-sdk-solution.es.d.ts")" == 9079b29271fa3c7508e7149b993493a7 ]] || { echo 编辑器文件不对; exit 1; }
l() { (cd "$1"; find . -type f ! -name .DS_Store | sort | while read -r f; do echo "$(md5 -q "$f")  $f"; done); }
l "$old" > "$P/old.md5"; l "$new" > "$P/new.md5"; comm -13 <(sort "$P/old.md5") <(sort "$P/new.md5") | cut -c35- > "$P/../delta"; COPYFILE_DISABLE=1 tar --no-xattrs --no-mac-metadata -czf "$P/dist.tgz" --uid 0 --gid 0 -C "$new" -T "$P/../delta"
for k in old new; do grep -o 'index-[A-Za-z0-9_-]*\.js' "${!k}/index.html" | head -1 > "$P/index.$k"; done
ls "$new/assets" | grep '^web-office-sdk-solution' > "$P/sdkname"; (cd "$new/assets"; grep -lF "$(cat "$P/sdkname")" index-*.js) > "$P/pagename"; [[ $(wc -l < "$P/sdkname") -eq 1 && $(wc -l < "$P/pagename") -eq 1 ]] || { echo 产物里没有编辑器文件; exit 1; }
mkdir "$P/sdk"; cp "$sdk"/* "$P/sdk/"; cp fe.sh "$P/"; (cd "$P"; find . -type f ! -name sums | sort | while read -r f; do echo "$(md5 -q "$f")  $f"; done > "$P/sums")
COPYFILE_DISABLE=1 tar --no-xattrs --no-mac-metadata -czf "$W/r16w.tgz" --uid 0 --gid 0 -C "$P" .; md5 -q "$W/r16w.tgz" > 包.md5; echo "包 $(cat 包.md5)，变化 $(wc -l < "$W/delta") 个文件，$(wc -c < "$W/r16w.tgz") 字节；旧 $(cat "$P/index.old") 新 $(cat "$P/index.new") 页面 $(cat "$P/pagename") 编辑器 $(cat "$P/sdkname")"
