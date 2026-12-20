<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { ElAlert, ElButton, ElCheckbox, ElCheckboxGroup, ElInputNumber, ElMessage, ElRadio, ElRadioGroup, ElSkeleton, ElTag } from 'element-plus';
import { Plus } from '@element-plus/icons-vue';
import { MemberPickerCancelledError, openMemberPicker } from '@/features/member-picker';
import type { PickerMember } from '@/features/member-picker';
import { fetchBillingSettings, saveBillingSettings } from '@/service/api/billing';
import { billingErrorText, yuanToCents } from '@/components/billing/billing-format';
import { usePlanCenter } from './context';

/**
 * 设置：超额策略（D2：只有专业版、旗舰版能选「余额续用」）、用量预警阈值、低余额提醒、财务管理员名单。
 * 只有超级管理员能改（契约 §5.3）；被授权的财务管理员能看不能改。
 * 财务管理员用现有的全局选人弹框（features/member-picker），只列管理员。
 */
defineOptions({ name: 'PlanCenterSettingsTab' });

const { overview, superAdmin, reload } = usePlanCenter();

const THRESHOLDS = [50, 80, 90, 100];

const loading = ref(false);
const error = ref('');
const saving = ref(false);
const policy = ref<Api.Billing.OveragePolicy>('STOP');
const thresholds = ref<number[]>([80, 100]);
const lowBalanceYuan = ref<number | undefined>(undefined);
const admins = ref<Api.Billing.FinanceAdmin[]>([]);
const serverCanOverage = ref<boolean | undefined>(undefined);
const dirty = ref(false);

const canOverage = computed(() => {
  if (typeof serverCanOverage.value === 'boolean') return serverCanOverage.value;
  if (typeof overview.value?.can_overage === 'boolean') return overview.value.can_overage;
  return ['PRO', 'FLAGSHIP', 'INTERNAL'].includes(String(overview.value?.edition ?? ''));
});

const readonly = computed(() => !superAdmin.value);
/** G2：统一点数模式下不再有「余额续用」（点数用完就停，买点数包 / 自动续点恢复），这一项不显示，保存时原样带回原来的值 */
const pointsMode = computed(() => Boolean(overview.value?.points_mode));

async function load() {
  loading.value = true;
  error.value = '';
  try {
    const s = await fetchBillingSettings();
    policy.value = s.overage_policy === 'BALANCE' ? 'BALANCE' : 'STOP';
    thresholds.value = Array.isArray(s.alert_thresholds) && s.alert_thresholds.length ? [...s.alert_thresholds] : [80, 100];
    lowBalanceYuan.value = s.low_balance_cents ? s.low_balance_cents / 100 : undefined;
    admins.value = Array.isArray(s.finance_admins) ? [...s.finance_admins] : [];
    serverCanOverage.value = s.can_overage;
    dirty.value = false;
  } catch (e) {
    error.value = billingErrorText(e, '设置加载失败');
  } finally {
    loading.value = false;
  }
}

onMounted(load);

function touch() {
  dirty.value = true;
}

async function pickAdmins() {
  try {
    const selected: PickerMember[] = admins.value.map((a) => ({
      id: String(a.user_id),
      name: a.name ?? String(a.user_id),
      jobNo: '',
      department: '',
      orgId: '',
      permissionRole: 'admin',
      status: 'normal',
    }));
    const { members } = await openMemberPicker({
      title: '选择财务管理员',
      selectedIds: selected.map((m) => m.id),
      selectedMembers: selected,
      params: { scene: 'billing-finance-admins', permission_level: 'admin' },
    });
    // 网关传给 billing 的 X-User-Id 是平台用户 id；选人弹框的 id 多为 iam 用户 id，有 platformUserId 时优先用它
    admins.value = members.map((m) => ({ user_id: m.platformUserId ?? m.id, name: m.name }));
    touch();
  } catch (e) {
    if (e instanceof MemberPickerCancelledError) return;
    ElMessage.error('选人失败，请稍后重试');
  }
}

function removeAdmin(a: Api.Billing.FinanceAdmin) {
  admins.value = admins.value.filter((x) => x !== a);
  touch();
}

async function save() {
  if (!pointsMode.value && policy.value === 'BALANCE' && !canOverage.value) {
    ElMessage.warning('当前版本不支持余额续用');
    return;
  }
  saving.value = true;
  try {
    await saveBillingSettings({
      overage_policy: policy.value,
      alert_thresholds: [...thresholds.value].sort((a, b) => a - b),
      low_balance_cents: lowBalanceYuan.value ? yuanToCents(lowBalanceYuan.value) : null,
      finance_admins: admins.value,
    });
    ElMessage.success('设置已保存');
    dirty.value = false;
    reload();
  } catch (e) {
    ElMessage.error(billingErrorText(e, '保存失败'));
  } finally {
    saving.value = false;
  }
}
</script>

