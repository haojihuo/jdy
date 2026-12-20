<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';
import { ElOption, ElSelect } from 'element-plus';
import { fetchPartnerMe } from '@/service/api/partner-core';
import PartnerStatusTag from './partner-status-tag.vue';
import { capabilityName } from './partner-dict';

/**
 * 身份选择器（P1 §2.4「做动作时要指明身份」）：一个主体可能有多个身份（软件服务商、推广渠道……），
 * 接受委托、领取线索等动作要选「以哪个身份」。
 *
 *   <PartnerMembershipPicker v-model="membershipId" capability="CAP_DELEGATE_BUILD" />
 *
 * - 只列出未终结、且具备 capability 的身份（不传 capability 列出全部未终结身份）；
 * - 有 flags（限制标记）或状态不可用的身份显示但禁用（hint 里说明原因），usable-only=false 时可选；
 * - 只有一个可用身份时自动选中并 emit('change')（autoPick 关掉可禁用）；
 * - 不传 memberships 时自己读 /api/v1/partner/me。
 */
defineOptions({ name: 'PartnerMembershipPicker' });

const props = withDefaults(
  defineProps<{
    modelValue: number | null | undefined;
    capability?: string | null;
    memberships?: Api.PartnerCore.Membership[] | null;
    usableOnly?: boolean;
    autoPick?: boolean;
    placeholder?: string;
    disabled?: boolean;
    size?: 'small' | 'default' | 'large';
  }>(),
  {
    capability: null,
    memberships: null,
    usableOnly: true,
    autoPick: true,
    placeholder: '选择以哪个身份办理',
    disabled: false,
    size: 'default',
  },
);

const emit = defineEmits<{
  'update:modelValue': [v: number | null];
  change: [m: Api.PartnerCore.Membership | null];
  /** 列表加载完：没有任何可用身份时页面可以提示「去加身份」 */
  loaded: [usable: Api.PartnerCore.Membership[]];
}>();

const loaded = ref<Api.PartnerCore.Membership[]>([]);
const loading = ref(false);

const OPEN = ['APPLYING', 'ONBOARDING', 'ACTIVE', 'GRACE', 'SUSPENDED', 'DEACTIVATED', 'EXITING'];
/** P1 §6.2：对外能力只在 ACTIVE / GRACE 可用 */
const USABLE = ['ACTIVE', 'GRACE'];

const source = computed(() => props.memberships ?? loaded.value);

const candidates = computed(() =>
  source.value
    .filter((m) => OPEN.includes(m.status))
    .filter((m) => !props.capability || m.capabilities.includes(props.capability))
    .map((m) => {
      let hint = '';
      if (!USABLE.includes(m.status)) hint = '当前状态不可用';
      else if (m.flags.length) hint = '有限制标记';
      return { m, hint, usable: !hint };
    }),
);

const usable = computed(() => candidates.value.filter((c) => c.usable).map((c) => c.m));

function label(m: Api.PartnerCore.Membership) {
  return m.plan_name ? `${m.role_type_name} · ${m.plan_name}` : m.role_type_name;
}

function onChange(v: number | null) {
  emit('update:modelValue', v ?? null);
  emit('change', source.value.find((m) => m.id === v) ?? null);
}

function maybeAutoPick() {
  emit('loaded', usable.value);
  if (!props.autoPick) return;
  const current = props.modelValue;
  if (current && candidates.value.some((c) => c.m.id === current)) return;
  if (usable.value.length === 1) onChange(usable.value[0].id);
}

async function load() {
  if (props.memberships) {
    maybeAutoPick();
    return;
  }
  loading.value = true;
  try {
    loaded.value = (await fetchPartnerMe()).memberships;
  } catch {
    loaded.value = [];
  } finally {
    loading.value = false;
    maybeAutoPick();
  }
}

onMounted(load);
watch(() => [props.memberships, props.capability], maybeAutoPick);

const emptyText = computed(() =>
  props.capability ? `没有具备「${capabilityName(props.capability)}」能力的身份` : '当前企业还没有伙伴身份',
);
</script>

<template>
  <ElSelect
    :model-value="modelValue ?? undefined"
    :placeholder="placeholder"
    :loading="loading"
    :disabled="disabled"
    :size="size"
    :no-data-text="emptyText"
    class="partner-membership-picker"
    @update:model-value="onChange"
  >
    <ElOption
      v-for="c in candidates"
      :key="c.m.id"
      :value="c.m.id"
      :label="label(c.m)"
      :disabled="usableOnly && !c.usable"
    >
      <div class="pmp-opt">
        <span class="pmp-opt__name">{{ label(c.m) }}</span>
        <PartnerStatusTag :status="c.m.status" :flags="c.m.flags" plain />
      </div>
    </ElOption>
  </ElSelect>
</template>

<style scoped lang="scss">
.partner-membership-picker {
  min-width: 240px;
}

.pmp-opt {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;

  &__name {
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
  }
}
</style>
