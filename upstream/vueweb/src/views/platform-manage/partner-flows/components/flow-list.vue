<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue';
import {
  ElButton,
  ElDialog,
  ElForm,
  ElFormItem,
  ElInput,
  ElMessage,
  ElOption,
  ElSelect,
  ElTable,
  ElTableColumn,
  ElTag,
} from 'element-plus';
import { Plus, Refresh, Search } from '@element-plus/icons-vue';
import {
  PURPOSES,
  PURPOSE_OPTIONS,
  createFlow,
  fetchFlows,
  formatTime,
  showPartnerError,
} from '@/service/api/partner-flow';

/** 流程列表（P2 §8.2）：编码、名称、用途、最新发布版本、草稿、在途实例、绑定的角色；新建 / 复制 */
defineOptions({ name: 'PartnerFlowList' });

const emit = defineEmits<{ open: [code: string] }>();

const loading = ref(false);
const rows = ref<Api.PartnerFlow.FlowRow[]>([]);
const keyword = ref('');
const purpose = ref('');

const filtered = computed(() => {
  const kw = keyword.value.trim().toLowerCase();
  return rows.value
    .filter((r) => !purpose.value || r.purpose === purpose.value)
    .filter((r) => !kw || r.flow_code.toLowerCase().includes(kw) || r.name.toLowerCase().includes(kw));
});

async function load() {
  loading.value = true;
  try {
    rows.value = await fetchFlows();
  } catch (e) {
    showPartnerError(e, '读取流程失败');
  } finally {
    loading.value = false;
  }
}

const dialog = reactive({
  visible: false,
  saving: false,
  copyFrom: null as Api.PartnerFlow.FlowRow | null,
  form: { flow_code: '', name: '', purpose: 'onboard' as Api.PartnerFlow.Purpose, remark: '' },
});

function openCreate(copy?: Api.PartnerFlow.FlowRow) {
  dialog.copyFrom = copy ?? null;
  dialog.form = {
    flow_code: copy ? `${copy.flow_code}_COPY` : '',
    name: copy ? `${copy.name}（副本）` : '',
    purpose: copy?.purpose ?? 'onboard',
    remark: '',
  };
  dialog.visible = true;
}

async function submit() {
  const f = dialog.form;
  if (!/^[A-Z][A-Z0-9_]{2,39}$/.test(f.flow_code)) {
    ElMessage.warning('编码用大写字母、数字、下划线，字母开头，3~40 位');
    return;
  }
  if (!f.name.trim()) {
    ElMessage.warning('请填写名称');
    return;
  }
  dialog.saving = true;
  try {
    const c = dialog.copyFrom;
    await createFlow({
      ...f,
      name: f.name.trim(),
      // 不带版本号时后端取源流程的草稿（没有草稿取最新版本），只有草稿的流程也能复制（R3 P1-9）
      copy_from: c ? { flow_code: c.flow_code, version: null } : null,
    });
    dialog.visible = false;
    ElMessage.success('已创建');
    emit('open', f.flow_code);
  } catch (e) {
    showPartnerError(e, '创建失败');
  } finally {
    dialog.saving = false;
  }
}

onMounted(load);
</script>

