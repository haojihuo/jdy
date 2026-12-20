# MH1 的检查脚本

改了 `server/` 下的脚本以后重跑。都不需要真的多机，也不写 `/opt/jdy2`、`/etc`。

| 脚本 | 在哪跑 | 看什么 | 用法 |
|---|---|---|---|
| `jdy2-mh-libtest.sh` | 任意有 bash 的地方（Git Bash 里约 3 分钟，Linux 上几秒） | `lib.sh` 阶段 A：`bash -n`、服务在哪台、单机 / 三台 / 五台的取值、写错的配置会停 | `bash jdy2-mh-libtest.sh <server 目录>` |
| `jdy2-mh-libtest-b.sh` | 同上 | `lib.sh` 阶段 B：按角色的判断、定时任务归属、共用缓存、卫星机 | `bash jdy2-mh-libtest-b.sh <server 目录>` |
| `jdy2-mh-cltest.sh` | 同上 | `cluster.sh conf` 和 `cluster.conf` 的校验；`cluster.steps` 里的脚本都存在 | `bash jdy2-mh-cltest.sh <仓库目录>` |
| `jdy2-mh-clflow.sh`（带 `jdy2-mh-clflow-cases.sh`） | 同上（Git Bash 里约 20 分钟） | `cluster.sh` 各子命令在五台 / 三台 / 带卫星机时的先后顺序、失败时停在哪；ssh、git、curl 换成只记录的假命令 | `bash jdy2-mh-clflow.sh <仓库目录>` |
| `jdy-dev-mh-b-check.sh` | 开发服务器（root） | 单机下新旧脚本的输出逐字相同；各角色的 nginx 配置模拟渲染 + `nginx -t`；密钥分发、代码分发在临时目录里走一遍 | 见下 |

`jdy-dev-mh-b-check.sh` 要先把一个 tar 放到服务器的 `/tmp/jdy2-mh-b.tar`，里面是：`server/`（要检查的版本）、`server-base/`（对照的版本，这次是 `git archive 89939be server` 解出来改名）、`jdy2-mh-libtest.sh`、`jdy2-mh-libtest-b.sh`。它只写 `/root/jdy2-mh-b` 和 `/tmp/jdy2-mh-b`，开头会看有没有人在发布，有就不跑；输出里不带任何密钥的值。
