<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { ElMessage } from 'element-plus';
import type { PlanDto } from '@/service/api/plan';
import { extractPlanErrorMessage, fetchPlanList } from '@/service/api/plan';
import type { PlatformCustomerListItemDto } from '@/service/api/platform-customers';
import {
  changePlatformCustomerPlan,
  extractPlatformCustomerErrorMessage,
} from '@/service/api/platform-customers';
import StandardDialog from '@/components/common/standard-dialog.vue';

const props = defineProps<{
  item: PlatformCustomerListItemDto | null;
}>();

const emit = defineEmits<{
  success: [];
}>();

const visible = defineModel<boolean>({ required: true });

const CUSTOMER_TYPES = ['普通客户', '合作伙伴', 'VIP客户'] as const;
const PAYMENT_STATUSES = ['未付款', '部分付款', '已付款'] as const;

const PAYMENT_STATUS_API: Record<(typeof PAYMENT_STATUSES)[number], 'unpaid' | 'partial' | 'paid'> =
  {
    未付款: 'unpaid',
    部分付款: 'partial',
    已付款: 'paid',
  };

const submitting = ref(false);
const plansLoading = ref(false);
const plans = ref<PlanDto[]>([]);

const customerType = ref<(typeof CUSTOMER_TYPES)[number]>('普通客户');
const planId = ref<number | null>(null);
const paymentStatus = ref<(typeof PAYMENT_STATUSES)[number]>('未付款');
const remark = ref('');

const initialCustomerType = ref<(typeof CUSTOMER_TYPES)[number]>('普通客户');
const initialPlanId = ref<number | null>(null);
const initialPaymentStatus = ref<(typeof PAYMENT_STATUSES)[number]>('未付款');

const SCOPE_ANY = '\u4E0D\u9650';
const SCOPE_UNCERTIFIED = '\u672A\u8BA4\u8BC1\u4F01\u4E1A';
const SCOPE_CERTIFIED = '\u5DF2\u8BA4\u8BC1\u4F01\u4E1A';
const STATUS_UNCERTIFIED = '\u672A\u8BA4\u8BC1';
const STATUS_CERTIFIED = '\u5DF2\u8BA4\u8BC1';

function planFitsCertification(plan: PlanDto, status: string | undefined): boolean {
  const raw = plan.extra_json?.certification_scope;
  const scope = typeof raw === 'string' ? raw.trim() : '';
  if (scope === '' || scope === SCOPE_ANY) return true;
  if (scope === SCOPE_CERTIFIED) return status === STATUS_CERTIFIED;
  if (scope === SCOPE_UNCERTIFIED) return status === STATUS_UNCERTIFIED;
  return true;
}

const planOptions = computed(() =>
  plans.value
    .filter((plan) => plan.status === 1 && plan.confirmed === 1)
    .filter(
      (plan) =>
        plan.id === props.item?.plan_id ||
        planFitsCertification(plan, props.item?.certification_status),
    )
    .sort((a, b) => a.sort_order - b.sort_order || a.id - b.id),
);

function resetForm() {
  customerType.value = '普通客户';
  planId.value = props.item?.plan_id ?? null;
  paymentStatus.value = '未付款';
  remark.value = '';
  initialCustomerType.value = customerType.value;
  initialPlanId.value = planId.value;
  initialPaymentStatus.value = paymentStatus.value;
}

async function loadPlans() {
  plansLoading.value = true;
  try {
    plans.value = await fetchPlanList({ status: 1, limit: 200 });
    if (planId.value === null && props.item?.plan_id) {
      planId.value = props.item.plan_id;
      initialPlanId.value = props.item.plan_id;
    }
  } catch (error) {
    ElMessage.error(extractPlanErrorMessage(error));
  } finally {
    plansLoading.value = false;
  }
}

function buildRemark(): string {
  const parts = [`客户类型：${customerType.value}`, `付款状态：${paymentStatus.value}`];
  const text = remark.value.trim();
  if (text) parts.push(text);
  return parts.join('；');
}

