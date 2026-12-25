<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import {
  ElAlert,
  ElButton,
  ElCard,
  ElCheckbox,
  ElCheckboxGroup,
  ElDatePicker,
  ElDialog,
  ElForm,
  ElFormItem,
  ElInput,
  ElInputNumber,
  ElMessage,
  ElMessageBox,
  ElOption,
  ElSelect,
  ElTable,
  ElTableColumn,
  ElTag,
} from 'element-plus';
import {
  type OpsRole,
  type OpsStaff,
  type SodConflict,
  type StaffStatus,
  checkSod,
  createStaff,
  fetchRoles,
  fetchStaff,
  fetchStaffList,
  opsErrorMessage,
  resetStaffTotp,
  setStaffStatus,
  submitStaffIdentity,
  submitStaffRoles,
  updateStaff,
  updateStaffScopes,
  withOpsVerify,
} from '@/service/api/ops';
import { STATUS_OPTIONS, hasBlocking, overrideReasonError, scopeText, sodText, staffStatusMeta } from './staff-view';

/**
 * 平台后台 Y1（F1 / F2 / F3）：平台员工。员工 = 平台企业里的一个登录账号（linked_user_id），一人一条。
 * 授角色是 L3 变更单（2FA + 另一位员工复核）；停用 / 离职立即生效（离职收回全部角色与 2FA）；超级管理员只能由超级管理员管理。
 */
const props = defineProps<{ canEdit: boolean; canGrant: boolean; isSuper: boolean; myStaffId: number | null }>();
const emit = defineEmits<{ submitted: [] }>();

const items = ref<OpsStaff[]>([]);
const roles = ref<OpsRole[]>([]);
const status = ref<StaffStatus | ''>('active');
const q = ref('');
const loading = ref(false);
const error = ref('');

async function load() {
  loading.value = true;
  error.value = '';
  try {
    const [s, r] = await Promise.all([fetchStaffList({ status: status.value, q: q.value.trim() }), roles.value.length ? null : fetchRoles()]);
    items.value = s.items;
    reviewStrict.value = s.review_strict === true;
    if (r) roles.value = r.items;
  } catch (e) {
    error.value = opsErrorMessage(e, '加载失败');
  } finally {
    loading.value = false;
  }
}

defineExpose({ reload: load });
onMounted(load);

const self = (row: OpsStaff) => props.myStaffId !== null && row.id === props.myStaffId;
const touchable = (row: OpsStaff) => props.canEdit && !self(row) && (props.isSuper || !row.is_super);

// ------------------------------------------------------------------ 新增 / 修改
const editDialog = ref(false);
const editingId = ref<number | null>(null);
const form = ref<{ linked_user_id: number | undefined; name: string; note: string; expires_at: string | null }>({
  linked_user_id: undefined,
  name: '',
  note: '',
  expires_at: null,
});
const saving = ref(false);

function openEdit(row: OpsStaff | null) {
  editingId.value = row?.id ?? null;
  form.value = row
    ? { linked_user_id: row.linked_user_id, name: row.name, note: row.note ?? '', expires_at: row.expires_at }
    : { linked_user_id: undefined, name: '', note: '', expires_at: null };
  editDialog.value = true;
}

async function saveEdit() {
  if (!form.value.name.trim() || (!editingId.value && !form.value.linked_user_id)) return;
  saving.value = true;
  try {
    if (editingId.value) {
      await updateStaff(editingId.value, { name: form.value.name.trim(), note: form.value.note || null, expires_at: form.value.expires_at });
    } else {
      await createStaff({
        linked_user_id: Number(form.value.linked_user_id),
        name: form.value.name.trim(),
        note: form.value.note || null,
        expires_at: form.value.expires_at,
      });
    }
    ElMessage.success(editingId.value ? '已保存' : '已添加，接下来给他授角色');
    editDialog.value = false;
    await load();
  } catch (e) {
    ElMessage.error(opsErrorMessage(e, '保存失败'));
  } finally {
    saving.value = false;
  }
}