<template>
  <div>
    <div class="pfl-toolbar">
      <ElInput v-model="keyword" :prefix-icon="Search" clearable placeholder="搜索编码或名称" class="w-240px" />
      <ElSelect v-model="purpose" clearable placeholder="全部用途" class="w-140px">
        <ElOption v-for="p in PURPOSE_OPTIONS" :key="p.value" :value="p.value" :label="p.label" />
      </ElSelect>
      <span class="flex-1" />
      <ElButton :icon="Refresh" :loading="loading" @click="load">刷新</ElButton>
      <ElButton type="primary" :icon="Plus" @click="openCreate()">新建流程</ElButton>
    </div>
    <ElTable v-loading="loading" :data="filtered" border stripe>
      <ElTableColumn label="流程" min-width="200">
        <template #default="{ row }">
          <div class="pfl-name">{{ row.name }}</div>
          <div class="pfl-muted pfl-mono">{{ row.flow_code }}</div>
        </template>
      </ElTableColumn>
      <ElTableColumn label="用途" width="100">
        <template #default="{ row }">
          <ElTag size="small" effect="plain">{{ PURPOSES[row.purpose as Api.PartnerFlow.Purpose]?.label ?? row.purpose }}</ElTag>
        </template>
      </ElTableColumn>
      <ElTableColumn label="最新发布" width="150">
        <template #default="{ row }">
          <template v-if="row.latest_version">
            v{{ row.latest_version }}
            <div class="pfl-muted">{{ formatTime(row.latest_published_at) }}</div>
          </template>
          <span v-else class="pfl-muted">未发布</span>
        </template>
      </ElTableColumn>
      <ElTableColumn label="草稿" width="90">
        <template #default="{ row }">
          <ElTag v-if="row.has_draft" size="small" type="warning">v{{ row.draft_version ?? '' }} 草稿</ElTag>
          <span v-else class="pfl-muted">-</span>
        </template>
      </ElTableColumn>
      <ElTableColumn label="在途" width="70" align="right">
        <template #default="{ row }">{{ row.in_flight ?? 0 }}</template>
      </ElTableColumn>
      <ElTableColumn label="绑定" min-width="200">
        <template #default="{ row }">
          <ElTag v-for="(b, i) in row.bindings ?? []" :key="i" size="small" effect="plain" class="mr-4px mb-2px">
            {{ b.role_name }}{{ b.tier_name ? ` · ${b.tier_name}` : '' }}
          </ElTag>
          <span v-if="!row.bindings?.length" class="pfl-muted">{{ row.purpose === 'fragment' ? '片段不绑定' : '未绑定' }}</span>
        </template>
      </ElTableColumn>
      <ElTableColumn label="操作" width="140" fixed="right">
        <template #default="{ row }">
          <ElButton link type="primary" @click="emit('open', row.flow_code)">设计</ElButton>
          <ElButton link @click="openCreate(row)">复制</ElButton>
        </template>
      </ElTableColumn>
    </ElTable>

    <ElDialog v-model="dialog.visible" :title="dialog.copyFrom ? `复制流程 · ${dialog.copyFrom.flow_code}` : '新建流程'" width="480px" :close-on-click-modal="false">
      <ElForm label-width="80px">
        <ElFormItem label="编码" required>
          <ElInput v-model="dialog.form.flow_code" placeholder="如 SVC_ONBOARD_CERT，创建后不可改" maxlength="40" @input="(v: string) => (dialog.form.flow_code = v.toUpperCase())" />
        </ElFormItem>
        <ElFormItem label="名称" required>
          <ElInput v-model="dialog.form.name" maxlength="40" />
        </ElFormItem>
        <ElFormItem label="用途" required>
          <ElSelect v-model="dialog.form.purpose">
            <ElOption v-for="p in PURPOSE_OPTIONS" :key="p.value" :value="p.value" :label="`${p.label} · ${PURPOSES[p.value].hint}`" />
          </ElSelect>
        </ElFormItem>
        <ElFormItem label="备注">
          <ElInput v-model="dialog.form.remark" type="textarea" :rows="2" />
        </ElFormItem>
      </ElForm>
      <template #footer>
        <ElButton @click="dialog.visible = false">取消</ElButton>
        <ElButton type="primary" :loading="dialog.saving" @click="submit">创建并设计</ElButton>
      </template>
    </ElDialog>
  </div>
</template>

<style scoped>
.pfl-toolbar {
  display: flex;
  gap: 10px;
  align-items: center;
  margin-bottom: 12px;
}

.pfl-name {
  font-weight: 500;
}

.pfl-muted {
  font-size: 12px;
  color: var(--el-text-color-secondary);
}

.pfl-mono {
  font-family: ui-monospace, Menlo, monospace;
}
</style>
