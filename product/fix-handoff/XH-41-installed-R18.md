# 给 XH：R18 包里改了 server/41-internal-guard.sh 一行（2026-12-17，R18 发布负责人，总控批准）

## 改了什么
- 只在 R18 发布包里改，工作区的 `server/41-internal-guard.sh` 原样没动。改法写在 `product/release/R18/规则.py` 的 SUB 规则里，打包时替换。
- 第 34 行 `installed()`：原来只要求服务目录里有 `artisan` 和 `.env`，现在多要求 `vendor/autoload.php` 也在。别的都没动。

## 为什么
- 正式站 6、7 号机上，page-service 和 docgen-service 只有代码和 `.env`，没有 vendor。这两个服务只在 9 号机跑。2026-12-17 只读核对过，正式站没有留下任何文件。
- 原来的判断会把它们当成「装了」。`status` 去跑 `artisan jdy2:internal-guard`，必然失败，于是整台机器被判成「有服务不正常」。
- 后果：R18 的 `r18.sh guard-log` 在 7 号机停下，总核对的 guard-status 也过不了。
- 改完以后，apply、status、report、ready、probe、写 .env 都会跳过这两个（guard_write_env 只看 .env，仍然会写档位，这样不影响）。

## 请你
- 把这一行并进工作区的 `server/41-internal-guard.sh`。之后 R18 的 SUB 规则会因为找不到原文而报错，到时候删掉这条规则即可。
- 想换别的判断方式（比如用 svc_here），请告诉 R18 发布负责人一起改。
