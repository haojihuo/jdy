<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { ElAlert, ElBadge, ElTabPane, ElTabs } from 'element-plus';
import { AdminReviewPanel, createReviewApi } from '@/components/admin-review';
import { OPS_ROLE_REVIEW_BASE, type OpsMe, fetchOpsMe, opsErrorMessage, opsReviewRequest } from '@/service/api/ops';
import MyTwoFactor from './components/my-two-factor.vue';
import RolePanel from './components/role-panel.vue';
import StaffPanel from './components/staff-panel.vue';

/**
 * 平台后台 Y1（契约 product/24 F1–F5；发布稿 product/admin-handoff/Y1-权限点.md）：系统设置 → 员工与角色。
 *  - 员工：平台企业账号登记为员工、停用 / 离职、数据范围、重置 2FA；授角色走变更单；
 *  - 角色：权限点勾选（171 个，按菜单分组，L3 标红）、SoD 提示；新建 / 修改 / 删除走变更单；
 *  - 待复核：角色与授角色变更单（X4 双审组件；另一位员工复核，提交与复核都要 2FA，不能复核自己）；
 *  - 我的二次验证：TOTP 绑定 / 关闭。
 * 按钮按 /ops/me 的权限点显示；真正的判定在网关 ops.perm 与 ops-service。
 */
defineOptions({ name: 'PlatformSysStaff' });

const me = ref<OpsMe | null>(null);
const error = ref('');
const tab = ref('staff');
const pending = ref(0);
const staffPanel = ref<InstanceType<typeof StaffPanel> | null>(null);
const rolePanel = ref<InstanceType<typeof RolePanel> | null>(null);
const reviewPanel = ref<InstanceType<typeof AdminReviewPanel> | null>(null);

const reviewApi = createReviewApi(OPS_ROLE_REVIEW_BASE, { request: opsReviewRequest() });

const has = (p: string) => Boolean(me.value?.active && (me.value.is_super || me.value.perms.includes(p)));
const canViewStaff = computed(() => has('ops:system:staff:view'));
const canViewRoles = computed(() => has('ops:system:role:view') || has('ops:system:staff:view'));
const canEditStaff = computed(() => has('ops:system:staff:edit'));
const canEditRole = computed(() => has('ops:system:role:edit'));
const isSuper = computed(() => Boolean(me.value?.active && me.value.is_super));

async function loadMe() {
  error.value = '';
  try {
    me.value = await fetchOpsMe();
    if (!canViewStaff.value && !canViewRoles.value) tab.value = 'me';
    await refreshPending();
  } catch (e) {
    error.value = opsErrorMessage(e, '加载失败');
    tab.value = 'me';
  }
}

async function refreshPending() {
  if (!canViewRoles.value) return;
  try {
    pending.value = (await reviewApi.list('pending', 50)).pending_count;
  } catch {
    pending.value = 0;
  }
}

async function onSubmitted() {
  await refreshPending();
  await reviewPanel.value?.reload?.();
}

async function onReviewed() {
  await refreshPending();
  await Promise.all([staffPanel.value?.reload?.(), rolePanel.value?.reload?.()]);
}

onMounted(loadMe);
</script>

<template>
  <div class="h-full overflow-auto p-4">
    <ElAlert v-if="error" type="error" :title="error" :closable="false" class="mb-3" />
    <ElAlert
      v-else-if="me && me.is_staff && !me.active"
      type="warning"
      :closable="false"
      class="mb-3"
      :title="`你的员工账号不可用（${me.staff?.inactive_reason ?? '已停用'}），请联系超级管理员。`"
    />
    <ElTabs v-model="tab">
      <ElTabPane v-if="canViewStaff" label="员工" name="staff" lazy>
        <StaffPanel
          ref="staffPanel"
          :can-edit="canEditStaff"
          :can-grant="canEditRole"
          :is-super="isSuper"
          :my-staff-id="me?.staff?.id ?? null"
          @submitted="onSubmitted"
        />
      </ElTabPane>
      <ElTabPane v-if="canViewRoles" label="角色" name="roles" lazy>
        <RolePanel ref="rolePanel" :can-edit="canEditRole" @submitted="onSubmitted" />
      </ElTabPane>
      <ElTabPane v-if="canViewRoles" name="review">
        <template #label>
          <ElBadge :value="pending" :hidden="!pending" :offset="[8, 0]">待复核</ElBadge>
        </template>
        <AdminReviewPanel ref="reviewPanel" :api="reviewApi" title="角色与授角色变更单（另一位员工复核）" @changed="onReviewed" />
      </ElTabPane>
      <ElTabPane label="我的二次验证" name="me">
        <MyTwoFactor :me="me" @changed="loadMe" />
      </ElTabPane>
    </ElTabs>
  </div>
</template>
