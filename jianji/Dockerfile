# ---------- 构建 ----------
FROM node:22-bookworm-slim AS build
WORKDIR /app
COPY package.json ./
COPY packages/engine/package.json packages/engine/
COPY apps/server/package.json apps/server/
COPY apps/web/package.json apps/web/
RUN npm install --no-audit --no-fund --loglevel=error
COPY tsconfig.base.json ./
COPY packages ./packages
COPY apps ./apps
RUN npm run build

# ---------- 运行 ----------
FROM node:22-bookworm-slim
RUN apt-get update \
 && apt-get install -y --no-install-recommends ffmpeg tini ca-certificates \
 && rm -rf /var/lib/apt/lists/*
WORKDIR /app
# 只有 Skia 原生模块需要单独安装，其余依赖已打包进 dist/main.cjs
RUN echo '{"name":"zhenyin-runtime","private":true}' > package.json \
 && npm install --no-audit --no-fund --loglevel=error @napi-rs/canvas@0.1.56 \
 && npm cache clean --force
COPY --from=build /app/apps/server/dist ./dist
COPY --from=build /app/apps/web/dist ./web
COPY fonts ./fonts
RUN useradd -r -u 10001 -s /usr/sbin/nologin zhenyin && mkdir -p /data && chown zhenyin /data
USER zhenyin
ENV NODE_ENV=production WEB_DIR=/app/web FONTS_DIR=/app/fonts DATA_DIR=/data PORT=5174
EXPOSE 5174
ENTRYPOINT ["/usr/bin/tini", "--"]
CMD ["node", "--enable-source-maps", "dist/main.cjs"]
