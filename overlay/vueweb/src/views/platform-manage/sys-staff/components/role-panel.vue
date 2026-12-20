<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import {
  ElAlert,
  ElButton,
  ElCard,
  ElCheckbox,
  ElDialog,
  ElForm,
  ElFormItem,
  ElInput,
  ElMessage,
  ElMessageBox,
  ElTable,
  ElTableColumn,
  ElTag,
} from 'element-plus';
import {
  type OpsPermissionTree,
  type OpsRole,
  type OpsRoleDetail,
  type SodConflict,
  checkSod,
  fetchPermissionTree,
  fetchRole,
  fetchRoles,
  opsErrorMessage,
  submitRoleCreate,
  submitRoleDelete,
  submitRoleUpdate,
  withOpsVerify,
} from '@/service/api/ops';
import { filterTree, groupState, levelMeta, permDiff, sodText, toggleGroup } from './staff-view';

/**
 * 平台后台 Y1（F1 / F2）：角色与权限点。新建 / 修改 / 删除都是 L3 变更单（2FA + 另一位员工复核，见「待复核」）。
 * 超级管理员角色锁定（动态拥有全部权限点）；内置角色可改权限点、不能删。
 */
const props = defineProps<{ canEdit: boolean }>();
const emit = defineEmits<{ submitted: [] }>();

const roles = ref<OpsRole[]>([]);
const permTotal = ref(0);
const tree = ref<OpsPermissionTree | null>(null);
const loading = ref(false);
const error = ref('');

async function load() {
  loading.value = true;
  error.value = '';
  try {
    const [r, t] = await Promise.all([fetchRoles(), tree.value ? Promise.resolve(tree.value) : fetchPermissionTree()]);
    roles.value = r.items;
    permTotal.value = r.perm_total;
    tree.value = t;
  } catch (e) {
    error.value = opsErrorMessage(e, '加载失败');
  } finally {
    loading.value = false;
  }
}

defineExpose({ reload: load });
onMounted(load);

// ------------------------------------------------------------------ 编辑
const dialog = ref(false);
const editing = ref<OpsRoleDetail | null>(null);
const readonly = ref(false);
const form = ref({ name: '', description: '', note: '' });
const picked = ref<Set<string>>(new Set());
const kw = ref('');
const conflicts = ref<SodConflict[]>([]);
const saving = ref(false);
const groups = computed(() => filterTree(tree.value, kw.value));
const diff = computed(() => (editing.value ? permDiff(editing.value.permissions, [...picked.value]) : null));

async function open(row: OpsRole | null, view = false) {
  editing.value = null;
  readonly.value = view || Boolean(row?.locked);
  kw.value = '';
  conflicts.value = [];
  form.value = { name: '', description: '', note: '' };
  picked.value = new Set();
  if (row) {
    try {
      const d = await fetchRole(row.id);
      editing.value = d;
      form.value = { name: d.name, description: d.description ?? '', note: '' };
      picked.value = new Set(d.permissions);
      conflicts.value = d.sod;
    } catch (e) {
      ElMessage.error(opsErrorMessage(e, '加载角色失败'));
      return;
    }
  }
  dialog.value = true;
}

function toggle(key: string, on: boolean) {
  const next = new Set(picked.value);
  if (on) next.add(key);
  else next.delete(key);
  picked.value = next;
  void refreshSod();
}

function toggleAll(items: OpsPermissionTree['groups'][number]['items'], on: boolean) {
  picked.value = toggleGroup(items, picked.value, on);
  void refreshSod();
}

let sodTimer: ReturnType<typeof setTimeout> | undefined;
function refreshSod() {
  clearTimeout(sodTimer);
  sodTimer = setTimeout(async () => {
    try {
      conflicts.value = (await checkSod({ permissions: [...picked.value] })).conflicts;
    } catch {
      /* 提示用，失败不打断编辑 */
    }
  }, 300);
}

async function save() {
  if (!form.value.name.trim()) return;
  saving.value = true;
  try {
    const perms = [...picked.value].sort();
    if (editing.value) {
      const id = editing.value.id;
      await withOpsVerify(h =>
        submitRoleUpdate(id, { name: form.value.name.trim(), description: form.value.description, permissions: perms, note: form.value.note || undefined }, h),
      );
    } else {
      await withOpsVerify(h =>
        submitRoleCreate({ name: form.value.name.trim(), description: form.value.description, permissions: perms, note: form.value.note || undefined }, h),
      );
    }
    ElMessage.success('已提交变更单，等待另一位员工复核');
    dialog.value = false;
    emit('submitted');
    await load();
  } catch (e) {
    if ((e as Error)?.message !== 'cancelled') ElMessage.error(opsErrorMessage(e, '提交失败'));
  } finally {
    saving.value = false;
  }
}

async function remove(row: OpsRole) {
  const r = await ElMessageBox.prompt(`删除角色「${row.name}」需要另一位员工复核。请填写原因：`, '删除角色', {
    inputPattern: /\S{2,}/,
    inputErrorMessage: '至少 2 个字',
    confirmButtonText: '提交',
    cancelButtonText: '取消',
  }).catch(() => null);
  if (!r) return;
  try {
    await withOpsVerify(h => submitRoleDelete(row.id, r.value, h));
    ElMessage.success('已提交删除变更单');
    emit('submitted');
    await load();
  } catch (e) {
    if ((e as Error)?.message !== 'cancelled') ElMessage.error(opsErrorMessage(e, '提交失败'));
  }
}
</script>

