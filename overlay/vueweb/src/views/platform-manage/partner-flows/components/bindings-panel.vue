<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue';
import { ElAlert, ElButton, ElMessage, ElOption, ElSelect, ElTable, ElTableColumn, ElTag } from 'element-plus';
import {
  PURPOSES,
  fetchBindings,
  fetchFlows,
  fetchRoleOptions,
  saveBindings,
  showPartnerError,
} from '@/service/api/partner-flow';

/**
 * 绑定配置（P2 §3.5、§8.2）：角色 ×（档位）× 用途 → 流程编码。
 * 查找顺序：角色+档位+用途 → 角色+用途（「全部档位」行）→ 平台默认流程。升级 / 降级按目标档位找。
 * 每格只列出用途相同的流程；留空 = 回落到上一级。
 */
defineOptions({ name: 'PartnerFlowBindings' });

const BIND_PURPOSES: Api.PartnerFlow.Purpose[] = ['onboard', 'add_role', 'upgrade', 'downgrade', 'renew', 'exit', 'reactivate', 'profile_change'];

interface Row {
  key: string;
  role_id: Api.PartnerFlow.Id;
  role_name: string;
  tier_id: Api.PartnerFlow.Id | null;
  tier_name: string;
}

const loading = ref(false);
const saving = ref(false);
const roles = ref<Api.PartnerFlow.RoleOption[]>([]);
const flows = ref<Api.PartnerFlow.FlowRow[]>([]);
/** cell key = `${role}|${tier ?? ''}|${purpose}` → flow_code */
const cells = reactive<Record<string, string>>({});
const original = ref('');

const rows = computed<Row[]>(() =>
  roles.value.flatMap((r) => [
    { key: `${r.id}|`, role_id: r.id, role_name: r.name, tier_id: null, tier_name: '全部档位' },
    ...r.tiers.map((t) => ({ key: `${r.id}|${t.id}`, role_id: r.id, role_name: r.name, tier_id: t.id, tier_name: t.name })),
  ]),
);

const dirty = computed(() => JSON.stringify(cells) !== original.value);

function flowsFor(p: Api.PartnerFlow.Purpose) {
  return flows.value.filter((f) => f.purpose === p || (p === 'add_role' && f.purpose === 'onboard'));
}

async function load() {
  loading.value = true;
  try {
    const [r, f, b] = await Promise.all([fetchRoleOptions(), fetchFlows(), fetchBindings()]);
    roles.value = r;
    flows.value = f;
    Object.keys(cells).forEach((k) => delete cells[k]);
    b.forEach((x) => {
      if (x.flow_code) cells[`${x.role_id}|${x.tier_id ?? ''}|${x.purpose}`] = x.flow_code;
    });
    original.value = JSON.stringify(cells);
  } catch (e) {
    showPartnerError(e, '读取绑定失败');
  } finally {
    loading.value = false;
  }
}

async function save() {
  saving.value = true;
  try {
    const items: Api.PartnerFlow.Binding[] = [];
    rows.value.forEach((r) => {
      BIND_PURPOSES.forEach((p) => {
        const code = cells[`${r.key}|${p}`];
        if (code) items.push({ role_id: r.role_id, tier_id: r.tier_id, purpose: p, flow_code: code });
      });
    });
    await saveBindings(items);
    original.value = JSON.stringify(cells);
    ElMessage.success('已保存');
  } catch (e) {
    showPartnerError(e, '保存失败');
  } finally {
    saving.value = false;
  }
}

function cellValue(row: Row, p: Api.PartnerFlow.Purpose) {
  return cells[`${row.key}|${p}`] ?? '';
}

function setCell(row: Row, p: Api.PartnerFlow.Purpose, v: string) {
  const k = `${row.key}|${p}`;
  if (v) cells[k] = v;
  else delete cells[k];
}

onMounted(load);
</script>

<template>
  <div>
    <ElAlert type="info" :closable="false" show-icon class="mb-12px" title="查找顺序：角色 + 档位 + 用途 → 角色 + 用途（全部档位）→ 平台默认流程。升级 / 降级按目标档位找；加身份可直接选入驻流程。" />
    <ElTable v-loading="loading" :data="rows" border size="small">
      <ElTableColumn label="角色 / 档位" width="180" fixed>
        <template #default="{ row }">
          <span v-if="row.tier_id === null" class="pfb-role">{{ row.role_name }}</span>
          <span v-else class="pfb-tier">└ {{ row.tier_name }}</span>
          <ElTag v-if="row.tier_id === null" size="small" effect="plain" class="ml-4px">全部档位</ElTag>
        </template>
      </ElTableColumn>
      <ElTableColumn v-for="p in BIND_PURPOSES" :key="p" :label="PURPOSES[p].label" min-width="150">
        <template #default="{ row }">
          <ElSelect
            :model-value="cellValue(row, p)"
            size="small"
            clearable
            filterable
            :placeholder="row.tier_id === null ? '平台默认' : '同全部档位'"
            @update:model-value="(v: string) => setCell(row, p, v)"
          >
            <ElOption v-for="f in flowsFor(p)" :key="f.flow_code" :value="f.flow_code" :label="f.name">
              <span>{{ f.name }}</span>
              <span class="pfb-code">{{ f.flow_code }}</span>
            </ElOption>
          </ElSelect>
        </template>
      </ElTableColumn>
    </ElTable>
    <div class="pfb-foot">
      <ElButton @click="load">撤销修改</ElButton>
      <ElButton type="primary" :loading="saving" :disabled="!dirty" @click="save">保存绑定</ElButton>
    </div>
  </div>
</template>

<style scoped>
.pfb-role {
  font-weight: 600;
}

.pfb-tier {
  padding-left: 8px;
  color: var(--el-text-color-regular);
}

.pfb-code {
  float: right;
  margin-left: 10px;
  font-size: 12px;
  color: var(--el-text-color-placeholder);
}

.pfb-foot {
  display: flex;
  justify-content: flex-end;
  gap: 8px;
  margin-top: 12px;
}
</style>
