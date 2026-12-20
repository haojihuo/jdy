#!/usr/bin/env bash
# 16：二维码服务 qrstudio（Gitee jdy_ddjfb/qrstudio，Spring Boot 3.3 / JDK 17 / MySQL / Flyway）第二套实例
#     —— /opt/jdy2/qrstudio（git，origin=gitee main）；服务器上用仓库自带 mvnw（阿里云镜像）打 fat jar；
#        主库 jdy2_qrstudio；租户表落在已有的 jdy2_company_{cid}（上游写死前缀 company_，用 JDBC 模板 `jdy2_%s` 对齐，零改码）；
#        systemd jdy2-qrstudio.service（用户 jdy2-qr，127.0.0.1:9218）；
#        5174 站点 `location ^~ /qr/` 去前缀反代后端（短链 /qr/q/<code>、/qr/api/v1/**），`location ^~ /qrstudio/` 静态托管 iframe 前端。
#        鉴权走网关 POST /api/v1/external-auth/context（app-code qrstudio）+ GET /api/v1/auth/me，网关走 127.0.0.1:8081。
#     不改上游任何源码：配置全在 conf/（application-local.yml 由 spring.config.import 相对工作目录读取 + EnvironmentFile），
#     前端只写 gitignore 的 frontend/js/config.local.js。幂等；带 --update 时 fetch + reset --hard 后重新构建。
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
need_svc qrstudio   # jdy2-multihost: 二维码服务只有一份，在任务机上
[[ "$(id -u)" == 0 ]] || die "要 root"
load_conf
export HOME=/root

QR_ROOT=$JDY2_ROOT/qrstudio
QR_PORT=${JDY2_QRSTUDIO_PORT:-9218}
QR_DB=${DB_PREFIX}qrstudio
QR_USER=jdy2-qr
QR_BRANCH=main
QR_URL=https://gitee.com/jdy_ddjfb/qrstudio.git
QR_CONF=$QR_ROOT/conf
QR_JAR=$QR_ROOT/current.jar
QR_FRONT_ORIGINS=("$PUBLIC_BASE" "http://$PUBLIC_HOST:$FRONT_PORT")
guard_path "$QR_ROOT"; guard_db "$QR_DB"
[[ -f "$JDY2_GIT_CRED" ]] || die "缺 $JDY2_GIT_CRED"

grep -qE '^JDY2_QRSTUDIO_PORT=' "$JDY2_CONF" || printf 'JDY2_QRSTUDIO_PORT=%s\n' "$QR_PORT" >> "$JDY2_CONF"
grep -qE '^JDY2_QR_H5_ORIGIN=' "$JDY2_CONF" || printf '# 入口码扫码后 302 的移动 H5 站点（uniapp H5 构建，29-mobile-h5.sh 部署在 <公网地址>/m/）。\n# 留空 = 自动：配了域名（JDY2_DOMAIN）时取 JDY2_PUBLIC_BASE + /m；只有显式填了才用填的值\nJDY2_QR_H5_ORIGIN=\nJDY2_QR_H5_PATH=\n' >> "$JDY2_CONF"
load_conf

