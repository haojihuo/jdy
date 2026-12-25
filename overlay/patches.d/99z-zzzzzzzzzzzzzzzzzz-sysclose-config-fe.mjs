/**
 * 系统关闭与删除（契约 product/60 §3.1、§3.3）· 系统配置页 + 旧链接提示的前端锚点补丁。
 * 只动 vueweb 4 个文件：
 *   service/api/system-app.ts                                  系统多带 closedAt / closedByName
 *   views/basic-settings/cube-system/system-config/list.vue    状态筛选；齿轮菜单「删除」改「关闭」，已关闭的「恢复 / 删除」
 *   views/basic-settings/cube-system/index.vue                 带 systemAppId 的旧链接指向已关闭系统时提示
 *   views/cube/system-manage/index.vue                         旧链接打开已关闭 / 已删除系统时整页提示
 * 新文件由 overlay 直接复制：service/api/system-close.ts、system-config/close/**、
 *   cube/system-manage/components/system-shut-notice.vue、cube/system-manage/service/use-system-shut.ts。
 * 要排在 79-market-fe、99w-cube-ai-float、99z-zz-r1-ai-app-perm、99z-zzzzzz-self-build-name、99z-zzzzzzzzzz-auto-ui2 之后；
 * 没有动这些补丁自己写进去的内容，重跑不会互相打架。
 */
