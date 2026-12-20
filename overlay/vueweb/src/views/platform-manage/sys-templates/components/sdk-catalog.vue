<script setup lang="ts">
import { onMounted, ref } from 'vue';
import { ElAlert, ElButton, ElDescriptions, ElDescriptionsItem, ElTable, ElTableColumn, ElTag } from 'element-plus';
import { type PageSdkCatalog, fetchPageSdkCatalog, pageAdminErrorMessage } from '@/service/api/page-admin';

/**
 * 平台后台 X5（A4 C10）：自定义页面组件库，只读。数据由 page-service 从代码里读（runtime/VERSION、kit/*.vue、docs/sdk.md），
 * 组件或 SDK 要改得发版（A4 §2.4 E 类代码常量）。
 */
defineOptions({ name: 'SysPageSdkCatalog' });

const data = ref<PageSdkCatalog | null>(null);
const loading = ref(false);
const error = ref('');

async function load() {
  loading.value = true;
  error.value = '';
  try {
    data.value = await fetchPageSdkCatalog();
  } catch (e) {
    error.value = pageAdminErrorMessage(e, '加载失败');
  } finally {
    loading.value = false;
  }
}

onMounted(load);
</script>

<template>
  <div>
    <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
      <div class="text-12px text-[var(--el-text-color-secondary)]">
        页面里能用的组件（page-kit）和 SDK 方法，只读。改组件 / SDK 要改 page-service/toolchain 并发版（重跑 22-page-service.sh）。
      </div>
      <ElButton :loading="loading" @click="load">刷新</ElButton>
    </div>
    <ElAlert v-if="error" type="error" :title="error" :closable="false" class="mb-3" />
    <template v-if="data">
      <ElDescriptions :column="2" border size="small" class="mb-3">
        <ElDescriptionsItem label="SDK 版本（源码）">{{ data.sdk_version ?? '未知' }}</ElDescriptionsItem>
        <ElDescriptionsItem label="运行库（已构建）">{{ data.runtime_version ?? '服务器上还没构建' }}</ElDescriptionsItem>
        <ElDescriptionsItem label="组件">{{ data.components.length }} 个</ElDescriptionsItem>
        <ElDescriptionsItem label="SDK 方法">{{ data.methods.length }} 个</ElDescriptionsItem>
      </ElDescriptions>
      <ElAlert
        v-if="data.doc_components_missing.length"
        type="warning"
        :closable="false"
        class="mb-3"
        :title="`文档里写了、代码里没有的组件：${data.doc_components_missing.join('、')}`"
      />
      <div class="mb-1 font-600">组件</div>
      <ElTable :data="data.components" size="small" border class="mb-3">
        <ElTableColumn prop="name" label="组件" width="130" />
        <ElTableColumn prop="props" label="入参" min-width="260" />
        <ElTableColumn prop="slots" label="插槽 / 事件" min-width="200" />
        <ElTableColumn label="文档" width="80">
          <template #default="{ row }">
            <ElTag :type="row.documented ? 'success' : 'warning'" size="small">{{ row.documented ? '有' : '缺' }}</ElTag>
          </template>
        </ElTableColumn>
      </ElTable>
      <div class="mb-1 font-600">SDK 方法</div>
      <ElTable :data="data.methods" size="small" border>
        <ElTableColumn prop="signature" label="方法" min-width="220" />
        <ElTableColumn prop="summary" label="说明" min-width="300" />
      </ElTable>
    </template>
  </div>
</template>
