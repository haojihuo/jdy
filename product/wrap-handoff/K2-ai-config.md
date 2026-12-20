# K2 · 平台 AI 配置助手前端交接（2026-12-16）

状态：代码写完，已按契约 7.4 到 7.6 补齐。**没有正式构建、没有截图、没有联调**，开发服务器仍拒绝登录。
本机用系统自带的 JavaScript 引擎加别的项目里现成的 TypeScript 做过替代检查：单元测试 33 个全过（config-card 10、guide-files 9、guide-turn 14），guide-chat 的 13 个组件都能编译，简化的类型检查没有剩下真错误（组件模板里的类型没查到）。这不能代替正式检查。

## 改动文件（都在 overlay/vueweb/src）
- 新增 `service/api/ai-guide-config.ts`：确认卡、附件、审核接口；契约第 7 节以它的形状为准。
- 修改 `service/api/ai-guide.ts`：轮次多 `cards`、`attachments`，事件多 `card`，提问带 `attachment_ids`。
- `views/platform-manage/guide-chat/`
  - 修改：`index.vue`，`modules/` 下 `composer.vue`、`turn-message.vue`、`session-list.vue`、`use-guide-chat.ts`、`guide-turn.ts`
  - 新增：`modules/` 下 `config-card.ts`（状态和文案）、`config-card.vue`、`config-steps.vue`、`use-config-cards.ts`、`use-guide-files.ts`、`use-config-reviews.ts`、`review-drawer.vue`、`guide-verify.ts`、`use-draft.ts`、`use-file-drop.ts`、`config-card.test.ts`、`guide-files.ts`（附件读到什么程度的文案）、`file-notes.vue`、`guide-files.test.ts`
- 修改 `views/platform-manage/sys-guide/guide-routes.ts`：页面名改为「AI 配置助手」。
- 没有新补丁、迁移、配置键。沿用 99p-guide-fe.mjs。
- 复用：AI 工作台的附件卡和附件规则、平台双审组件、平台现有二次验证。

## 行为
- 例子、「我要改一下」「重新准备这一步」「想改回去」都只填进输入框，由用户自己发。
- 同意只交卡片编号和版本。提交时按钮锁住；超时或 5xx 只查结果，不再交第二次。
- 等审核时每 15 秒查一次，执行中每 2 秒查一次；页面切回来马上查。
- 当前对话写在地址 `?session=`；没发出的话存在这个标签页；附件和卡片以服务端为准。
- `?review=` 打开审核抽屉。通过要重新输入 6 位动态码，拒绝要写原因，自己提交的只能撤回。
- 审核列表返回 503 `GUIDE_CONFIG_DISABLED` 或 404 时，隐藏配置例子和审核入口，只留教程问答。
- 会话列表返回 403 时只显示「只有平台管理员能用」。菜单可见性仍由网关控制。

- 已撤回是终态：没有任何按钮，后面的步骤不能点，写「没有改动任何东西，想改请重新说一次」；有撤回原因就显示。驳回原因取 `review.note`。
- 走本功能审核单的卡，等审核时可以直接在卡上撤回，总开关关了也能撤回。走平台现有审核的（开关、佣金、强制下架）只给跳转，去原页面处理。
- 附件识别中也能发送。发送前、回答中写「还在读」，失败写「没读到」并可重新读；超过 10 分钟没读完当作中断。
- 附件 `rows.unread_rows` 大于 0：答完后在消息下写「还有 N 行没读」，多张表分开列；为 null 不显示；`exact=false` 写「至少 N 行」。没读的表、隐藏的表也写出来。
- 卡片 `unread` 不为空：卡上用醒目的框写明哪个附件、哪张表、还有几行没读，任何状态都显示。有这个框时不再重复 `PARTIAL_FILE` 那条提醒；`unread` 为空而有这个码时照常显示提醒。
- 重试：服务端已建好这一轮的不再带附件编号，否则会被 `ATTACHMENT_NOT_USABLE` 整条拒绝；附件被拒绝时给「放回输入框」。
- `PLATFORM_UNAVAILABLE`、`GUIDE_CONFIG_DISABLED` 直接说明没有改动，不当作结果不明；其他 5xx 仍只查结果。
- 有确认卡的那一轮不再显示结论卡，避免执行以后还写着「还没有执行」。

## 与契约不同
- 没有「悬浮入口」：仓库里没有教程问答的悬浮入口，这次没有新做。
- 公告没有后台接口（契约 7.3），所以例子里没有公告。
- 审核人数：契约和后台都还没有返回数量的字段。前端预留 `required_approvals`，有值就显示「要另外 N 位审核人通过」，没有就只说「要审核人通过」，不写死。

## 需要 K1 配合

- 卡片加 `required_approvals`（整数，除发起人外还要几位通过）：开关 2，其他 L3 为 1，L1、L2 为 null。也请写进契约 7.4。在这之前页面不显示人数。

## 等服务器恢复后要补跑
1. 重新同步 overlay、打补丁两遍（第二遍应全是「已打过」）、类型检查、eslint、前端构建。
2. 单元测试：`config-card.test.ts`、`guide-files.test.ts`、`guide-turn.test.ts`、`guide-markdown.test.ts`、`ai-guide-sse.test.ts`、`composer-rules.test.ts`。
3. 写模拟后台，无头浏览器走完并截图、自己看过：问教程、改一个套餐价格、三步逐步同意、L3 等审核、审核通过、审核驳回、卡片过期、执行失败、附件随消息发送、从价格表出多张卡、拒绝改密钥并给跳转。
4. 这次新增的：撤回（卡上撤和抽屉里撤）、撤回和审核通过撞上、开关两位审核人、超过 200 行的表格、`exact=false`、隐藏的表、识别中就发送、识别失败重新读、带附件的消息重试、总开关关闭后撤回。
5. 另外要看：双击同意只交一次、刷新恢复、两个标签页、断线、非管理员、配置功能没开、拖拽和粘贴、没开二次验证、窄窗口和暗色。
6. 用 K1 的真实后台（假模型）联调一遍。

## 服务器残留
- `/tmp/wrap-k2/`：`pristine`、`up`、`overlay`、`patch.log`。两个源码目录里各有一份 `.env.local` 副本。
- `up/node_modules` 和 `up/packages/*/node_modules` 是指向 `/opt/jdy2/vueweb` 的软链接，清理时只删链接本身，不要跟进去删。
- 那里的 overlay 是写代码之前的版本，恢复后要重新同步。
- 没有启动任何进程，没有建库，没有占端口。
