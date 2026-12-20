<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';
import {
  ElAlert,
  ElButton,
  ElEmpty,
  ElMessage,
  ElOption,
  ElSelect,
  ElTable,
  ElTableColumn,
  ElTag,
  ElTreeSelect,
} from 'element-plus';
import { Delete, Plus } from '@element-plus/icons-vue';
import {
  type HsDataScope,
  type HsDept,
  type HsMember,
  type HsPermissionDecl,
  type HsRoleMapping,
  type HsSubjectType,
  type HsSystem,
  fetchHsDepts,
  fetchHsMembers,
  fetchHsRoleMappings,
  hsErrorMessage,
  putHsRoleMappings,
} from '@/service/api/hardsys';

/**
 * 角色映射：系统声明的权限点（hardsys.json permissions）→ 平台里的谁（全员 / 身份 / 部门 / 成员）→ 数据范围。
 * 同一个人命中多条取最宽范围；企业超管天然全权限、全范围，不用配。
 */
const props = defineProps<{ system: HsSystem }>();

const permissions = ref<HsPermissionDecl[]>([]);
const rows = ref<HsRoleMapping[]>([]);
const loading = ref(false);
const saving = ref(false);
const depts = ref<HsDept[]>([]);
const members = ref<HsMember[]>([]);
const memberLoading = ref(false);

const SUBJECTS: Array<{ value: HsSubjectType; label: string }> = [
  { value: 'all', label: '全员' },
  { value: 'level', label: '按身份' },
  { value: 'dept', label: '按部门' },
  { value: 'user', label: '指定成员' },
];
const LEVELS = [
  { value: 'super_admin', label: '超级管理员' },
  { value: 'admin', label: '管理员' },
  { value: 'employee', label: '普通员工' },
];
const SCOPES: Array<{ value: HsDataScope; label: string; hint: string }> = [
  { value: 'self', label: '本人', hint: '只看自己创建的' },
  { value: 'dept', label: '本部门', hint: '自己 + 所在部门的' },
  { value: 'all', label: '全部', hint: '企业内全部' },
];

async function load() {
  loading.value = true;
  try {
    const data = await fetchHsRoleMappings(props.system.id);
    permissions.value = data.permissions;
    rows.value = data.mappings.map((m) => ({ ...m, subject_id: m.subject_id ?? '' }));
  } catch (err) {
    ElMessage.error(hsErrorMessage(err, '加载失败'));
  } finally {
    loading.value = false;
  }
}

onMounted(async () => {
  await load();
  try {
    depts.value = (await fetchHsDepts()).items;
  } catch {
    depts.value = [];
  }
  await searchMembers('');
});

watch(() => props.system.id, load);

async function searchMembers(keyword: string) {
  memberLoading.value = true;
  try {
    const list = (await fetchHsMembers(keyword || undefined)).items;
    const have = new Set(list.map((m) => m.user_id));
    const selected = new Set(rows.value.filter((r) => r.subject_type === 'user').map((r) => Number(r.subject_id)));
    members.value = [...members.value.filter((m) => selected.has(m.user_id) && !have.has(m.user_id)), ...list];
  } catch {
    // 保留现有
  } finally {
    memberLoading.value = false;
  }
}

function addRow() {
  rows.value.push({
    permission: permissions.value[0]?.key ?? '',
    subject_type: 'level',
    subject_id: 'employee',
    data_scope: 'self',
  });
}

function removeRow(i: number) {
  rows.value.splice(i, 1);
}

function onSubjectTypeChange(row: HsRoleMapping) {
  row.subject_id = row.subject_type === 'level' ? 'employee' : '';
}

function deptIdModel(row: HsRoleMapping) {
  return row.subject_id ? Number(row.subject_id) : undefined;
}

const invalid = computed(() =>
  rows.value.some((r) => !r.permission || (r.subject_type !== 'all' && !r.subject_id)),
);

async function save() {
  if (invalid.value) {
    ElMessage.warning('有未填完整的行');
    return;
  }
  saving.value = true;
  try {
    const data = await putHsRoleMappings(
      props.system.id,
      rows.value.map((r) => ({
        permission: r.permission,
        subject_type: r.subject_type,
        subject_id: r.subject_type === 'all' ? '' : String(r.subject_id),
        data_scope: r.data_scope,
      })),
    );
    rows.value = data.mappings.map((m) => ({ ...m, subject_id: m.subject_id ?? '' }));
    ElMessage.success('已保存，沙箱内 1 分钟内生效');
  } catch (err) {
    ElMessage.error(hsErrorMessage(err, '保存失败'));
  } finally {
    saving.value = false;
  }
}
</script>

