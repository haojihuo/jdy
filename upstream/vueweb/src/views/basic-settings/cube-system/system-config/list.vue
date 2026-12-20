<script setup lang="ts">
import { computed, nextTick, onMounted, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import { storeToRefs } from 'pinia';
import { ElMessage } from 'element-plus';
import { Plus, Search, Setting } from '@element-plus/icons-vue';
import { extractSystemAppErrorMessage, isSystemAppAuthError } from '@/service/api/system-app';
import type { SystemConfigItem } from '@/service/mock/system-config';
import { deleteSystemConfig } from '@/service/mock/system-config';
import { useAuthStore } from '@/store/modules/auth';
import { useSystemConfigListStore } from '@/store/modules/system-config-list';
import MarketInstallEntry from '@/components/market/market-install-entry.vue'; // jdy2-market: MF1 system-list import
import { confirmDelete } from '@/hooks/common/confirm-delete';

defineOptions({ name: 'CubeSystemConfigList' });

const emit = defineEmits<{
  select: [item: SystemConfigItem];
  create: [];
  edit: [item: SystemConfigItem];
}>();

const route = useRoute();
const authStore = useAuthStore();
const systemListStore = useSystemConfigListStore();
const { designableItems: systems, loading: listLoading } = storeToRefs(systemListStore);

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
    await systemListStore.fetchDesignableList();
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

async function onCardCommand(cmd: string, item: SystemConfigItem) {
  if (cmd === 'edit') {
    emit('edit', item);
    return;
  }
  if (cmd === 'delete') {
    const accepted = await confirmDelete({
      title: '删除系统',
      message: `确定删除系统「${item.name}」吗？`,
    });
    if (!accepted) return;

    try {
      await deleteSystemConfig(item.id);
      ElMessage.success('已删除');
      await loadSystems();
    } catch (error) {
      if (isSystemAppAuthError(error)) {
        ElMessage.warning('登录已失效，请重新登录');
        await authStore.resetStore();
        return;
      }
      ElMessage.error(extractSystemAppErrorMessage(error));
    }
  }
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
            新建系统
          </ElButton>
        </div>
      </div>
    </template>

    <div class="min-h-0 flex flex-col flex-1 px-20px pb-20px pt-20px">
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
                      <ElDropdownItem command="edit">修改</ElDropdownItem>
                      <ElDropdownItem command="delete" class="text-[var(--el-color-danger)]">
                        删除
                      </ElDropdownItem>
                    </ElDropdownMenu>
                  </template>
                </ElDropdown>
              </div>
              <div
                class="min-h-0 flex flex-col flex-1 cursor-pointer items-center justify-center gap-20px rd-6px outline-none"
                role="button"
                tabindex="0"
                @click="emit('select', item)"
                @keydown.enter.prevent="emit('select', item)"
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
              </div>
            </div>
          </div>
          <ElEmpty v-else class="py-32px" description="暂无匹配的系统" />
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
