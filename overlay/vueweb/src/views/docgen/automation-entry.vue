<script setup lang="ts">
import { computed, defineAsyncComponent, onMounted, ref } from 'vue';
import { useAuthStore } from '@/store/modules/auth';

defineOptions({ name: 'DocgenAutomationEntry' });

/** 数据列表工具栏上的「自动化」：能设计表单的人才看得到，点开和系统配置里的是同一个对话框 */
defineProps<{
  systemId: number;
  columnId: number;
  columnName: string;
}>();

const DocgenRulesDialog = defineAsyncComponent(() => import('./rules-dialog.vue'));

const authStore = useAuthStore();
const allowed = computed(() => authStore.formDesignerMaintainAccess === 'edit');
const visible = ref(false);
const opened = ref(false);

onMounted(() => {
  if (authStore.formDesignerMaintainAccess === null) authStore.refreshFormDesignerMaintainAccess();
});

function open() {
  opened.value = true;
  visible.value = true;
}
</script>

<template>
  <ElButton v-if="allowed && systemId > 0 && columnId > 0" class="runtime-btn runtime-btn--ghost dynamic-table-toolbar__extra" title="设置提交以后自动生成单据、发通知" @click="open">自动化</ElButton>
  <DocgenRulesDialog v-if="opened" v-model:visible="visible" :system-id="systemId" :column-id="columnId" :column-name="columnName" />
</template>
