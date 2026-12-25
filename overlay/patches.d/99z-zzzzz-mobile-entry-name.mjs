/**
 * 99zz-mobile-entry-name.mjs —— 用户 2026-12-23：头像下拉里的「微信服务」改叫「手机端入口」（页面标题、管理员权限项同步改）。
 * 只改显示文字，不动路由名和权限 key（wechatService）。重复跑结果不变；找不到原文也没改过就记失败。
 */
import fs from 'node:fs';

export default function mobileEntryNamePatches(ctx) {
  const { vueweb, path } = ctx;
  if (!vueweb) return;
  const jobs = [
    ['locales/langs/zh-cn.ts', [["wechatService: '微信服务'", "wechatService: '手机端入口'"], ["'user-center_wechat-service': '微信服务'", "'user-center_wechat-service': '手机端入口'"]]],
    ['locales/langs/en-us.ts', [["wechatService: 'WeChat Service'", "wechatService: 'Mobile Access'"], ["'user-center_wechat-service': 'WeChat Service'", "'user-center_wechat-service': 'Mobile Access'"]]],
    ['views/org-permission/admin-permission/PermissionContent.vue', [["title: '微信服务'", "title: '手机端入口'"], ["description: '勾选后可使用微信服务'", "description: '勾选后可管理手机端入口和公众号'"]]],
  ];
  for (const [rel, pairs] of jobs) {
    const file = path.join(vueweb, 'src', rel);
    let s = fs.readFileSync(file, 'utf8');
    const before = s;
    for (const [from, to] of pairs) {
      if (s.includes(from)) s = s.replace(from, to);
      else if (!s.includes(to)) {
        console.error(`[mobile-entry-name] 找不到「${from}」：${rel}`);
        process.exitCode = 1;
      }
    }
    if (s !== before) fs.writeFileSync(file, s);
    console.log(`[mobile-entry-name] ${s !== before ? '已改' : '已是新名字'}：${rel}`);
  }
}
