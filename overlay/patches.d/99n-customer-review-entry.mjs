/**
 * 99n-customer-review-entry.mjs —— 平台「客户管理」的「修改使用时间」「更换套餐」改为进客户中心「运维」页签（双人复核）。
 *
 * 原来两个按钮各弹一个框，一个人提交就生效；网关已把对应接口停用（Jdy2CustomerDirectEditLock），入口一起改掉。
 *
 * 动了上游哪里（vueweb）：
 *   src/views/platform-manage/customer-manage/index.vue
 *     +10 行：goReviewedOps()
 *     2 处替换：openExtendDialog / openChangePlanDialog 的函数体改为调用它（两个弹窗不再打开）
 */
export default function customerReviewEntry(ctx) {
  const { vueweb, path, patch, patchReplaceAll } = ctx;
  if (!vueweb) return;
  const file = path.join(vueweb, 'src', 'views/platform-manage/customer-manage/index.vue');

  patch({
    file,
    marker: 'jdy2-review: go reviewed ops',
    anchor: 'function openExtendDialog(item: PlatformCustomerListItemDto) {\n',
    before: true,
    insert:
      '// jdy2-review: go reviewed ops —— 改套餐、延期要双人复核，统一到客户中心「运维」页签发起\n' +
      'function goReviewedOps(item: PlatformCustomerListItemDto) {\n' +
      "  ElMessage.info('该操作需要双人复核，请在「运维」里发起申请');\n" +
      '  void router.push({\n' +
      "    name: 'platform-manage_customer-center',\n" +
      "    query: { cid: String(item.company_id), tab: 'ops' },\n" +
      '  });\n' +
      '}\n\n',
  });
  patchReplaceAll({
    file,
    marker: 'goReviewedOps(item); // jdy2-review: extend',
    search: '  activeItem.value = item;\n  extendDialogVisible.value = true;\n',
    replacement: '  goReviewedOps(item); // jdy2-review: extend\n',
    expect: 1,
  });
  patchReplaceAll({
    file,
    marker: 'goReviewedOps(item); // jdy2-review: change plan',
    search: '  activeItem.value = item;\n  changePlanDialogVisible.value = true;\n',
    replacement: '  goReviewedOps(item); // jdy2-review: change plan\n',
    expect: 1,
  });
}
