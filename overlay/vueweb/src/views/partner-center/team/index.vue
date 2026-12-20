<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import {
  ElAlert,
  ElButton,
  ElCheckbox,
  ElCheckboxGroup,
  ElDialog,
  ElEmpty,
  ElMessage,
  ElMessageBox,
  ElSkeleton,
  ElTable,
  ElTableColumn,
  ElTag,
} from 'element-plus';
import { Plus, Refresh } from '@element-plus/icons-vue';
import { MemberPickerCancelledError, openMemberPicker } from '@/features/member-picker';
import { formatDate } from '@/components/billing/billing-format';
import { ASSIGNABLE_STAFF_ROLES, STAFF_ROLES, handlePartnerError } from '@/components/partner';
import {
  addPartnerTeamMember,
  fetchPartnerMe,
  fetchPartnerTeam,
  removePartnerTeamMember,
  updatePartnerTeamMember,
} from '@/service/api/partner-core';

/**
 * 合作伙伴中心 · 团队分工（契约 §8 partner-center_team；§4 staffRoles；P6 B.3.2）。
 *
 * 从本企业成员里指派伙伴事务分工：伙伴事务管理员 / 合作管理 / 委托成员 / 伙伴财务（可多选）。
 * 企业超管自动拥有全部，不在这里配置。谁能改：超管与伙伴事务管理员；「伙伴事务管理员」只有超管能指派（防止管理员互相提权）。
 * 分工决定合作伙伴中心的子菜单与接口权限（网关菜单注入、partner-service 都按它判断），不复用企业的三级权限。
 */
defineOptions({ name: 'PartnerCenterTeam' });

const loading = ref(true);
const team = ref<Api.PartnerCore.TeamMember[]>([]);
const myRoles = ref<Api.PartnerCore.StaffRole[]>([]);
const notPartner = ref(false);

const isOwner = computed(() => myRoles.value.includes('SUPER_ADMIN'));
const canEdit = computed(() => isOwner.value || myRoles.value.includes('PARTNER_ADMIN'));

async function load() {
  loading.value = true;
  try {
    const me = await fetchPartnerMe();
    notPartner.value = !me.subject;
    myRoles.value = me.staff_roles;
    team.value = me.subject ? await fetchPartnerTeam() : [];
  } catch (e) {
    handlePartnerError(e, '团队加载失败');
  } finally {
    loading.value = false;
  }
}

onMounted(load);

/** 只有企业超管能指派 / 撤销的分工（A 的 ownerOnly：伙伴事务管理员与财务） */
const OWNER_ONLY: Api.PartnerCore.StaffRole[] = ['PARTNER_ADMIN', 'FINANCE'];

/** 当前用户可以勾 / 取消的分工 */
function assignable(role: Api.PartnerCore.StaffRole) {
  if (!canEdit.value) return false;
  return !OWNER_ONLY.includes(role) || isOwner.value;
}

// ---------- 编辑分工 ----------

const editVisible = ref(false);
const editing = ref<{ user_id: number; name: string; roles: Api.PartnerCore.StaffRole[]; isNew: boolean } | null>(null);
const saving = ref(false);

function openEdit(row: Api.PartnerCore.TeamMember) {
  editing.value = { user_id: row.user_id, name: row.name, roles: [...row.roles], isNew: false };
  editVisible.value = true;
}

async function addMember() {
  try {
    const { members } = await openMemberPicker({
      title: '选择要加入伙伴团队的成员',
      maxSelection: 1,
      selectedIds: [],
      blockFrozenSelection: true,
    });
    const p = members[0];
    if (!p) return;
    const userId = Number(p.platformUserId ?? p.id);
    if (!Number.isFinite(userId) || userId <= 0) {
      ElMessage.error('没有取到该成员的账号，请换一位成员');
      return;
    }
    const exist = team.value.find((t) => t.user_id === userId);
    if (exist) {
      openEdit(exist);
      return;
    }
    editing.value = { user_id: userId, name: p.name, roles: ['COOP_MANAGER'], isNew: true };
    editVisible.value = true;
  } catch (e) {
    if (e instanceof MemberPickerCancelledError) return;
    handlePartnerError(e, '选择成员失败');
  }
}

async function saveEdit() {
  const ed = editing.value;
  if (!ed) return;
  if (!ed.roles.length) {
    ElMessage.warning('至少选一项分工；要移出团队请用「移出」');
    return;
  }
  saving.value = true;
  try {
    // 姓名只能由前端带给 A（A 不查通讯录），添加和调整都带上
    if (ed.isNew) await addPartnerTeamMember(ed.user_id, ed.roles, ed.name);
    else await updatePartnerTeamMember(ed.user_id, ed.roles, ed.name);
    ElMessage.success('已保存');
    editVisible.value = false;
    await load();
  } catch (e) {
    handlePartnerError(e, '保存失败');
  } finally {
    saving.value = false;
  }
}

