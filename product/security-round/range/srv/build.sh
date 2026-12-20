#!/usr/bin/env bash
# root 跑：把 src_in（被测代码）放进 app/，补依赖（从开发服务器线上目录按文件复制，绝不硬链接、绝不带 .env），改写写死的端口和路径
. "$(dirname "$0")/lib.sh"; set -e
S=$D/src_in; L=/opt/jdy2
[[ -d $S/newcube/backend && -d $S/billing-service ]] || { echo "src_in 里没有代码"; exit 1; }
mkdir -p "$A" "$RUN" "$LOGS"
# 1) 代码（保留 .env、依赖、运行数据）
rsync -rlt --delete --exclude '.env' --exclude '.env.*' --exclude 'vendor' --exclude 'node_modules' --exclude '/*/storage' --exclude '/newcube/backend/storage' --exclude '/newcube/services/*/storage' \
  --exclude 'bootstrap/cache' --exclude 'public/storage' --exclude '/crontab' --exclude '/qrstudio' --exclude '/vueweb' --exclude '/mobile-h5' --exclude '/vueweb-dist' --exclude '/mobile-h5-dist' --exclude '/overlay' --exclude '/survey-service/h5/dist' --exclude '/jianji/apps/*/dist' --exclude '/jianji/package-lock.json' \
  --exclude '/run' --exclude '/logs' --exclude '/site-publish' --exclude '/jianji-data' --exclude '/log-chain' --exclude '/jdy2.conf' --exclude '/mosquitto' --exclude '/keys' "$S"/ "$A"/
