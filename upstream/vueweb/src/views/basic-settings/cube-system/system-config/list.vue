<script setup lang="ts">
import { computed, nextTick, onMounted, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import { ElMessage } from 'element-plus';
import { Plus, Search, Setting } from '@element-plus/icons-vue';
import { extractSystemAppErrorMessage, isSystemAppAuthError } from '@/service/api/system-app';
import type { SystemConfigItem } from '@/service/mock/system-config';
import SystemCloseDialog from './close/system-close-dialog.vue'; // jdy2-sysclose: close imports
import { STATE_OPTIONS, closedNote } from './close/system-close-model';
import { useSystemStateList } from './close/use-system-state-list';
import { useAuthStore } from '@/store/modules/auth';
import { useSystemConfigListStore } from '@/store/modules/system-config-list';
import MarketInstallEntry from '@/components/market/market-install-entry.vue'; // jdy2-market: MF1 system-list import

defineOptions({ name: 'CubeSystemConfigList' });

const emit = defineEmits<{
  select: [item: SystemConfigItem];
  create: [];
  edit: [item: SystemConfigItem];
}>();

const route = useRoute();
const authStore = useAuthStore();
const systemListStore = useSystemConfigListStore();
// jdy2-sysclose: state list —— 使用中 / 已关闭 / 全部
const { stateFilter, systems, listLoading, listFailed, loadByState } = useSystemStateList();
const closeDialogRef = ref<InstanceType<typeof SystemCloseDialog> | null>(null);
/** 删除只给企业超级管理员看，最后由后端再核一次 */
const canSeeDelete = computed(() => {
  const { identity, isOwner } = authStore.userInfo;
  return isOwner === true || identity === 'super_admin' || identity === '企业超级管理员';
});

const keyword = ref('');
const pageSize = ref(20);
const currentPage = ref(1);

const filtered = computed(() => {
  const k = keyword.value.trim().toLowerCase();
  if (!k) return systems.value;
  return systems.value.filter(
    (s) => s.name.toLowerCase().includes(k) || s.code.toLowerCase().includes(k),
  );
});

const total = computed(() => filtered.value.length);

const totalPages = computed(() => Math.max(1, Math.ceil(total.value / pageSize.value)));

const pagedList = computed(() => {
  const start = (currentPage.value - 1) * pageSize.value;
  return filtered.value.slice(start, start + pageSize.value);
});

watch([total, pageSize], () => {
  if (currentPage.value > totalPages.value) {
    currentPage.value = totalPages.value;
  }
});

function onSearch() {
  currentPage.value = 1;
  loadSystems();
}

async function loadSystems() {
  try {
    // 系统配置页按当前用户表单设计器可搭建范围（build_scope）过滤
    await loadByState(); // jdy2-sysclose: load by state
    // 超管新建系统后同步 CUBE 侧栏可访问列表
    try {
      await systemListStore.fetchAccessibleList();
    } catch {
      // 侧栏刷新失败不影响系统配置列表
    }
  } catch (error) {
    if (isSystemAppAuthError(error)) {
      ElMessage.warning('登录已失效，请重新登录');
      await authStore.resetStore();
      return;
    }
    ElMessage.error(extractSystemAppErrorMessage(error));
  }
}

/** 从侧栏 cube 子菜单进入时带 `?systemId=`：定位分页并滚动到卡片 */
function applySystemIdFromRoute() {
  const sidRaw = route.query.systemId;
  if (sidRaw === null || sidRaw === undefined || sidRaw === '') return;
  const id = Number(sidRaw);
  if (!Number.isFinite(id)) return;
  const list = systems.value;
  const idx = list.findIndex((s) => s.id === id);
  if (idx < 0) return;
  currentPage.value = Math.floor(idx / pageSize.value) + 1;
  nextTick(() => {
    document
      .getElementById(`cube-system-card-${id}`)
      ?.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
  });
}

watch(
  () => [route.query.systemId, systems.value.length] as const,
  () => {
    applySystemIdFromRoute();
  },
  { flush: 'post' },
);

onMounted(async () => {
  await loadSystems();
  applySystemIdFromRoute();
});

function onPageSizeChange(size: number) {
  pageSize.value = size;
  onSearch();
}

function onCardCommand(cmd: string, item: SystemConfigItem) {
  if (cmd === 'edit') {
    emit('edit', item);
    return;
  }
  // jdy2-sysclose: close command
  if (cmd === 'close' || cmd === 'reopen' || cmd === 'delete') closeDialogRef.value?.open(cmd, item);
}

function onStateChange() {
  currentPage.value = 1;
  loadSystems();
}

function onOpen(item: SystemConfigItem) {
  if (item.closedAt) {
    ElMessage.info(`「${item.name}」已关闭，恢复后才能打开`);
    return;
  }
  emit('select', item);
}

defineExpose({ reload: loadSystems });
</script>

<template>
  <ElCard
    class="h-full min-h-0 flex flex-col card-wrapper sm:flex-1-hidden"
    body-class="cube-system-card-body"
  >
    <template #header>
      <div class="flex items-center justify-between gap-12px lt-sm:flex-col lt-sm:items-stretch">
        <p class="text-16px text-[var(--el-text-color-primary)] font-600">系统配置</p>
        <div class="flex flex-wrap items-center justify-end gap-12px">
          <ElInput
            v-model="keyword"
            clearable
            class="max-w-full w-280px"
            placeholder="搜索系统名称 / 编码"
            @keyup.enter="onSearch"
            @clear="onSearch"
          >
            <template #prefix>
              <ElIcon class="text-[var(--el-text-color-placeholder)]">
                <Search />
              </ElIcon>
            </template>
          </ElInput>
          <Jdy2AiAppGate need="studio">
          <ElButton
            class="shrink-0"
            style="border: none; color: #fff; background: linear-gradient(135deg, #4f6bff 0%, #8b5cf6 100%)"
            @click="$router.push({ name: 'ai-system' })"
          >
            <icon-local-ai-sparkle class="mr-4px text-16px" />
            AI生成系统
          </ElButton>
          </Jdy2AiAppGate><!-- jdy2-r1 -->
          <!-- jdy2-market: MF1 system-list entry —— 市场菜单没下发时不渲染 -->
          <MarketInstallEntry />
          <ElButton type="primary" class="shrink-0" @click="emit('create')">
            <ElIcon class="mr-4px">
              <Plus />
            </ElIcon>
            自主搭建系统
          </ElButton>
        </div>
      </div>
      <p class="m-0 mt-6px text-right text-12px text-[var(--el-text-color-secondary)]">
        自主搭建系统：从空白开始，自己添加表单、流程和报表
      </p>
    </template>

    <div class="min-h-0 flex flex-col flex-1 px-20px pb-20px pt-20px">
      <!-- jdy2-sysclose: state filter -->
      <div class="mb-16px flex flex-wrap shrink-0 items-center gap-12px">
        <ElRadioGroup v-model="stateFilter" aria-label="按状态筛选" @change="onStateChange">
          <ElRadioButton v-for="one in STATE_OPTIONS" :key="one.value" :value="one.value">
            {{ one.label }}
          </ElRadioButton>
        </ElRadioGroup>
        <span v-if="stateFilter !== 'active'" class="text-13px text-[var(--el-text-color-secondary)]">
          已关闭的系统谁都打不开，仍占用套餐额度，可以恢复
        </span>
      </div>
      <div v-loading="listLoading" class="relative min-h-0 flex-1">
        <div class="h-full overflow-y-auto">
          <div
            v-if="pagedList.length"
            class="grid grid-cols-[repeat(auto-fill,minmax(220px,1fr))] gap-16px"
          >
            <div
              v-for="item in pagedList"
              :id="`cube-system-card-${item.id}`"
              :key="item.id"
              class="group min-h-250px flex flex-col border border-[var(--el-border-color-lighter)] rd-8px border-solid bg-[var(--el-bg-color)] px-16px pb-20px shadow-sm transition-all duration-200 hover:bg-[var(--el-fill-color-lighter)] hover:shadow-md"
            >
              <div class="mb-8px w-full flex shrink-0 justify-end">
                <!-- jdy2-sysclose: closed tag -->
                <ElTag v-if="item.closedAt" type="info" size="small" class="mr-auto mt-8px">已关闭</ElTag>
                <ElDropdown trigger="click" @command="(cmd) => onCardCommand(cmd, item)">
                  <ElButton
                    text
                    circle
                    class="text-[var(--el-text-color-secondary)] hover:text-primary"
                  >
                    <ElIcon :size="18">
                      <Setting />
                    </ElIcon>
                  </ElButton>
                  <template #dropdown>
                    <ElDropdownMenu>
                      <!-- jdy2-sysclose: close menu -->
                      <template v-if="item.closedAt">
                        <ElDropdownItem command="reopen">恢复</ElDropdownItem>
                        <ElDropdownItem
                          v-if="canSeeDelete"
                          command="delete"
                          class="text-[var(--el-color-danger)]"
                        >
                          删除
                        </ElDropdownItem>
                      </template>
                      <template v-else>
                        <ElDropdownItem command="edit">修改</ElDropdownItem>
                        <ElDropdownItem command="close">关闭</ElDropdownItem>
                      </template>
                    </ElDropdownMenu>
                  </template>
                </ElDropdown>
              </div>
              <div
                class="min-h-0 flex flex-col flex-1 cursor-pointer items-center justify-center gap-20px rd-6px outline-none"
                role="button"
                tabindex="0"
                @click="onOpen(item)"
                @keydown.enter.prevent="onOpen(item)"
              >
                <div
                  class="h-104px w-104px shrink-0 overflow-hidden rd-full from-[var(--el-color-primary-light-9)] to-[var(--el-color-primary-light-7)]"
                >
                  <img
                    v-if="item.iconUrl"
                    :src="item.iconUrl"
                    :alt="item.name"
                    class="h-full w-full object-cover"
                  />
                  <div
                    v-else
                    class="h-full w-full flex-center bg-[var(--el-color-primary)] text-32px text-white font-600 leading-1"
                  >
                    {{ item.name.charAt(0).toUpperCase() || '' }}
                  </div>
                </div>
                <p
                  class="m-0 max-w-full px-4px text-center text-14px text-[var(--el-text-color-primary)] leading-snug"
                >
                  {{ item.name }}
                </p>
                <!-- jdy2-sysclose: closed note -->
                <p
                  v-if="item.closedAt"
                  class="m-0 max-w-full px-4px text-center text-12px text-[var(--el-text-color-secondary)] -mt-12px"
                >
                  {{ closedNote(item) }}
                </p>
              </div>
            </div>
          </div>
          <!-- jdy2-sysclose: empty text -->
          <ElEmpty v-else-if="listFailed" class="py-32px" description="系统列表没有读到">
            <ElButton @click="loadSystems">重试</ElButton>
          </ElEmpty>
          <ElEmpty
            v-else-if="!listLoading"
            class="py-32px"
            :description="stateFilter === 'closed' && !keyword.trim() ? '没有已关闭的系统' : '暂无匹配的系统'"
          />
        </div>
      </div>

      <div
        v-if="total > 0"
        class="mt-16px flex shrink-0 justify-end border-t border-[var(--el-border-color-lighter)] border-solid pt-16px"
      >
        <ElPagination
          :current-page="currentPage"
          :page-size="pageSize"
          :total="total"
          :page-sizes="[10, 20, 50]"
          layout="total, sizes, prev, pager, next"
          background
          @current-change="currentPage = $event"
          @size-change="onPageSizeChange"
        />
      </div>
    </div>
    <!-- jdy2-sysclose: close dialog -->
    <SystemCloseDialog ref="closeDialogRef" @changed="loadSystems" />
  </ElCard>
</template>

<style scoped lang="scss">
:deep(.cube-system-card-body) {
  display: flex;
  flex: 1;
  flex-direction: column;
  min-height: 0;
  padding: 0;
  overflow: hidden;
}
</style>
