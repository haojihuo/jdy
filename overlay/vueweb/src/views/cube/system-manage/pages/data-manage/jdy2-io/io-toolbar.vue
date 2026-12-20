<script setup lang="ts">
/**
 * 数据管理列表工具栏上的「导入 / 导出 / 导入导出记录」（低代码第四波 Z1）。
 * 由 patches.d/98-forms-import-export.mjs 插进 table.vue 左侧工具栏末尾（只加一行）。
 * 按钮显示与否以服务端 io-settings 为准（开关关闭时接口 404 → 什么都不显示）。
 */
import { computed, inject, ref, watch } from 'vue';
import { getFormDefinitionSchema } from '@/service/api/form-designer';
import { type FormsIoScope, type FormsIoSettings, fetchFormsIoSettings } from '@/service/api/jdy2-forms-io';
import { systemManagePageKey } from '../../../service/system-manage-page-key';
import ImportDialog from './import-dialog.vue';
import ExportDialog from './export-dialog.vue';
import JobsDrawer from './jobs-drawer.vue';
import { showFeatureLocked } from './billing-hint';

const page = inject(systemManagePageKey)!;
const { apiMode, currentSystemId, currentColumnId, selectedFd, refreshRows } = page;

const settings = ref<FormsIoSettings | null>(null);
const scope = ref<FormsIoScope | null>(null);
const importOpen = ref(false);
const exportOpen = ref(false);
const jobsOpen = ref(false);
let seq = 0;

async function load() {
  const my = ++seq;
  settings.value = null;
  scope.value = null;
  const systemId = Number(currentSystemId.value) || 0;
  const columnId = Number(currentColumnId.value) || 0;
  if (!apiMode.value || systemId <= 0 || columnId <= 0) return;
  try {
    const def = await getFormDefinitionSchema({ system_id: systemId, column_id: columnId });
    const definitionId = Number(def.definition?.id) || 0;
    if (!definitionId || my !== seq) return;
    const s: FormsIoScope = { system_id: systemId, column_id: columnId, definition_id: definitionId };
    const res = await fetchFormsIoSettings(s);
    if (my !== seq) return;
    scope.value = s;
    settings.value = res;
  } catch {
    // 功能关闭（404）、没有权限（403）、网络失败：都不显示按钮
  }
}

watch(
  () => [apiMode.value, currentSystemId.value, currentColumnId.value, selectedFd.value?.formId] as const,
  () => {
    load();
  },
  { immediate: true },
);

const showImport = computed(() => !!settings.value?.import_enabled && !!settings.value?.can_import);
const showExport = computed(
  () => !!settings.value?.export_enabled && (!!settings.value?.can_export || !!settings.value?.is_admin),
);
const showJobs = computed(() => !!settings.value?.can_view_jobs);

function onImported() {
  refreshRows();
  reloadSettings();
}

/** 套餐不含导入 / 导出：按钮照常显示，点开弹升级框（带去套餐中心的按钮） */
function openImport() {
  if (settings.value?.billing && !settings.value.billing.import_allowed) {
    showFeatureLocked('f_form_import');
    return;
  }
  importOpen.value = true;
}

function openExport() {
  if (settings.value?.billing && !settings.value.billing.export_allowed) {
    showFeatureLocked('f_form_export');
    return;
  }
  exportOpen.value = true;
}

/** 导入后刷新「本月剩余可导入行数」 */
function reloadSettings() {
  if (!scope.value) return;
  fetchFormsIoSettings(scope.value)
    .then((res) => {
      settings.value = res;
    })
    .catch(() => {});
}

function onScopeChanged(v: 'admins' | 'readers') {
  if (!settings.value) return;
  settings.value = { ...settings.value, export_scope: v };
  reloadSettings();
}
</script>

<template>
  <template v-if="settings && scope">
    <ElButton v-if="showImport" class="runtime-btn runtime-btn--ghost" @click="openImport">导入</ElButton>
    <ElButton v-if="showExport" class="runtime-btn runtime-btn--ghost" @click="openExport">导出</ElButton>
    <ElButton v-if="showJobs" class="runtime-btn runtime-btn--ghost" link @click="jobsOpen = true">导入导出记录</ElButton>
    <ImportDialog v-if="showImport" v-model="importOpen" :scope="scope" :settings="settings" @done="onImported" />
    <ExportDialog
      v-if="showExport"
      v-model="exportOpen"
      :scope="scope"
      :settings="settings"
      @scope-changed="onScopeChanged"
    />
    <JobsDrawer v-if="showJobs" v-model="jobsOpen" :scope="scope" />
  </template>
</template>