<template>
  <section class="st">
    <ElSkeleton v-if="loading" :rows="6" animated />
    <div v-else-if="error" class="st-empty">
      {{ error }}
      <ElButton link type="primary" @click="load">重试</ElButton>
    </div>

    <template v-else>
      <ElAlert v-if="readonly" type="info" :closable="false" show-icon title="以下设置只有企业超级管理员可以修改" class="st-alert" />

      <div v-if="pointsMode" class="st-item">
        <div class="st-item__label">
          <h3>点数用完后</h3>
          <p>AI、识别、短信等都按动作扣点数</p>
        </div>
        <div class="st-item__body">
          <p class="st-points-note">点数用完后暂停扣点的功能，买点数包后立即恢复；也可以在「点数」页打开自动续点。没有「余额续用」。</p>
        </div>
      </div>

      <div v-else class="st-item">
        <div class="st-item__label">
          <h3>额度用完后</h3>
          <p>按月计量的项目（算力点、短信、页面助手等）本月额度和资源包都用完时怎么办</p>
        </div>
        <div class="st-item__body">
          <ElRadioGroup v-model="policy" :disabled="readonly" class="st-policy" @change="touch">
            <ElRadio value="STOP" border>
              <strong>停用</strong>
              <span>暂停对应功能，下月 1 日或购买资源包后恢复（推荐，费用可控）</span>
            </ElRadio>
            <ElRadio value="BALANCE" border :disabled="!canOverage">
              <strong>用余额续用</strong>
              <span>
                {{ canOverage ? '超出部分按平台公布的单价从钱包余额扣费；余额扣完后自动停用' : '专业版、旗舰版可用，升级后即可开启' }}
              </span>
            </ElRadio>
          </ElRadioGroup>
        </div>
      </div>

      <div class="st-item">
        <div class="st-item__label">
          <h3>用量预警</h3>
          <p>用量达到额度的这些比例时，通知超级管理员和财务管理员</p>
        </div>
        <div class="st-item__body">
          <ElCheckboxGroup v-model="thresholds" :disabled="readonly" @change="touch">
            <ElCheckbox v-for="t in THRESHOLDS" :key="t" :value="t">{{ t }}%</ElCheckbox>
          </ElCheckboxGroup>
        </div>
      </div>

      <div class="st-item">
        <div class="st-item__label">
          <h3>低余额提醒</h3>
          <p>钱包余额（现金 + 赠送金）低于这个金额时提醒；不填则不提醒</p>
        </div>
        <div class="st-item__body st-inline">
          <ElInputNumber
            v-model="lowBalanceYuan"
            :min="0"
            :max="10000000"
            :precision="2"
            :step="100"
            :disabled="readonly"
            placeholder="不提醒"
            controls-position="right"
            @change="touch"
          />
          <span>元</span>
        </div>
      </div>

      <div class="st-item">
        <div class="st-item__label">
          <h3>财务管理员</h3>
          <p>超级管理员天然有财务权限；这里可以再指定几位管理员，让他们也能查看金额、充值和购买</p>
        </div>
        <div class="st-item__body">
          <div class="st-admins">
            <ElTag v-for="a in admins" :key="String(a.user_id)" :closable="!readonly" size="large" @close="removeAdmin(a)">
              {{ a.name || a.user_id }}
            </ElTag>
            <span v-if="!admins.length" class="st-none">未指定</span>
            <ElButton v-if="!readonly" :icon="Plus" plain size="small" @click="pickAdmins">选择管理员</ElButton>
          </div>
        </div>
      </div>

      <div v-if="!readonly" class="st-foot">
        <span v-if="dirty" class="st-dirty">有未保存的修改</span>
        <ElButton :disabled="!dirty" @click="load">还原</ElButton>
        <ElButton type="primary" :loading="saving" :disabled="!dirty" @click="save">保存设置</ElButton>
      </div>
    </template>
  </section>
</template>

<style scoped lang="scss">
@use './pc.scss' as *;

.st {
  @include pc-card;

  padding: 8px 24px 20px;
}

.st-empty {
  @include pc-empty;
}

.st-alert {
  margin-top: 16px;
}

.st-item {
  display: grid;
  grid-template-columns: 280px minmax(0, 1fr);
  gap: 24px;
  padding: 22px 0;
  border-bottom: 1px solid var(--el-border-color-extra-light);

  &__label {
    h3 {
      margin: 0 0 6px;
      font-size: 14px;
      font-weight: 600;
    }

    p {
      margin: 0;
      font-size: 12px;
      line-height: 1.6;
      color: var(--el-text-color-secondary);
    }
  }
}

.st-policy {
  display: flex;
  flex-direction: column;
  align-items: stretch;
  gap: 10px;

  :deep(.el-radio) {
    height: auto;
    margin-right: 0;
    padding: 10px 14px;
    border-radius: 10px;
    white-space: normal;
  }

  :deep(.el-radio__label) {
    display: flex;
    flex-direction: column;
    gap: 2px;
  }

  strong {
    font-size: 14px;
  }

  span {
    font-size: 12px;
    font-weight: 400;
    color: var(--el-text-color-secondary);
  }
}

.st-inline {
  display: flex;
  align-items: center;
  gap: 8px;
  font-size: 13px;
  color: var(--el-text-color-secondary);
}

.st-admins {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;
}

.st-none {
  font-size: 13px;
  color: var(--el-text-color-placeholder);
}

.st-foot {
  display: flex;
  align-items: center;
  justify-content: flex-end;
  gap: 10px;
  padding-top: 18px;
}

.st-dirty {
  font-size: 12px;
  color: var(--el-color-warning);
}

@media (max-width: 860px) {
  .st-item {
    grid-template-columns: minmax(0, 1fr);
    gap: 12px;
  }
}
.st-points-note {
  margin: 0;
  font-size: 13px;
  line-height: 1.6;
  color: var(--el-text-color-regular);
}
</style>