# 2) 依赖
vend() { local d=$3 src=$L/$3/vendor
  [[ -d $A/$d ]] || { echo "没有 $d"; return 0; }
  if [[ ! -d $A/$d/vendor ]]; then
    [[ -d $src && -f $src/autoload.php ]] || src=$L/newcube/services/rules-service/vendor      # metadata / orchestration 线上没装依赖，借同框架的
    cp -a "$src" "$A/$d/vendor"
  fi
  if [[ $d == newcube/* || -e $A/$d/vendor/newcube ]]; then
    local pk=$A/newcube/packages/nacos-laravel-support; [[ $d == ai-service ]] && pk=$A/ai-service/packages/nacos-laravel-support
    rm -rf "${A:?}/$d/vendor/newcube/nacos-laravel-support"; mkdir -p "$A/$d/vendor/newcube"; ln -s "$pk" "$A/$d/vendor/newcube/nacos-laravel-support"
  fi
  [[ ! -d $A/$d/vendor/jdy2/tenant-kit ]] || { rm -rf "${A:?}/$d/vendor/jdy2/tenant-kit"; cp -a "$A/packages/jdy-tenant-kit" "$A/$d/vendor/jdy2/tenant-kit"; }
  mkdir -p "$A/$d"/storage/{logs,app/public,app/private,framework/{cache/data,views,sessions}} "$A/$d/bootstrap/cache"; rm -f "$A/$d"/bootstrap/cache/*.php
}
CB=vend each
# 代码自带的 storage 里需要的文件（.gitignore 以外）按缺补
for l in "${SVCS[@]}"; do set -- $l; [[ -d $S/$3/storage ]] && rsync -rlt --ignore-existing "$S/$3/storage/" "$A/$3/storage/"; done
for d in newcube/backend newcube/services/oss-service; do rm -rf "${A:?}/$d/public/storage"; ln -s "$A/$d/storage/app/public" "$A/$d/public/storage"; done
# 2b) 二维码程序和问卷页面跟着版本走，不从 /opt/jdy2 现取。R18 起用发布负责人出的；R16、R17 用靶场最早留下的那份旧零件（二维码程序核对过指纹）
VER=$(cat "$D/src_in.ver" 2>/dev/null || cut -d' ' -f1 "$S/VERSION"); OLD=$D/ver/old-parts; REF=/srv/jdy-work/RG/ver/old-parts
if [[ ! -f $OLD/qrstudio.jar ]]; then
  src=; [[ ! -f $A/qrstudio/current.jar ]] || [[ $(md5sum < "$A/qrstudio/current.jar" | cut -c1-32) != fd7043d934997cdf66a66ccb93cfd66f ]] || src=1
  if [[ -n $src && -f $A/survey-service/h5/dist/index.html ]]; then mkdir -p "$OLD.t"; cp -f "$A/qrstudio/current.jar" "$OLD.t/qrstudio.jar"; cp -a "$A/survey-service/h5/dist" "$OLD.t/survey-h5"; mv "$OLD.t" "$OLD"; elif [[ -f $REF/qrstudio.jar && $REF != "$OLD" ]]; then mkdir -p "$D/ver"; cp -a "$REF" "$OLD"; fi; fi
case $VER in R16|R17) QJ=$OLD/qrstudio.jar; SH=$OLD/survey-h5;; *) v=${VER#R}; QJ=/srv/jdy-work/$VER/qrstudio-r${v,,}.jar; SH=$S/survey-service/h5/dist;; esac
[[ -f $QJ && -f $SH/index.html ]] || { echo "$VER 缺二维码程序 $QJ 或问卷页面 $SH，不拿别的版本顶替，停下"; exit 1; }
# 3) 非 Laravel：消息中心、二维码、帧印、前端静态、页面构建工具链（都不带口令文件）
if [[ ! -d $A/crontab/apps ]]; then
  rsync -rlt --exclude .git --exclude configs/db.php --exclude mqtt/config.php --exclude 'configs/jdy2_*_config.php' --exclude runtime --exclude upload --exclude crontab "$L/crontab/" "$A/crontab/"
fi
mkdir -p "$A"/crontab/{runtime,upload,crontab} "$A/qrstudio/conf"
# 消息中心：先还原成没打这一版补丁的样子，再打被测版本自己带的补丁（和发布脚本 crontab.sh 一样只打 apply-patches.php）
CB0=$D/ver/crontab-base; [[ -d $CB0 ]] || { mkdir -p "$CB0.t"; rsync -rlt --exclude runtime --exclude upload --exclude /crontab --exclude configs/db.php --exclude mqtt/config.php --exclude 'configs/jdy2_*_config.php' "$A/crontab/" "$CB0.t/"; mv "$CB0.t" "$CB0"; }
rsync -rlt "$CB0/" "$A/crontab/"; chown -Rh nobody:nogroup "$A/crontab" "$S/server/crontab-patches"; [[ ! -f $S/server/crontab-patches/apply-patches.php ]] || JDY_MEM=1G JDY_TIMEOUT=600 jdy-safe-run "$R" "php $S/server/crontab-patches/apply-patches.php $A/crontab" > "$LOGS/crontab-patch.log" 2>&1 || { tail -5 "$LOGS/crontab-patch.log"; echo "消息中心补丁打不上"; exit 1; }
cp -f "$QJ" "$A/qrstudio/current.jar"; rsync -rlt --exclude config.local.js "$L/qrstudio/frontend" "$A/qrstudio/"
[[ -d $A/jianji/node_modules ]] || cp -a $L/jianji/node_modules "$A/jianji/node_modules"
for x in server web; do rsync -rlt --delete "$L/jianji/apps/$x/dist" "$A/jianji/apps/$x/"; done
mkdir -p "$A"/jianji-data/data/{assets,outputs,tmp,cache}; rsync -rlt $L/jianji-data/fonts "$A/jianji-data/"
# 前端用版本目录里的产物；构建时的占位域名换成靶场入口，正式站域名一律换成不存在的域名
for x in vueweb mobile-h5; do mkdir -p "$A/$x/dist"; rsync -rlt --delete "$S/$x-dist/" "$A/$x/dist/"; { grep -rlE 'https://r1[0-9]\.example|https?://[a-z0-9.-]*jdyclouds\.com' "$A/$x/dist" || true; } | xargs -r sed -i -E "s#https://r1[0-9]\.example#http://127.0.0.1:$(P 5174)#g; s#https?://[a-z0-9.-]*jdyclouds\.com#https://range.invalid#g"; done
mkdir -p "$A/survey-service/h5/dist"; rsync -rlt --delete "$SH/" "$A/survey-service/h5/dist/"; printf '%s %s\n' "$(md5sum < "$QJ" | cut -c1-32)" "$(md5sum < "$SH/index.html" | cut -c1-32)" > "$RUN/parts.md5"
[[ -d $A/page-service/toolchain/node_modules ]] || cp -a $L/page-service/toolchain/node_modules "$A/page-service/toolchain/" 2>/dev/null || echo "页面构建工具链没有 node_modules"
mkdir -p "$A"/{bin,run/ops,run/logtail,run/config-probe,logs,site-publish,log-chain/{anchors,archive},keys}; rsync -rlt "$A/server/" "$A/bin/" 2>/dev/null || true
# 4) 写死的本机端口 / 路径改成靶场自己的：防止任何一个默认值连到开发服务器线上服务（上线模板的默认端口都在这个表里）
cat > "$RUN/ports.sed" <<X
s#/opt/jdy2#$A#g
X
for p in 8081 8082 5174 27017 $(seq 9201 9240) 9301; do echo "s#(127\.0\.0\.1|localhost|\[::1\]):$p([^0-9]|\$)#\1:$(P $p)\2#g" >> "$RUN/ports.sed"; done
( cd "$A"; grep -rlIE '/opt/jdy2|(127\.0\.0\.1|localhost|\[::1\]):(808[12]|5174|27017|92[0-9][0-9]|9301)' --exclude-dir=vendor --exclude-dir=node_modules --exclude-dir=storage --exclude-dir=tests --exclude-dir=vueweb --exclude-dir=mobile-h5 --exclude-dir=run --exclude-dir=logs --exclude=.env \
   newcube *-service packages crontab bin jianji/apps/server/dist 2>/dev/null | xargs -r sed -i -E -f "$RUN/ports.sed" )
left=$(find "$A" -maxdepth 7 -type l -lname '/opt/*' | head -3); [[ -z "$left" ]] || { echo "还有软链指向线上目录：$left"; exit 1; }
chown -RPh nobody:nogroup "$D"
echo "代码就绪：$(du -sh "$A" | cut -f1)"