// ------------------------------------------------------------------ 状态
async function changeStatus(row: OpsStaff, action: 'disable' | 'enable' | 'leave') {
  const label = { disable: '停用', enable: '启用', leave: '办理离职' }[action];
  const tip = action === 'leave' ? '离职会收回全部角色、数据范围与二次验证，且不能直接再启用。' : '';
  const r = await ElMessageBox.prompt(`${label}员工「${row.name}」？${tip}原因（可选）：`, label, {
    confirmButtonText: label,
    cancelButtonText: '取消',
    inputValue: '',
  }).catch(() => null);
  if (!r) return;
  try {
    await setStaffStatus(row.id, action, r.value);
    ElMessage.success(`已${label}`);
    await load();
  } catch (e) {
    ElMessage.error(opsErrorMessage(e, `${label}失败`));
  }
}

async function resetTotp(row: OpsStaff) {
  const ok = await ElMessageBox.confirm(`重置「${row.name}」的二次验证？他需要重新扫码绑定。`, '重置二次验证', { type: 'warning' }).catch(() => null);
  if (!ok) return;
  try {
    await withOpsVerify(h => resetStaffTotp(row.id, h));
    ElMessage.success('已重置');
    await load();
  } catch (e) {
    if ((e as Error)?.message !== 'cancelled') ElMessage.error(opsErrorMessage(e, '重置失败'));
  }
}

// ------------------------------------------------------------------ 授角色（变更单）
const roleDialog = ref(false);
const roleTarget = ref<OpsStaff | null>(null);
const roleIds = ref<number[]>([]);
const roleNote = ref('');
const overrideReason = ref('');
const conflicts = ref<SodConflict[]>([]);
const blocked = computed(() => hasBlocking(conflicts.value));
const submitting = ref(false);
const grantable = computed(() => roles.value.filter(r => props.isSuper || r.code !== 'super_admin'));

async function openRoles(row: OpsStaff) {
  roleTarget.value = row;
  roleIds.value = row.roles.map(r => r.id);
  roleNote.value = '';
  overrideReason.value = '';
  conflicts.value = [];
  roleDialog.value = true;
  try {
    conflicts.value = (await fetchStaff(row.id)).sod;
  } catch {
    /* 提示用 */
  }
}

async function onRolesChange() {
  try {
    conflicts.value = (await checkSod({ role_ids: roleIds.value })).conflicts;
  } catch {
    conflicts.value = [];
  }
}

async function submitRoles() {
  const t = roleTarget.value;
  if (!t) return;
  if (blocked.value && (!props.isSuper || overrideReasonError(overrideReason.value))) return;
  submitting.value = true;
  try {
    await withOpsVerify(h =>
      submitStaffRoles(
        t.id,
        { role_ids: roleIds.value, note: roleNote.value || undefined, sod_override_reason: blocked.value ? overrideReason.value.trim() : undefined },
        h,
      ),
    );
    ElMessage.success('已提交授角色变更单，等待另一位员工复核');
    roleDialog.value = false;
    emit('submitted');
    await load();
  } catch (e) {
    if ((e as Error)?.message !== 'cancelled') ElMessage.error(opsErrorMessage(e, '提交失败'));
  } finally {
    submitting.value = false;
  }
}

// ------------------------------------------------------------------ 证件登记（R18：双审按「人」判断）
const idDialog = ref(false);
/** 后端支持登记证件才显示这一列（老版本 ops-service 不返回 identity） */
const hasIdentity = computed(() => items.value.some(s => s.identity !== undefined));
/** 双审严格模式：开着时没登记证件的员工不能审核 */
const reviewStrict = ref(false);
const idTarget = ref<OpsStaff | null>(null);
/** 已登记过证件：这次是更换，不是第一次登记 */
const idChanging = computed(() => Boolean(idTarget.value?.identity?.registered));
const idForm = ref<{ id_type: 'id_card' | 'passport' | 'hk_mo_tw' | 'other'; id_number: string; note: string }>({ id_type: 'id_card', id_number: '', note: '' });

function openIdentity(row: OpsStaff) {
  idTarget.value = row;
  idForm.value = { id_type: 'id_card', id_number: '', note: '' };
  idDialog.value = true;
}

async function submitIdentity() {
  const t = idTarget.value;
  if (!t || !idForm.value.id_number.trim()) return;
  submitting.value = true;
  try {
    const body = { id_type: idForm.value.id_type, id_number: idForm.value.id_number.trim(), note: idForm.value.note || undefined };
    await withOpsVerify(h => submitStaffIdentity(t.id, body, h));
    ElMessage.success('已提交证件登记单，等待另一位超级管理员复核');
    idDialog.value = false;
    emit('submitted');
    await load();
  } catch (e) {
    if ((e as Error)?.message !== 'cancelled') ElMessage.error(opsErrorMessage(e, '提交失败'));
  } finally {
    idForm.value.id_number = '';
    submitting.value = false;
  }
}