async function remove(row: Api.PartnerCore.TeamMember) {
  try {
    await ElMessageBox.confirm(
      `确定把「${row.name}」移出伙伴团队吗？移出后看不到合作伙伴中心的相关页面；指派给他的委托需要重新指派。`,
      '移出团队',
      { type: 'warning' },
    );
  } catch {
    return;
  }
  try {
    await removePartnerTeamMember(row.user_id);
    ElMessage.success('已移出');
    await load();
  } catch (e) {
    handlePartnerError(e, '移出失败');
  }
}
</script>

<template>
  <div class="pp-page">
    <header class="pp-head">
      <div>
        <h2>团队分工</h2>
        <p>从本企业成员中指派谁来处理伙伴事务。企业超管自动拥有全部权限。</p>
      </div>
      <div class="pp-head__actions">
        <ElButton :icon="Refresh" :loading="loading" @click="load">刷新</ElButton>
        <ElButton v-if="canEdit && !notPartner" type="primary" :icon="Plus" @click="addMember">添加成员</ElButton>
      </div>
    </header>

    <ElAlert v-if="!loading && !notPartner && !canEdit" type="info" :closable="false" show-icon title="只有企业超管和伙伴事务管理员可以调整分工。" />

    <section class="pp-card tm-roles">
      <div v-for="(meta, code) in STAFF_ROLES" :key="code" class="tm-roles__item">
        <ElTag :type="code === 'SUPER_ADMIN' ? 'danger' : 'primary'" effect="plain">{{ meta.label }}</ElTag>
        <span class="pp-muted">{{ meta.desc }}</span>
      </div>
    </section>

    <ElSkeleton v-if="loading && !team.length" :rows="5" animated />
    <section v-else-if="notPartner" class="pp-card">
      <ElEmpty description="当前企业还不是合作伙伴" />
    </section>
    <section v-else class="pp-card">
      <ElTable :data="team" empty-text="还没有指派成员">
        <ElTableColumn label="成员" min-width="160">
          <template #default="{ row }">
            <strong>{{ row.name }}</strong>
            <div class="pp-muted">{{ row.mobile || '' }}</div>
          </template>
        </ElTableColumn>
        <ElTableColumn label="分工" min-width="300">
          <template #default="{ row }">
            <div class="tm-tags">
              <ElTag v-for="r in row.roles" :key="r" size="small" :type="r === 'SUPER_ADMIN' ? 'danger' : 'primary'" effect="light">
                {{ STAFF_ROLES[r as Api.PartnerCore.StaffRole]?.label ?? r }}
              </ElTag>
            </div>
          </template>
        </ElTableColumn>
        <ElTableColumn label="加入时间" width="120">
          <template #default="{ row }">{{ formatDate(row.created_at) }}</template>
        </ElTableColumn>
        <ElTableColumn v-if="canEdit" label="操作" width="140" fixed="right">
          <template #default="{ row }">
            <template v-if="!row.locked && !row.roles.includes('SUPER_ADMIN')">
              <ElButton link type="primary" @click="openEdit(row)">调整</ElButton>
              <ElButton
                link
                type="danger"
                :disabled="row.roles.some((r: Api.PartnerCore.StaffRole) => OWNER_ONLY.includes(r)) && !isOwner"
                @click="remove(row)"
              >
                移出
              </ElButton>
            </template>
            <span v-else class="pp-muted">超管不可调整</span>
          </template>
        </ElTableColumn>
      </ElTable>
    </section>

    <ElDialog v-model="editVisible" :title="editing?.isNew ? `添加「${editing?.name}」` : `调整「${editing?.name}」的分工`" width="480px" align-center>
      <ElCheckboxGroup v-if="editing" v-model="editing.roles" class="tm-check">
        <ElCheckbox v-for="r in ASSIGNABLE_STAFF_ROLES" :key="r" :value="r" :disabled="!assignable(r)">
          <span class="tm-check__label">{{ STAFF_ROLES[r].label }}</span>
          <span class="pp-muted">{{ STAFF_ROLES[r].desc }}</span>
        </ElCheckbox>
      </ElCheckboxGroup>
      <p v-if="!isOwner" class="pp-muted">「伙伴事务管理员」「财务」只有企业超管可以指派或撤销。</p>
      <template #footer>
        <ElButton @click="editVisible = false">取消</ElButton>
        <ElButton type="primary" :loading="saving" @click="saveEdit">保存</ElButton>
      </template>
    </ElDialog>
  </div>
</template>

<style scoped lang="scss">
@use '@/components/partner/partner-page.scss';

.tm-roles {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(280px, 1fr));
  gap: 10px 20px;

  &__item {
    display: flex;
    align-items: center;
    gap: 8px;
  }
}

.tm-tags {
  display: flex;
  flex-wrap: wrap;
  gap: 4px;
}

.tm-check {
  display: flex;
  flex-direction: column;
  gap: 10px;

  :deep(.el-checkbox) {
    height: auto;
    margin-right: 0;
    align-items: flex-start;
  }

  :deep(.el-checkbox__label) {
    display: flex;
    flex-direction: column;
    white-space: normal;
  }

  &__label {
    font-weight: 500;
  }
}
</style>
