<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue';
import {
  ElAlert,
  ElButton,
  ElDatePicker,
  ElDialog,
  ElForm,
  ElFormItem,
  ElInput,
  ElInputNumber,
  ElMessage,
  ElMessageBox,
  ElOption,
  ElRadioButton,
  ElRadioGroup,
  ElSelect,
} from 'element-plus';
import { HOLD_FLAGS, MANUAL_FLAGS, MEMBERSHIP_OPS, handlePartnerError } from '@/components/partner';
import { adminMembershipOp, adminSetFlag, fetchAdminPlans } from '@/service/api/partner-core';
import type { OpAction } from './types';

/**
 * 身份操作对话框（P1 §8.2 平台端身份操作；全部要求填原因）。
 *   action = MembershipOp：指派档位 / 延期 / 冻结 / 解冻 / 停用 / 恢复 / 强制退出
 *   action = 'expel'：清退 = force-exit + expel=true（打 EXPELLED，不得再入驻），双人
 *   action = 'flag'：手动打 / 撤限制标记（只开放 MANUAL_FLAGS，系统维护的标记不让手改）
 * 双人操作提交后服务端返回待复核单（{review}），这里提示「等待另一位平台管理员复核」。
 */
defineOptions({ name: 'PartnerMembershipOpDialog' });

const props = defineProps<{
  modelValue: boolean;
  membership: Api.PartnerCore.Membership | null;
  action: OpAction | null;
}>();

const emit = defineEmits<{ 'update:modelValue': [v: boolean]; done: [] }>();

const visible = computed({
  get: () => props.modelValue,
  set: (v: boolean) => emit('update:modelValue', v),
});

const form = reactive({
  reason: '',
  plan_code: '' as string,
  when: 'NOW' as 'NOW' | 'PERIOD_END',
  days: 30,
  /** 恢复（A：restore 必填新的到期日） */
  expires_at: '' as string,
  flag: 'PLATFORM_FROZEN' as Api.PartnerCore.HoldFlag,
  on: true,
  /** X1（R2 P1-2）：强制退出的责任方；PLATFORM = 平台原因退出（年费按剩余期限退），FORCED = 伙伴违规（不退年费） */
  reason_type: 'FORCED' as 'FORCED' | 'PLATFORM',
});
const plans = ref<Api.PartnerCore.Plan[]>([]);
const submitting = ref(false);

const meta = computed(() => {
  if (props.action === 'expel') return { label: '清退', dual: true, danger: true };
  if (props.action === 'flag') return { label: '手动标记', dual: form.flag === 'PLATFORM_FROZEN' || form.flag === 'EXPELLED', danger: false };
  return props.action ? MEMBERSHIP_OPS[props.action] : null;
});

const title = computed(() => {
  const m = props.membership;
  const who = m ? `${m.role_type_name}${m.plan_name ? ` · ${m.plan_name}` : ''}` : '';
  return `${meta.value?.label ?? ''}${who ? `：${who}` : ''}`;
});

watch(
  () => props.modelValue,
  async (v) => {
    if (!v) return;
    Object.assign(form, { reason: '', plan_code: '', when: 'NOW', days: 30, expires_at: defaultRestoreDate(), flag: 'PLATFORM_FROZEN', on: true, reason_type: 'FORCED' });
    if (props.action === 'flag' && props.membership) {
      // 默认选一个当前没打的标记；都打了就默认「撤销」第一个
      const off = MANUAL_FLAGS.find((f) => !props.membership!.flags.includes(f));
      form.flag = off ?? MANUAL_FLAGS[0];
      form.on = Boolean(off);
    }
    if (props.action === 'assign-plan' && props.membership) {
      try {
        plans.value = await fetchAdminPlans(
          props.membership.role_type_id ? { role_type_id: props.membership.role_type_id } : undefined,
        );
        // 后端不按角色过滤时，前端再按角色编码筛一次
        plans.value = plans.value.filter(
          (p) => !p.role_type_code || p.role_type_code === props.membership!.role_type_code,
        );
      } catch (e) {
        plans.value = [];
        handlePartnerError(e, '套餐列表加载失败');
      }
    }
  },
);

/** 恢复默认给一年后的同一天 */
function defaultRestoreDate() {
  const d = new Date();
  d.setFullYear(d.getFullYear() + 1);
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
}

function disablePast(d: Date) {
  return d.getTime() < Date.now() - 86400000;
}