// ------------------------------------------------------------------ 数据范围（本波只存储与下发）
const scopeDialog = ref(false);
const scopeTarget = ref<OpsStaff | null>(null);
const scopeRows = ref<{ module: string; type: string; ids: string; expires_at: string | null }[]>([]);
const scopeText2 = ref('');

async function openScopes(row: OpsStaff) {
  scopeTarget.value = row;
  scopeRows.value = [];
  scopeText2.value = '';
  try {
    const d = await fetchStaff(row.id);
    scopeText2.value = scopeText(d.scopes);
    scopeRows.value = Object.entries(d.scopes).map(([m, s]) => ({ module: m, type: s.type, ids: s.ids.join(','), expires_at: s.expires_at }));
  } catch (e) {
    ElMessage.error(opsErrorMessage(e));
    return;
  }
  scopeDialog.value = true;
}

async function saveScopes() {
  const t = scopeTarget.value;
  if (!t) return;
  const body = scopeRows.value.map(r => ({
    module: r.module,
    type: r.type,
    ids: r.type === 'all' ? [] : r.ids.split(/[,，\s]+/).map(Number).filter(n => Number.isInteger(n) && n > 0),
    expires_at: r.expires_at,
  }));
  try {
    await updateStaffScopes(t.id, body);
    ElMessage.success('数据范围已保存');
    scopeDialog.value = false;
  } catch (e) {
    ElMessage.error(opsErrorMessage(e, '保存失败'));
  }
}
</script>