function hasPlanChanged() {
  return planId.value !== null && planId.value !== initialPlanId.value;
}

function hasMetaChanged() {
  return (
    customerType.value !== initialCustomerType.value ||
    paymentStatus.value !== initialPaymentStatus.value ||
    remark.value.trim() !== ''
  );
}

async function handleConfirm() {
  if (!props.item) return;
  if (!planId.value) {
    ElMessage.warning('请选择目标套餐');
    return;
  }
  if (!hasPlanChanged() && !hasMetaChanged()) {
    ElMessage.warning('请修改客户类型、目标套餐或付款状态后再提交');
    return;
  }

  submitting.value = true;
  try {
    const result = await changePlatformCustomerPlan(props.item.company_id, {
      plan_id: planId.value,
      remark: buildRemark(),
      payment_status: PAYMENT_STATUS_API[paymentStatus.value],
    });
    if (hasPlanChanged() && result.contract) {
      ElMessage.success('套餐已更换，已自动创建合同');
    } else {
      ElMessage.success(hasPlanChanged() ? '套餐已更换' : '客户信息已更新');
    }
    visible.value = false;
    emit('success');
  } catch (error) {
    ElMessage.error(extractPlatformCustomerErrorMessage(error));
  } finally {
    submitting.value = false;
  }
}

watch(
  () => visible.value,
  (open) => {
    if (!open) return;
    resetForm();
    loadPlans();
  },
);
</script>

<template>
  <StandardDialog
    v-model="visible"
    width="720px"
    top="8vh"
    :show-fullscreen="false"
    class="customer-change-plan-dialog"
  >
    <template #title>
      <div class="customer-dialog__title-wrap">
        <div class="customer-dialog__title">更换套餐</div>
        <div class="customer-dialog__subtitle">{{ item?.company_name || '-' }}</div>
      </div>
    </template>

    <div v-loading="plansLoading" class="customer-dialog__body">
      <div class="customer-dialog__grid">
        <div class="customer-dialog__field">
          <label class="customer-dialog__label">客户类型</label>
          <ElSelect v-model="customerType" class="customer-dialog__select">
            <ElOption v-for="type in CUSTOMER_TYPES" :key="type" :label="type" :value="type" />
          </ElSelect>
        </div>

        <div class="customer-dialog__field">
          <label class="customer-dialog__label">目标套餐</label>
          <ElSelect v-model="planId" class="customer-dialog__select" placeholder="请选择套餐">
            <ElOption
              v-for="plan in planOptions"
              :key="plan.id"
              :label="plan.name"
              :value="plan.id"
            />
          </ElSelect>
        </div>

        <div class="customer-dialog__field">
          <label class="customer-dialog__label">付款状态</label>
          <ElSelect v-model="paymentStatus" class="customer-dialog__select">
            <ElOption
              v-for="status in PAYMENT_STATUSES"
              :key="status"
              :label="status"
              :value="status"
            />
          </ElSelect>
        </div>

        <div class="customer-dialog__field customer-dialog__field--full">
          <label class="customer-dialog__label">备注</label>
          <ElInput
            v-model="remark"
            class="customer-dialog__textarea"
            type="textarea"
            :rows="4"
            placeholder="请输入本次变更说明"
          />
        </div>
      </div>
    </div>

    <template #footer>
      <div class="customer-dialog__footer">
        <button
          class="customer-dialog__btn customer-dialog__btn--ghost"
          type="button"
          :disabled="submitting"
          @click="visible = false"
        >
          取消
        </button>
        <button
          class="customer-dialog__btn customer-dialog__btn--primary"
          type="button"
          :disabled="submitting || plansLoading"
          @click="handleConfirm"
        >
          确定
        </button>
      </div>
    </template>
  </StandardDialog>
</template>

<style scoped lang="scss">
@use './customer-dialog.scss';
</style>