<template>
  <ElCard shadow="never">
    <template #header>
      <div class="flex items-center justify-between">
        <span class="font-600">角色（共 {{ roles.length }} 个，权限点 {{ permTotal }} 个）</span>
        <div class="flex gap-2">
          <ElButton size="small" :loading="loading" @click="load">刷新</ElButton>
          <ElButton v-if="props.canEdit" size="small" type="primary" @click="open(null)">新建角色</ElButton>
        </div>
      </div>
    </template>
    <ElAlert v-if="error" type="error" :title="error" :closable="false" class="mb-3" />
    <ElTable v-loading="loading" :data="roles" size="small">
      <ElTableColumn label="角色" min-width="180">
        <template #default="{ row }">
          <span class="font-500">{{ row.name }}</span>
          <ElTag v-if="row.locked" size="small" type="danger" class="ml-1">锁定</ElTag>
          <ElTag v-else-if="row.builtin" size="small" type="info" class="ml-1">内置</ElTag>
          <div class="text-12px text-gray-400">{{ row.code }}</div>
        </template>
      </ElTableColumn>
      <ElTableColumn label="说明" prop="description" min-width="220" show-overflow-tooltip />
      <ElTableColumn label="权限点" width="90" align="center">
        <template #default="{ row }">{{ row.locked ? '全部' : row.perm_count }}</template>
      </ElTableColumn>
      <ElTableColumn label="员工" prop="staff_count" width="70" align="center" />
      <ElTableColumn label="" width="200" align="right">
        <template #default="{ row }">
          <ElTag v-if="row.pending_change_id" size="small" type="warning" class="mr-2">待复核 #{{ row.pending_change_id }}</ElTag>
          <ElButton size="small" link @click="open(row, true)">查看</ElButton>
          <template v-if="props.canEdit && !row.locked && !row.pending_change_id">
            <ElButton size="small" link type="primary" @click="open(row)">修改</ElButton>
            <ElButton v-if="!row.builtin" size="small" link type="danger" @click="remove(row)">删除</ElButton>
          </template>
        </template>
      </ElTableColumn>
    </ElTable>

    <ElDialog v-model="dialog" :title="editing ? (readonly ? `角色：${editing.name}` : `修改角色：${editing.name}`) : '新建角色'" width="820px" destroy-on-close>
      <ElForm label-width="80px">
        <ElFormItem label="名称" required>
          <ElInput v-model="form.name" maxlength="64" :disabled="readonly" />
        </ElFormItem>
        <ElFormItem label="说明">
          <ElInput v-model="form.description" maxlength="500" :disabled="readonly" />
        </ElFormItem>
        <ElFormItem v-if="editing?.locked" label="权限点">
          <span>超级管理员动态拥有全部权限点（含今后新增的），不能修改。</span>
        </ElFormItem>
        <ElFormItem v-else :label="`权限点（${picked.size}）`">
          <div class="w-full">
            <ElInput v-model="kw" size="small" placeholder="按名称或 key 筛选" clearable class="mb-2 w-260px" />
            <div class="max-h-360px overflow-auto border border-gray-200 rounded p-2">
              <div v-for="g in groups" :key="g.key" class="mb-2">
                <ElCheckbox
                  :model-value="groupState(g.items, picked) === 'all'"
                  :indeterminate="groupState(g.items, picked) === 'some'"
                  :disabled="readonly"
                  @change="(v: unknown) => toggleAll(g.items, Boolean(v))"
                >
                  <span class="font-600">{{ g.title }}</span>
                </ElCheckbox>
                <div class="flex flex-wrap pl-6">
                  <ElCheckbox
                    v-for="p in g.items"
                    :key="p.key"
                    :model-value="picked.has(p.key)"
                    :disabled="readonly"
                    class="w-1/2 !mr-0"
                    @change="(v: unknown) => toggle(p.key, Boolean(v))"
                  >
                    <span :title="p.key">{{ p.name }}</span>
                    <ElTag v-if="p.level >= 2" size="small" :type="levelMeta(p.level).type" class="ml-1">{{ levelMeta(p.level).label }}</ElTag>
                  </ElCheckbox>
                </div>
              </div>
            </div>
          </div>
        </ElFormItem>
        <ElFormItem v-if="conflicts.length" label="职责分离">
          <div>
            <div v-for="c in conflicts" :key="c.code" class="text-12px" :class="c.level === 'block' ? 'text-red-500' : 'text-orange-500'">{{ sodText(c) }}</div>
            <div class="text-12px text-gray-400">角色本身允许保存；把它授给员工时，「禁止」级冲突会被拦下（超级管理员可填原因强制）。</div>
          </div>
        </ElFormItem>
        <ElFormItem v-if="!readonly && diff" label="本次变化">
          <span class="text-12px">新增 {{ diff.added.length }} 个，移除 {{ diff.removed.length }} 个</span>
        </ElFormItem>
        <ElFormItem v-if="!readonly" label="备注">
          <ElInput v-model="form.note" type="textarea" :rows="2" maxlength="500" placeholder="给复核人看的说明（可选）" />
        </ElFormItem>
      </ElForm>
      <template #footer>
        <ElButton @click="dialog = false">{{ readonly ? '关闭' : '取消' }}</ElButton>
        <ElButton v-if="!readonly" type="primary" :loading="saving" :disabled="!form.name.trim()" @click="save">二次验证并提交</ElButton>
      </template>
    </ElDialog>
  </ElCard>
</template>