async function submit() {
  const m = props.membership;
  if (!m || !props.action) return;
  const reason = form.reason.trim();
  if (!reason) {
    ElMessage.warning('请填写原因');
    return;
  }
  if (props.action === 'assign-plan' && !form.plan_code) {
    ElMessage.warning('请选择目标档位');
    return;
  }
  if (props.action === 'restore' && !form.expires_at) {
    ElMessage.warning('请选择恢复后的到期日');
    return;
  }
  if (props.action === 'expel') {
    try {
      await ElMessageBox.confirm(
        '清退后该主体会被打上「已清退」标记，立即进入退出结算，并且不得再入驻任何角色。此操作需要另一位平台管理员复核后生效。确定发起？',
        '确认清退',
        { type: 'error', confirmButtonText: '发起清退', cancelButtonText: '取消' },
      );
    } catch {
      return;
    }
  }
  submitting.value = true;
  try {
    let res: unknown;
    if (props.action === 'flag') {
      res = await adminSetFlag(m.id, { flag: form.flag, on: form.on, reason });
    } else if (props.action === 'expel') {
      res = await adminMembershipOp(m.id, 'force-exit', { reason, expel: true });
    } else {
      const body: Record<string, unknown> = { reason };
      if (props.action === 'assign-plan') {
        body.plan_code = form.plan_code;
        body.when = form.when;
      }
      if (props.action === 'extend') body.days = form.days;
      if (props.action === 'restore') body.expires_at = form.expires_at;
      if (props.action === 'force-exit') body.reason_type = form.reason_type;
      res = await adminMembershipOp(m.id, props.action, body);
    }
    if (res && typeof res === 'object' && 'review' in res && (res as { review?: unknown }).review) {
      ElMessage.success('已提交，等另一位同事批准后才生效');
    } else {
      ElMessage.success('操作成功');
    }
    visible.value = false;
    emit('done');
  } catch (e) {
    handlePartnerError(e, `${meta.value?.label ?? '操作'}失败`);
  } finally {
    submitting.value = false;
  }
}
</script>

<template>
  <ElDialog v-model="visible" :title="title" width="520px" align-center destroy-on-close :close-on-click-modal="false">
    <ElAlert
      v-if="meta?.dual"
      type="warning"
      :closable="false"
      show-icon
      title="提交后需另一位平台管理员复核"
      description="双人审核：发起人与审核人不能是同一个人，复核通过后才生效。"
      class="mb-12px"
    />
    <ElAlert
      v-if="action === 'expel'"
      type="error"
      :closable="false"
      show-icon
      title="清退 = 强制退出 + 已清退标记"
      description="被清退的主体不得再入驻；在途委托与合作按退出规则结清，保证金冻结期满后按钱包规则处理。"
      class="mb-12px"
    />

    <ElForm label-width="90px" @submit.prevent>
      <template v-if="action === 'flag'">
        <ElFormItem label="标记">
          <ElSelect v-model="form.flag" class="w-full">
            <ElOption v-for="f in MANUAL_FLAGS" :key="f" :value="f" :label="HOLD_FLAGS[f].label">
              <span>{{ HOLD_FLAGS[f].label }}</span>
              <small class="opt-desc">{{ membership?.flags.includes(f) ? '（已打）' : '' }}</small>
            </ElOption>
          </ElSelect>
          <p class="hint">{{ HOLD_FLAGS[form.flag]?.desc }}</p>
        </ElFormItem>
        <ElFormItem label="操作">
          <ElRadioGroup v-model="form.on">
            <ElRadioButton :value="true">打上标记</ElRadioButton>
            <ElRadioButton :value="false">撤销标记</ElRadioButton>
          </ElRadioGroup>
        </ElFormItem>
      </template>

      <template v-if="action === 'assign-plan'">
        <ElFormItem label="目标档位" required>
          <ElSelect v-model="form.plan_code" filterable allow-create placeholder="选择或输入套餐编码" class="w-full">
            <ElOption
              v-for="p in plans"
              :key="p.code"
              :value="p.code"
              :label="`${p.name}（${p.code}）`"
              :disabled="p.code === membership?.plan_code"
            />
          </ElSelect>
        </ElFormItem>
        <ElFormItem label="生效时间">
          <ElRadioGroup v-model="form.when">
            <ElRadioButton value="NOW">立即</ElRadioButton>
            <ElRadioButton value="PERIOD_END">本期到期后</ElRadioButton>
          </ElRadioGroup>
        </ElFormItem>
      </template>

      <ElFormItem v-if="action === 'extend'" label="延期天数" required>
        <ElInputNumber v-model="form.days" :min="1" :max="3650" />
        <span class="hint ml-8px">到期日顺延，不收费</span>
      </ElFormItem>

      <ElFormItem v-if="action === 'restore'" label="新到期日" required>
        <ElDatePicker v-model="form.expires_at" type="date" value-format="YYYY-MM-DD" :disabled-date="disablePast" />
        <span class="hint ml-8px">恢复为生效中，到期日按这里设置</span>
      </ElFormItem>

      <ElFormItem v-if="action === 'force-exit'" label="退出责任" required>
        <ElRadioGroup v-model="form.reason_type">
          <ElRadioButton value="FORCED">伙伴原因（不退年费）</ElRadioButton>
          <ElRadioButton value="PLATFORM">平台原因（按剩余期限退年费）</ElRadioButton>
        </ElRadioGroup>
      </ElFormItem>

      <ElFormItem label="原因" required>
        <ElInput v-model="form.reason" type="textarea" :rows="3" maxlength="500" show-word-limit placeholder="必填，会记入操作审计并通知伙伴" />
      </ElFormItem>
    </ElForm>

    <template #footer>
      <ElButton @click="visible = false">取消</ElButton>
      <ElButton :type="meta?.danger ? 'danger' : 'primary'" :loading="submitting" @click="submit">
        {{ meta?.dual ? '提交复核' : '确定' }}
      </ElButton>
    </template>
  </ElDialog>
</template>

<style scoped>
.hint {
  margin: 4px 0 0;
  font-size: 12px;
  line-height: 1.5;
  color: var(--el-text-color-secondary);
}

.opt-desc {
  margin-left: 6px;
  color: var(--el-text-color-secondary);
}
</style>
