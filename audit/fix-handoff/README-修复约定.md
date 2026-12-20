# 修复阶段补充约定（主管，2026-12-06）

覆盖 `audit/00-修复计划.md` 第 0 节里与此冲突的说法：

1. **仓库根是 git 仓库**，当前分支 `fix/audit-2026-12`。第 0 步已由主管完成（提交 a5172f2）：服务器上较新的 overlay 15 个文件、`apply-overlay.sh`、ai-service、docgen-service 的未提交改动已同步进仓库。H 包不用再做第 0 步。bridge-service 的 `AppServiceProvider.php` 以仓库为准（服务器那份是编码损坏的）。
2. **不要执行任何会改变 git 状态的命令**：不 commit、不 stash、不 checkout/switch、不 reset、不 add。主管在每个包完成后用 `git status` / `git diff` 对照白名单审核并代为提交。可以用 `git diff`、`git log`、`git show` 只读命令。
3. 9 个包同时在同一个工作区里改文件。**只改自己白名单里的文件**；发现必须改别人的文件，写进交接单，不要动手。
4. 服务器只用 `/tmp/jdy2-fix-<包代号>/`，用完删除；不得改 `/opt/jdy2`、`/etc`，不得重启服务、不得写库、不得运行 `server/*.sh`。
5. 交接单写 `audit/fix-handoff/<包代号>.md`，四段按计划第 0 节；再加第五段「每个 Z 编号的处理结果」：已修 / 只做缓解 / 未修（原因）。
6. 代码风格跟随所在文件；注释用中文、说清为什么；不写任何密钥值。
7. 返回给主管 ≤15 行：改动文件数、Z 编号处理统计、验收结果（跑了什么、是否通过）、需要主管协调的事。