<template>
  <ElCard shadow="never">
    <template #header>
      <div class="flex flex-wrap items-center justify-between gap-2">
        <div class="flex items-center gap-2">
          <ElSelect v-model="status" size="small" class="w-110px" @change="load">
            <ElOption v-for="o in STATUS_OPTIONS" :key="o.value" :label="o.label" :value="o.value" />
          </ElSelect>
          <ElInput v-model="q" size="small" placeholder="姓名 / 用户 ID / 员工号" clearable class="w-200px" @keyup.enter="load" @clear="load" />
          <ElButton size="small" :loading="loading" @click="load">查询</ElButton>
        </div>
        <ElButton v-if="props.canEdit" size="small" type="primary" @click="openEdit(null)">添加员工</ElButton>
      </div>
    </template>
    <ElAlert v-if="error" type="error" :title="error" :closable="false" class="mb-3" />
    <ElTable v-loading="loading" :data="items" size="small" empty-text="没有员工">
      <ElTableColumn label="员工" min-width="160">
        <template #default="{ row }">
          <span class="font-500">{{ row.name }}</span>
          <ElTag v-if="self(row)" size="small" class="ml-1">我</ElTag>
          <div class="text-12px text-gray-400">员工号 {{ row.id }} · 用户 {{ row.linked_user_id }}</div>
        </template>
      </ElTableColumn>
      <ElTableColumn label="状态" width="90">
        <template #default="{ row }">
          <ElTag size="small" :type="staffStatusMeta(row).type">{{ staffStatusMeta(row).label }}</ElTag>
        </template>
      </ElTableColumn>
      <ElTableColumn label="角色" min-width="220">
        <template #default="{ row }">
          <ElTag v-for="r in row.roles" :key="r.id" size="small" :type="r.code === 'super_admin' ? 'danger' : undefined" class="mb-1 mr-1">{{ r.name }}</ElTag>
          <ElTag v-if="row.pending_change_id" size="small" type="warning">待复核 #{{ row.pending_change_id }}</ElTag>
        </template>
      </ElTableColumn>
      <ElTableColumn label="2FA" width="70" align="center">
        <template #default="{ row }">
          <ElTag size="small" :type="row.totp_enabled ? 'success' : 'info'">{{ row.totp_enabled ? '已开' : '未开' }}</ElTag>
        </template>
      </ElTableColumn>
      <ElTableColumn v-if="hasIdentity" label="证件" width="150">
        <template #default="{ row }">
          <ElTag v-if="row.identity?.registered" size="small" type="success">{{ row.identity.hint }}</ElTag>
          <ElTag v-else size="small" :type="reviewStrict ? 'warning' : 'info'">{{ reviewStrict ? '未登记（不能审核）' : '未登记' }}</ElTag>
        </template>
      </ElTableColumn>
      <ElTableColumn label="到期" width="110">
        <template #default="{ row }">{{ row.expires_at ? row.expires_at.slice(0, 10) : '—' }}</template>
      </ElTableColumn>
      <ElTableColumn label="" width="300" align="right">
        <template #default="{ row }">
          <template v-if="row.status !== 'left'">
            <ElButton v-if="props.canGrant && !self(row) && !row.pending_change_id && (props.isSuper || !row.is_super)" size="small" link type="primary" @click="openRoles(row)">
              授角色
            </ElButton>
            <ElButton v-if="hasIdentity && props.isSuper && !self(row) && !row.pending_change_id" size="small" link type="primary" @click="openIdentity(row)">
              {{ row.identity?.registered ? '改证件' : '登记证件' }}
            </ElButton>
            <ElButton v-if="touchable(row)" size="small" link @click="openEdit(row)">修改</ElButton>
            <ElButton v-if="touchable(row)" size="small" link @click="openScopes(row)">数据范围</ElButton>
            <ElButton v-if="touchable(row) && row.totp_enabled" size="small" link type="warning" @click="resetTotp(row)">重置2FA</ElButton>
            <ElButton v-if="touchable(row) && row.status === 'active'" size="small" link type="warning" @click="changeStatus(row, 'disable')">停用</ElButton>
            <ElButton v-if="touchable(row) && row.status === 'disabled'" size="small" link type="success" @click="changeStatus(row, 'enable')">启用</ElButton>
            <ElButton v-if="touchable(row)" size="small" link type="danger" @click="changeStatus(row, 'leave')">离职</ElButton>
          </template>
        </template>
      </ElTableColumn>
    </ElTable>

    <ElDialog v-model="editDialog" :title="editingId ? '修改员工' : '添加员工'" width="480px" destroy-on-close>
      <ElForm label-width="90px">
        <ElFormItem label="登录用户 ID" required>
          <ElInputNumber v-model="form.linked_user_id" :min="1" :controls="false" :disabled="Boolean(editingId)" class="w-200px" />
          <div class="text-12px text-gray-400">必须是平台企业的成员（在「成员管理」里能看到用户 ID）</div>
        </ElFormItem>
        <ElFormItem label="姓名" required>
          <ElInput v-model="form.name" maxlength="64" />
        </ElFormItem>
        <ElFormItem label="到期日">
          <ElDatePicker v-model="form.expires_at" type="date" value-format="YYYY-MM-DD" placeholder="不填 = 长期" clearable />
        </ElFormItem>
        <ElFormItem label="备注">
          <ElInput v-model="form.note" type="textarea" :rows="2" maxlength="500" />
        </ElFormItem>
      </ElForm>
      <template #footer>
        <ElButton @click="editDialog = false">取消</ElButton>
        <ElButton type="primary" :loading="saving" :disabled="!form.name.trim() || (!editingId && !form.linked_user_id)" @click="saveEdit">保存</ElButton>
      </template>
    </ElDialog>

    <ElDialog v-model="roleDialog" :title="roleTarget ? `授角色：${roleTarget.name}` : '授角色'" width="560px" destroy-on-close>
      <ElCheckboxGroup v-model="roleIds" @change="onRolesChange">
        <div v-for="r in grantable" :key="r.id" class="mb-1">
          <ElCheckbox :value="r.id">
            {{ r.name }}
            <span class="text-12px text-gray-400">{{ r.description }}</span>
          </ElCheckbox>
        </div>
      </ElCheckboxGroup>
      <div v-if="conflicts.length" class="mt-2">
        <div v-for="c in conflicts" :key="c.code" class="text-12px" :class="c.level === 'block' ? 'text-red-500' : 'text-orange-500'">{{ sodText(c) }}</div>
        <ElAlert v-if="blocked && !props.isSuper" type="error" :closable="false" class="mt-2" title="职责分离冲突：不能把这组角色同授一人（只有超级管理员可填原因强制）" />
        <ElFormItem v-if="blocked && props.isSuper" label="强制原因" class="mt-2" :error="overrideReason ? overrideReasonError(overrideReason) : ''">
          <ElInput v-model="overrideReason" maxlength="200" placeholder="为什么必须同授（2–200 字，记审计）" />
        </ElFormItem>
      </div>
      <ElInput v-model="roleNote" type="textarea" :rows="2" maxlength="500" placeholder="给复核人看的说明（可选）" class="mt-3" />
      <ElAlert type="info" :closable="false" class="mt-3" title="提交后由另一位有「复核角色变更」权限的员工批准才生效；提交与复核都要二次验证。" />
      <template #footer>
        <ElButton @click="roleDialog = false">取消</ElButton>
        <ElButton
          type="primary"
          :loading="submitting"
          :disabled="blocked && (!props.isSuper || Boolean(overrideReasonError(overrideReason)))"
          @click="submitRoles"
        >
          二次验证并提交
        </ElButton>
      </template>
    </ElDialog>

    <!-- 登记和更换分开说（RT3 第三轮，OB 交接单第十四节）；规则按 ops-service RoleChangeService::submitIdentity / staff.identity 复核 -->
    <ElDialog v-model="idDialog" :title="`${idChanging ? '更换证件' : '登记证件'}${idTarget ? `：${idTarget.name}` : ''}`" width="480px" destroy-on-close>
      <ElAlert
        type="info"
        :closable="false"
        class="mb-3"
        title="请当面核对本人证件后录入。系统只保存加密摘要和末四位，用来识别同一个人的多个账号；提交后由另一位登记过证件的超级管理员复核才生效。优先用身份证。"
      />
      <ElAlert v-if="idChanging" type="warning" :closable="false" class="mb-3" :title="`现在登记的是「${idTarget?.identity?.hint || '已登记的证件'}」`">
        换证件也要另一位登记过证件的超级管理员复核。复核通过前仍按旧证件算；通过后旧证件作废，只认新证件（约 1 分钟后各服务生效）；复核被拒绝就还是旧证件。和现在登记的证件相同的不用提交。
      </ElAlert>
      <ElFormItem label="证件类型">
        <ElSelect v-model="idForm.id_type" class="w-200px">
          <ElOption label="居民身份证" value="id_card" />
          <ElOption label="护照" value="passport" />
          <ElOption label="港澳台通行证 / 居住证" value="hk_mo_tw" />
          <ElOption label="其他" value="other" />
        </ElSelect>
      </ElFormItem>
      <ElFormItem label="证件号">
        <ElInput v-model="idForm.id_number" maxlength="30" autocomplete="off" show-password placeholder="不回显，不保存原文" />
      </ElFormItem>
      <ElInput v-model="idForm.note" type="textarea" :rows="2" maxlength="500" placeholder="给复核人看的说明，例如在哪里核对的证件（可选）" />
      <template #footer>
        <ElButton @click="idDialog = false">取消</ElButton>
        <ElButton type="primary" :loading="submitting" :disabled="!idForm.id_number.trim()" @click="submitIdentity">二次验证并提交</ElButton>
      </template>
    </ElDialog>

    <ElDialog v-model="scopeDialog" :title="scopeTarget ? `数据范围：${scopeTarget.name}` : '数据范围'" width="620px" destroy-on-close>
      <ElAlert type="info" :closable="false" class="mb-3" title="本期只存储与下发（网关、客户中心可读到）；各业务接入过滤前等同「全部」。没登记的模块 = 全部。" />
      <div class="mb-2 text-12px text-gray-500">当前：{{ scopeText2 }}</div>
      <div v-for="(r, i) in scopeRows" :key="i" class="mb-2 flex items-center gap-2">
        <ElSelect v-model="r.module" size="small" class="w-120px">
          <ElOption label="企业客户" value="customer" />
          <ElOption label="合作伙伴" value="partner" />
          <ElOption label="全部模块" value="*" />
        </ElSelect>
        <ElSelect v-model="r.type" size="small" class="w-110px">
          <ElOption label="全部" value="all" />
          <ElOption label="指定客户" value="companies" />
          <ElOption label="指定伙伴" value="partners" />
        </ElSelect>
        <ElInput v-if="r.type !== 'all'" v-model="r.ids" size="small" placeholder="ID，用逗号分隔" class="w-180px" />
        <ElButton size="small" link type="danger" @click="scopeRows.splice(i, 1)">删除</ElButton>
      </div>
      <ElButton v-if="scopeRows.length < 3" size="small" @click="scopeRows.push({ module: 'customer', type: 'companies', ids: '', expires_at: null })">添加一条</ElButton>
      <template #footer>
        <ElButton @click="scopeDialog = false">取消</ElButton>
        <ElButton type="primary" @click="saveScopes">保存</ElButton>
      </template>
    </ElDialog>
  </ElCard>
</template>