export default function systemCloseConfigPatches(ctx) {
  const { vueweb, path, patch, patchReplaceAll } = ctx;
  if (!vueweb) return;
  const src = (rel) => path.join(vueweb, 'src', rel);
  const swap = (file, name, search, replacement) =>
    patchReplaceAll({ file, marker: `jdy2-sysclose: ${name}`, search, replacement, expect: 1 });

  // ---------- 系统数据多带两个字段 ----------
  const api = src('service/api/system-app.ts');
  patch({
    file: api,
    marker: 'jdy2-sysclose: item closed',
    anchor: 'export interface SystemConfigItem {\n  id: number;\n  name: string;\n  code: string;\n  iconUrl?: string;\n',
    insert: '  /** 有值 = 已关闭 */\n  closedAt?: string; // jdy2-sysclose: item closed\n  closedByName?: string;\n',
  });
  patch({
    file: api,
    marker: 'jdy2-sysclose: dto closed',
    anchor: '  created_by_user_id?: number | null;\n',
    insert: '  closed_at?: string | null; // jdy2-sysclose: dto closed\n  closed_by_name?: string | null;\n',
  });
  patch({
    file: api,
    marker: 'jdy2-sysclose: map closed',
    anchor: '    iconUrl: dto.icon ?? undefined,\n',
    insert: '    closedAt: dto.closed_at || undefined, // jdy2-sysclose: map closed\n    closedByName: dto.closed_by_name || undefined,\n',
  });

  // ---------- 系统配置页 ----------
  const list = src('views/basic-settings/cube-system/system-config/list.vue');
  swap(
    list,
    'close imports',
    "import { deleteSystemConfig } from '@/service/mock/system-config';\n",
    "import SystemCloseDialog from './close/system-close-dialog.vue'; // jdy2-sysclose: close imports\n" +
      "import { STATE_OPTIONS, closedNote } from './close/system-close-model';\n" +
      "import { useSystemStateList } from './close/use-system-state-list';\n",
  );
  swap(
    list,
    'state list',
    'const { designableItems: systems, loading: listLoading } = storeToRefs(systemListStore);\n',
    '// jdy2-sysclose: state list —— 使用中 / 已关闭 / 全部\n' +
      'const { stateFilter, systems, listLoading, listFailed, loadByState } = useSystemStateList();\n' +
      'const closeDialogRef = ref<InstanceType<typeof SystemCloseDialog> | null>(null);\n' +
      '/** 删除只给企业超级管理员看，最后由后端再核一次 */\n' +
      'const canSeeDelete = computed(() => {\n' +
      '  const { identity, isOwner } = authStore.userInfo;\n' +
      "  return isOwner === true || identity === 'super_admin' || identity === '企业超级管理员';\n" +
      '});\n',
  );
  swap(list, 'state list', "import { storeToRefs } from 'pinia';\n", '');
  swap(list, 'close menu', "import { confirmDelete } from '@/hooks/common/confirm-delete';\n", '');
  swap(
    list,
    'load by state',
    '    await systemListStore.fetchDesignableList();\n',
    '    await loadByState(); // jdy2-sysclose: load by state\n',
  );
  swap(
    list,
    'close command',
    "  if (cmd === 'delete') {\n" +
      '    const accepted = await confirmDelete({\n' +
      "      title: '删除系统',\n" +
      '      message: `确定删除系统「${item.name}」吗？`,\n' +
      '    });\n' +
      '    if (!accepted) return;\n\n' +
      '    try {\n' +
      '      await deleteSystemConfig(item.id);\n' +
      "      ElMessage.success('已删除');\n" +
      '      await loadSystems();\n' +
      '    } catch (error) {\n' +
      '      if (isSystemAppAuthError(error)) {\n' +
      "        ElMessage.warning('登录已失效，请重新登录');\n" +
      '        await authStore.resetStore();\n' +
      '        return;\n' +
      '      }\n' +
      '      ElMessage.error(extractSystemAppErrorMessage(error));\n' +
      '    }\n' +
      '  }\n' +
      '}\n',
    '  // jdy2-sysclose: close command\n' +
      "  if (cmd === 'close' || cmd === 'reopen' || cmd === 'delete') closeDialogRef.value?.open(cmd, item);\n" +
      '}\n\n' +
      'function onStateChange() {\n' +
      '  currentPage.value = 1;\n' +
      '  loadSystems();\n' +
      '}\n\n' +
      'function onOpen(item: SystemConfigItem) {\n' +
      '  if (item.closedAt) {\n' +
      '    ElMessage.info(`「${item.name}」已关闭，恢复后才能打开`);\n' +
      '    return;\n' +
      '  }\n' +
      "  emit('select', item);\n" +
      '}\n',
  );
  swap(list, 'close command', 'async function onCardCommand(', 'function onCardCommand(');
  patch({
    file: list,
    marker: 'jdy2-sysclose: state filter',
    anchor: '    <div class="min-h-0 flex flex-col flex-1 px-20px pb-20px pt-20px">\n',
    insert:
      '      <!-- jdy2-sysclose: state filter -->\n' +
      '      <div class="mb-16px flex flex-wrap shrink-0 items-center gap-12px">\n' +
      '        <ElRadioGroup v-model="stateFilter" aria-label="按状态筛选" @change="onStateChange">\n' +
      '          <ElRadioButton v-for="one in STATE_OPTIONS" :key="one.value" :value="one.value">\n' +
      '            {{ one.label }}\n' +
      '          </ElRadioButton>\n' +
      '        </ElRadioGroup>\n' +
      '        <span v-if="stateFilter !== \'active\'" class="text-13px text-[var(--el-text-color-secondary)]">\n' +
      '          已关闭的系统谁都打不开，仍占用套餐额度，可以恢复\n' +
      '        </span>\n' +
      '      </div>\n',
  });
  patch({
    file: list,
    marker: 'jdy2-sysclose: closed tag',
    anchor: '              <div class="mb-8px w-full flex shrink-0 justify-end">\n',
    insert:
      '                <!-- jdy2-sysclose: closed tag -->\n' +
      '                <ElTag v-if="item.closedAt" type="info" size="small" class="mr-auto mt-8px">已关闭</ElTag>\n',
  });
  swap(
    list,
    'close menu',
    '                      <ElDropdownItem command="edit">修改</ElDropdownItem>\n' +
      '                      <ElDropdownItem command="delete" class="text-[var(--el-color-danger)]">\n' +
      '                        删除\n' +
      '                      </ElDropdownItem>\n',
    '                      <!-- jdy2-sysclose: close menu -->\n' +
      '                      <template v-if="item.closedAt">\n' +
      '                        <ElDropdownItem command="reopen">恢复</ElDropdownItem>\n' +
      '                        <ElDropdownItem\n' +
      '                          v-if="canSeeDelete"\n' +
      '                          command="delete"\n' +
      '                          class="text-[var(--el-color-danger)]"\n' +
      '                        >\n' +
      '                          删除\n' +
      '                        </ElDropdownItem>\n' +
      '                      </template>\n' +
      '                      <template v-else>\n' +
      '                        <ElDropdownItem command="edit">修改</ElDropdownItem>\n' +
      '                        <ElDropdownItem command="close">关闭</ElDropdownItem>\n' +
      '                      </template>\n',
  );
  patchReplaceAll({
    file: list,
    marker: '@click="onOpen(item)"',
    search: '                @click="emit(\'select\', item)"\n                @keydown.enter.prevent="emit(\'select\', item)"\n',
    replacement: '                @click="onOpen(item)"\n                @keydown.enter.prevent="onOpen(item)"\n',
    expect: 1,
  });
  patch({
    file: list,
    marker: 'jdy2-sysclose: closed note',
    anchor: '                  {{ item.name }}\n                </p>\n',
    insert:
      '                <!-- jdy2-sysclose: closed note -->\n' +
      '                <p\n' +
      '                  v-if="item.closedAt"\n' +
      '                  class="m-0 max-w-full px-4px text-center text-12px text-[var(--el-text-color-secondary)] -mt-12px"\n' +
      '                >\n' +
      '                  {{ closedNote(item) }}\n' +
      '                </p>\n',
  });
  swap(
    list,
    'empty text',
    '          <ElEmpty v-else class="py-32px" description="暂无匹配的系统" />\n',
    '          <!-- jdy2-sysclose: empty text -->\n' +
      '          <ElEmpty v-else-if="listFailed" class="py-32px" description="系统列表没有读到">\n' +
      '            <ElButton @click="loadSystems">重试</ElButton>\n' +
      '          </ElEmpty>\n' +
      '          <ElEmpty\n' +
      '            v-else-if="!listLoading"\n' +
      '            class="py-32px"\n' +
      '            :description="stateFilter === \'closed\' && !keyword.trim() ? \'没有已关闭的系统\' : \'暂无匹配的系统\'"\n' +
      '          />\n',
  );
  patch({
    file: list,
    marker: 'jdy2-sysclose: close dialog',
    anchor: '  </ElCard>\n</template>',
    before: true,
    insert: '    <!-- jdy2-sysclose: close dialog -->\n    <SystemCloseDialog ref="closeDialogRef" @changed="loadSystems" />\n',
  });

  // ---------- 栏目配置的旧链接 ----------
  const cube = src('views/basic-settings/cube-system/index.vue');
  patch({
    file: cube,
    marker: 'jdy2-sysclose: shut import',
    anchor: "import SystemConfigDialog from './system-config/dialog.vue';\n",
    before: true,
    insert:
      "import { ElMessage } from 'element-plus'; // jdy2-sysclose: shut import\n" +
      "import { SHUT_TEXT } from './system-config/close/system-close-model';\n",
  });
  patch({
    file: cube,
    marker: 'jdy2-sysclose: shut link',
    anchor: '  goToColumnPage(detail, readQueryText(route.query.nodeId));\n',
    before: true,
    insert:
      '  // jdy2-sysclose: shut link\n' +
      '  if (detail.closedAt) {\n' +
      '    ElMessage.warning(SHUT_TEXT.closed);\n' +
      '    backToSystemList();\n' +
      '    return;\n' +
      '  }\n\n',
  });

  // ---------- CUBE 里的旧链接 ----------
  const manage = src('views/cube/system-manage/index.vue');
  patch({
    file: manage,
    marker: 'jdy2-sysclose: shut notice import',
    anchor: "import SystemManageSidebar from './components/sidebar.vue';\n",
    insert:
      "import SystemShutNotice from './components/system-shut-notice.vue'; // jdy2-sysclose: shut notice import\n" +
      "import { useSystemShut } from './service/use-system-shut';\n" +
      "import { fetchSystemShut } from '@/service/api/system-close';\n",
  });
  patch({
    file: manage,
    marker: 'jdy2-sysclose: shut state',
    // 不能插在 authStore 和 linked 之间：99z-zzzzzzzzzz-auto-ui2 靠那三行连在一起认出自己打过没有
    anchor: "let handledLink = '';\nlet openWhenReady = false;\n",
    insert:
      '// jdy2-sysclose: shut state —— 地址里的系统已关闭 / 已删除\n' +
      'const shut = useSystemShut(\n' +
      '  computed(() => Number(route.query.systemId) || 0),\n' +
      '  computed(() => page.currentSystem.value !== null),\n' +
      ');\n',
  });
  swap(
    manage,
    'shut link',
    "      ElMessage.warning('打不开这张单据：它所在的表单已经不在了，或者你没有查看权限');\n",
    '      // jdy2-sysclose: shut link —— 系统已关闭的，整页已经说明了，不再叠一句\n' +
      '      fetchSystemShut(systemId).then((kind) => {\n' +
      "        if (!kind) ElMessage.warning('打不开这张单据：它所在的表单已经不在了，或者你没有查看权限');\n" +
      '      });\n',
  );
  swap(
    manage,
    'shut notice',
    '    <SystemManageSidebar @dashboard-fullscreen="enterDashboardFullscreen" />\n\n    <section\n',
    '    <!-- jdy2-sysclose: shut notice -->\n' +
      '    <SystemShutNotice v-if="shut" :kind="shut" />\n' +
      '    <SystemManageSidebar v-if="!shut" @dashboard-fullscreen="enterDashboardFullscreen" />\n\n' +
      '    <section\n      v-if="!shut"\n',
  );
}