<template>
  <div v-loading="loading">
    <ElAlert
      type="info"
      :closable="false"
      show-icon
      class="mb-12px"
      title="同一个人命中多条映射时取最宽的数据范围；企业超级管理员天然拥有全部权限点与全部数据，无需配置。"
    />
    <div v-if="permissions.length" class="mb-12px flex flex-wrap gap-6px">
      <ElTag v-for="p in permissions" :key="p.key" size="small" effect="plain">
        <span class="font-mono">{{ p.key }}</span>
        <span class="ml-4px">{{ p.label }}</span>
      </ElTag>
    </div>
    <ElEmpty v-else-if="!loading" description="系统还没部署，部署后会从 hardsys.json 读到权限点并生成默认映射" :image-size="80" />

    <ElTable v-if="permissions.length" :data="rows" size="small" style="width: 100%">
      <ElTableColumn label="权限点" min-width="180">
        <template #default="{ row }">
          <ElSelect v-model="row.permission" size="small" style="width: 100%">
            <ElOption v-for="p in permissions" :key="p.key" :label="`${p.label}（${p.key}）`" :value="p.key" />
          </ElSelect>
        </template>
      </ElTableColumn>
      <ElTableColumn label="授予谁" width="120">
        <template #default="{ row }">
          <ElSelect v-model="row.subject_type" size="small" @change="onSubjectTypeChange(row)">
            <ElOption v-for="s in SUBJECTS" :key="s.value" :label="s.label" :value="s.value" />
          </ElSelect>
        </template>
      </ElTableColumn>
      <ElTableColumn label="对象" min-width="180">
        <template #default="{ row }">
          <span v-if="row.subject_type === 'all'" class="text-12px text-#909399">企业全体成员</span>
          <ElSelect v-else-if="row.subject_type === 'level'" v-model="row.subject_id" size="small" style="width: 100%">
            <ElOption v-for="l in LEVELS" :key="l.value" :label="l.label" :value="l.value" />
          </ElSelect>
          <ElTreeSelect
            v-else-if="row.subject_type === 'dept'"
            :model-value="deptIdModel(row)"
            :data="depts"
            :props="{ label: 'name', children: 'children' }"
            node-key="id"
            value-key="id"
            check-strictly
            filterable
            size="small"
            placeholder="选择部门"
            style="width: 100%"
            @update:model-value="(v: number | undefined) => (row.subject_id = v ? String(v) : '')"
          />
          <ElSelect
            v-else
            :model-value="row.subject_id ? Number(row.subject_id) : undefined"
            size="small"
            filterable
            remote
            :remote-method="searchMembers"
            :loading="memberLoading"
            placeholder="搜索成员"
            style="width: 100%"
            @update:model-value="(v: number | undefined) => (row.subject_id = v ? String(v) : '')"
          >
            <ElOption v-for="m in members" :key="m.user_id" :label="m.display_name || `#${m.user_id}`" :value="m.user_id" />
          </ElSelect>
        </template>
      </ElTableColumn>
      <ElTableColumn label="数据范围" width="130">
        <template #default="{ row }">
          <ElSelect v-model="row.data_scope" size="small">
            <ElOption v-for="s in SCOPES" :key="s.value" :label="s.label" :value="s.value">
              <span>{{ s.label }}</span>
              <span class="ml-6px text-12px text-#909399">{{ s.hint }}</span>
            </ElOption>
          </ElSelect>
        </template>
      </ElTableColumn>
      <ElTableColumn width="56">
        <template #default="{ $index }">
          <ElButton link type="danger" :icon="Delete" @click="removeRow($index)" />
        </template>
      </ElTableColumn>
    </ElTable>

    <div v-if="permissions.length" class="mt-12px flex items-center gap-8px">
      <ElButton :icon="Plus" @click="addRow">加一条</ElButton>
      <ElButton type="primary" :loading="saving" :disabled="invalid" @click="save">保存</ElButton>
    </div>
  </div>
</template>