# 移动 H5 地址（E04 P-07）：jdy2.conf 没填时，有域名就按 29-mobile-h5.sh 的固定部署位置推导 <公网地址>/m，
# 不再要求人手配。单机 / 多机都一样：PUBLIC_BASE、PUBLIC_DOMAIN 来自同一份 jdy2.conf（lib.sh），与 qrstudio 跑在哪台机器无关。
# 没域名（只有 IP:5174）时不推导：H5 的接口基址跟着域名走，IP 入口扫码打开也用不了。
QR_H5_ORIGIN=${JDY2_QR_H5_ORIGIN:-}
QR_H5_PATH=${JDY2_QR_H5_PATH:-}
if [[ -z "$QR_H5_ORIGIN" && -n "${PUBLIC_DOMAIN:-}" && "$PUBLIC_BASE" == https://* ]]; then
  QR_H5_ORIGIN=$PUBLIC_BASE
  [[ -n "$QR_H5_PATH" ]] || QR_H5_PATH=/m
  log "移动 H5 地址未单独配置，按域名推导：$QR_H5_ORIGIN$QR_H5_PATH/"
elif [[ -z "$QR_H5_ORIGIN" ]]; then
  warn "移动 H5 地址为空（没配域名，也没填 JDY2_QR_H5_ORIGIN）：入口码扫码会提示「移动 H5 地址未配置」"
fi

# ---- 1. JDK 17（编译需要 javac → -devel；只装 headless 系列）-------------------------------------
if ! command -v javac >/dev/null 2>&1 || ! javac -version 2>&1 | grep '^javac 17' >/dev/null; then
  log "dnf install java-17-openjdk-devel（appstream）"
  if command -v dnf >/dev/null 2>&1; then
    dnf install -y -q java-17-openjdk-devel java-17-openjdk-headless >/dev/null 2>&1 || die "JDK 17 安装失败"
  else
    apt-get install -y -q openjdk-17-jdk-headless >/dev/null 2>&1 || die "JDK 17 安装失败"
  fi
fi
JAVA_HOME=$(dirname "$(dirname "$(readlink -f "$(command -v javac)")")"); export JAVA_HOME
log "JAVA_HOME=$JAVA_HOME  $(java -version 2>&1 | head -1)"

# ---- 2. 代码 ------------------------------------------------------------------------------------
GITC=(-c "credential.helper=store --file $JDY2_GIT_CRED" -c core.quotepath=false)
NEED_BUILD=0
if [[ -d "$QR_ROOT/.git" ]]; then
  if [[ "${1:-}" == "--update" ]]; then
    log "fetch $QR_ROOT"
    git -C "$QR_ROOT" "${GITC[@]}" fetch --depth 50 origin "$QR_BRANCH"
    before=$(git -C "$QR_ROOT" rev-parse HEAD)
    git -C "$QR_ROOT" reset -q --hard "origin/$QR_BRANCH"
    [[ "$before" != "$(git -C "$QR_ROOT" rev-parse HEAD)" ]] && NEED_BUILD=1
  fi
else
  log "clone $QR_URL → $QR_ROOT"
  git "${GITC[@]}" clone --depth 50 --branch "$QR_BRANCH" "$QR_URL" "$QR_ROOT"
  git -C "$QR_ROOT" config credential.helper "store --file $JDY2_GIT_CRED"
  git -C "$QR_ROOT" config core.quotepath false
  git -C "$QR_ROOT" config core.fileMode false
  NEED_BUILD=1
fi
HEAD=$(git -C "$QR_ROOT" rev-parse --short HEAD)
log "HEAD=$HEAD  origin/$QR_BRANCH=$(git -C "$QR_ROOT" rev-parse --short "origin/$QR_BRANCH")"
[[ -f "$QR_JAR" ]] || NEED_BUILD=1
[[ "${1:-}" == "--rebuild" ]] && NEED_BUILD=1

# ---- 3. 构建（mvnw + 阿里云镜像；仓库 / 发行版都放在 /opt/jdy2/qrstudio 下，不污染 /root）-------------
install -d -m 755 "$QR_CONF" "$QR_ROOT/.m2" "$QR_ROOT/.mvnw" "$QR_ROOT/releases"
cat > "$QR_CONF/settings.xml" <<'EOF'
<?xml version="1.0" encoding="UTF-8"?>
<!-- jdy2：Maven 走阿里云公共镜像（由 /opt/jdy2/bin/16-qrstudio.sh 生成） -->
<settings xmlns="http://maven.apache.org/SETTINGS/1.2.0">
  <mirrors>
    <mirror>
      <id>aliyun-public</id>
      <mirrorOf>central,spring-milestones,spring-snapshots,*</mirrorOf>
      <url>https://maven.aliyun.com/repository/public</url>
    </mirror>
  </mirrors>
</settings>
EOF
if (( NEED_BUILD )); then
  log "mvnw clean package -DskipTests（首次要下载 Maven 发行版 + 依赖，几分钟）"
  (
    cd "$QR_ROOT/backend"
    chmod +x mvnw
    export MVNW_REPOURL=https://maven.aliyun.com/repository/public
    export MAVEN_USER_HOME="$QR_ROOT/.mvnw"
    export MAVEN_OPTS="-Xmx1g -Dfile.encoding=UTF-8"
    ./mvnw -q -B -s "$QR_CONF/settings.xml" -Dmaven.repo.local="$QR_ROOT/.m2" -DskipTests clean package
  ) > "$JDY2_LOG/qrstudio-build.log" 2>&1 || { tail -40 "$JDY2_LOG/qrstudio-build.log"; die "构建失败，见 $JDY2_LOG/qrstudio-build.log"; }
  jar=$(ls -t "$QR_ROOT"/backend/target/qrstudio-*.jar 2>/dev/null | grep -v -- '-sources\|-javadoc\|\.original' | head -1)
  [[ -f "$jar" ]] || die "target 里没找到 qrstudio-*.jar"
  rel="$QR_ROOT/releases/qrstudio-$HEAD-$(date +%Y%m%d%H%M%S).jar"
  cp -f "$jar" "$rel"; ln -sfn "$rel" "$QR_JAR"
  ls -t "$QR_ROOT"/releases/*.jar | tail -n +4 | xargs -r rm -f     # 只留最近 3 个
  log "构建完成：$(du -h "$rel" | cut -f1)  → $QR_JAR"
else
  log "跳过构建（代码没变且 $QR_JAR 已存在；--rebuild 强制）"
fi

# ---- 4. 数据库 ----------------------------------------------------------------------------------
mysql_root -e "CREATE DATABASE IF NOT EXISTS \`$QR_DB\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
mysql_root -e "GRANT ALL ON \`$QR_DB\`.* TO '$DB_USER'@'localhost'; GRANT ALL ON \`$QR_DB\`.* TO '$DB_USER'@'127.0.0.1'; FLUSH PRIVILEGES;" || true
log "库 $QR_DB 就绪（Flyway registry 迁移由服务启动时执行；租户表迁移到 ${TENANT_PREFIX}<cid>，首次访问该企业时执行）"

# ---- 5. 运行用户 / 配置 ---------------------------------------------------------------------------
id "$QR_USER" >/dev/null 2>&1 || useradd -r -M -s /sbin/nologin -d "$QR_ROOT" "$QR_USER"
JDBC_Q='useUnicode=true&characterEncoding=utf8&serverTimezone=Asia/Shanghai&allowPublicKeyRetrieval=true&useSSL=false'
cat > "$QR_CONF/qrstudio.env" <<EOF
# jdy2-qrstudio 环境变量（由 /opt/jdy2/bin/16-qrstudio.sh 生成；密码来自 /opt/jdy2/jdy2.conf）
JAVA_HOME=$JAVA_HOME
QR_DB_URL=jdbc:mysql://$(db_host):3306/$QR_DB?$JDBC_Q
QR_DB_USERNAME=$DB_USER
QR_DB_PASSWORD=$JDY2_DB_PASS
# 上游把租户库名写死为 company_{cid}（%s 处）；5174 的租户库叫 ${TENANT_PREFIX}{cid}，所以模板里前置 ${DB_PREFIX}
QR_TENANT_DB_URL_TEMPLATE=jdbc:mysql://$(db_host):3306/${DB_PREFIX}%s?$JDBC_Q
QR_TENANT_DB_USERNAME=$DB_USER
QR_TENANT_DB_PASSWORD=$JDY2_DB_PASS
QR_PUBLIC_BASE_URL=$PUBLIC_BASE/qr
QR_MOBILE_H5_ORIGIN=$QR_H5_ORIGIN
QR_MOBILE_H5_DEPLOY_PATH=$QR_H5_PATH
QR_CUBE_BASE_URL=$(svc_url gateway "$GW_PORT")
QR_CUBE_BEARER_TOKEN=
EOF
chown root:"$QR_USER" "$QR_CONF/qrstudio.env"; chmod 640 "$QR_CONF/qrstudio.env"
{
  cat <<EOF
# jdy2-qrstudio：spring.config.import 读工作目录下的 application-local.yml（由 16-qrstudio.sh 生成，别手改）
server:
  port: $QR_PORT
  address: 127.0.0.1
  # 不开 forward-headers-strategy：nginx 带的 X-Forwarded-Prefix: /qr 会让 Spring 把 /qr 当 contextPath，
  # 鉴权过滤器的白名单（/actuator/**、/q/**）就匹配不上 → 全部 401。对外绝对地址一律用 QR_PUBLIC_BASE_URL。
  shutdown: graceful
spring:
  lifecycle:
    timeout-per-shutdown-phase: 20s
qrstudio:
  cors:
    allowed-origins:
EOF
  for o in "${QR_FRONT_ORIGINS[@]}"; do echo "      - $o"; done
  cat <<EOF
  cube:
    enabled: true
  auth:
    enabled: true
    app-code: qrstudio
    required-permission: qrCodeSettings
    required-menu-route-key: basic-settings_qr-code
logging:
  level:
    root: INFO
    com.qrstudio: INFO
  file:
    name: $JDY2_LOG/qrstudio.log
  logback:
    rollingpolicy:
      max-file-size: 20MB
      max-history: 7
EOF
} > "$QR_CONF/application-local.yml"
chown root:"$QR_USER" "$QR_CONF/application-local.yml"; chmod 640 "$QR_CONF/application-local.yml"
install -d -m 755 "$JDY2_LOG"; touch "$JDY2_LOG/qrstudio.log"; chown "$QR_USER:$QR_USER" "$JDY2_LOG/qrstudio.log"
chmod a+rx "$QR_ROOT"; chmod -R a+rX "$QR_ROOT/frontend" "$QR_ROOT/releases"; chmod 700 "$QR_ROOT/.git"

# iframe 前端（静态，5174 站点 /qrstudio/ alias 托管）：只写 gitignore 的 config.local.js
{
  echo "// jdy2：由 /opt/jdy2/bin/16-qrstudio.sh 生成（gitignore）。接口走同域 /qr/api/v1；宿主只认 5174 的两个 Origin。"
  echo "export const config = {"
  echo "  apiBaseUrl: \"$PUBLIC_BASE/qr/api/v1\","
  echo "  hostAllowedOrigins: ["
  for i in "${!QR_FRONT_ORIGINS[@]}"; do sep=","; (( i == ${#QR_FRONT_ORIGINS[@]} - 1 )) && sep=""; echo "    \"${QR_FRONT_ORIGINS[$i]}\"$sep"; done
  echo "  ],"
  echo "  allowDevHostOrigins: false,"
  echo "  useMock: false,"
  echo "  treatAsLocal: false,"
  echo "  hostAuthWaitMs: 8000,"
  echo "  timeout: 15000"
  echo "};"
} > "$QR_ROOT/frontend/js/config.local.js"
chmod 644 "$QR_ROOT/frontend/js/config.local.js"

# ---- 6. systemd ---------------------------------------------------------------------------------
unit=/etc/systemd/system/jdy2-qrstudio.service; guard_path "$unit"
cat > "$unit" <<EOF
[Unit]
Description=jdy2 QRStudio (二维码服务，5174 第二套实例，127.0.0.1:$QR_PORT)
After=network.target mysqld.service
Wants=mysqld.service

[Service]
Type=simple
User=$QR_USER
Group=$QR_USER
WorkingDirectory=$QR_CONF
EnvironmentFile=$QR_CONF/qrstudio.env
ExecStart=$JAVA_HOME/bin/java -Xms256m -Xmx768m -XX:+UseG1GC -Dfile.encoding=UTF-8 -Duser.timezone=Asia/Shanghai -jar $QR_JAR
SuccessExitStatus=143
Restart=always
RestartSec=5
TimeoutStopSec=30
NoNewPrivileges=true
ProtectSystem=strict
ProtectHome=true
ReadWritePaths=$JDY2_LOG /tmp
PrivateTmp=true
LimitNOFILE=65536

[Install]
WantedBy=multi-user.target
EOF
systemctl daemon-reload
systemctl enable -q jdy2-qrstudio
systemctl restart jdy2-qrstudio
log "等待 /actuator/health …"
ok=0
for i in $(seq 1 90); do
  c=$(http_code "http://127.0.0.1:$QR_PORT/actuator/health" 3)
  [[ "$c" == 200 ]] && { ok=1; break; }
  systemctl is-active -q jdy2-qrstudio || break
  sleep 2
done
(( ok )) || { journalctl -u jdy2-qrstudio -n 30 --no-pager; tail -40 "$JDY2_LOG/qrstudio.log" 2>/dev/null; die "jdy2-qrstudio 没有健康起来"; }
log "jdy2-qrstudio：$(systemctl is-active jdy2-qrstudio)  health=$(curl -s -m 5 "http://127.0.0.1:$QR_PORT/actuator/health")"
log "registry 迁移：$(mysql_jdy2 -N "$QR_DB" -e 'select concat(count(*)," 条 flyway 记录, 表 ",(select count(*) from information_schema.tables where table_schema=database())) from flyway_schema_history' 2>/dev/null || echo '?')"

# ---- 7. 5174 站点入口 + 健康 ---------------------------------------------------------------------
if ! grep -q 'location \^~ /qr/' /etc/nginx/conf.d/jdy2-front.conf 2>/dev/null; then
  log "5174 站点还没有 /qr/ 入口，重跑 04-fpm-nginx.sh（幂等，只 reload）"
  bash "$JDY2_BIN/04-fpm-nginx.sh" | tail -3
fi
log "本机 /actuator/health=$(http_code "http://127.0.0.1:$QR_PORT/actuator/health")  经 5174：/qrstudio/index.html=$(http_code "http://127.0.0.1:$FRONT_PORT/qrstudio/index.html")  /qrstudio/js/config.local.js=$(http_code "http://127.0.0.1:$FRONT_PORT/qrstudio/js/config.local.js")  无 token /qr/api/v1/context 应 401=$(http_code "http://127.0.0.1:$FRONT_PORT/qr/api/v1/context")"
# 鉴权必须真的开着：不带 token 调上下文接口不是 401，说明配置没生效（auth.enabled 被关 / 白名单错了），不能带着这个状态上线
ctx=$(http_code "http://127.0.0.1:$QR_PORT/api/v1/context")
[[ "$ctx" == 401 ]] || die "二维码服务不带 token 调 /api/v1/context 返回 $ctx（应为 401）：鉴权没生效，检查 $QR_CONF/application-local.yml"
# 运维端点和说明文档不对公网开放（04 的 jdy2-00-security.conf）；这里只提醒，不拦
[[ "$(http_code "http://127.0.0.1:$FRONT_PORT/qr/actuator")" == 404 ]] || warn "公网入口还能访问 /qr/actuator：重跑 04-fpm-nginx.sh"
log "现网回归（只读）：gateway 8080 /up=$(http_code http://127.0.0.1:8080/up)  front 5173=$(http_code http://127.0.0.1:5173/)"
echo JDY2_16_DONE
