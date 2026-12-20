<script setup lang="ts">
import { computed } from 'vue';
import { ElTag, ElTooltip } from 'element-plus';
import { SUBJECT_STATUS, holdFlagMeta, membershipStatusMeta, metaOf } from './partner-dict';

/**
 * 伙伴 / 身份状态标签（Z14 全部状态与限制标记的中文名与颜色）。
 *
 *   <PartnerStatusTag status="GRACE" />                                身份状态
 *   <PartnerStatusTag status="ACTIVE" :flags="m.flags" />              状态 + 限制标记
 *   <PartnerStatusTag :flags="['ARREARS']" />                          只显示标记
 *   <PartnerStatusTag kind="subject" status="BLACKLISTED" />           主体状态
 * 悬停显示一句话说明；未知值原样显示为灰色。
 */
defineOptions({ name: 'PartnerStatusTag' });

const props = withDefaults(
  defineProps<{
    status?: string | null;
    flags?: string[] | null;
    kind?: 'membership' | 'subject';
    size?: 'small' | 'default' | 'large';
    /** 不显示 tooltip（表格里密集展示时） */
    plain?: boolean;
  }>(),
  { status: null, flags: () => [], kind: 'membership', size: 'small', plain: false },
);

const statusMeta = computed(() => {
  if (!props.status) return null;
  return props.kind === 'subject' ? metaOf(SUBJECT_STATUS, props.status) : membershipStatusMeta(props.status);
});

const flagMetas = computed(() => (props.flags ?? []).filter(Boolean).map((f) => ({ key: f, ...holdFlagMeta(f) })));
</script>

<template>
  <span class="partner-status-tag">
    <template v-if="statusMeta">
      <ElTooltip :disabled="plain || !statusMeta.desc" :content="statusMeta.desc" placement="top">
        <ElTag :type="statusMeta.type" :size="size" effect="light" round>{{ statusMeta.label }}</ElTag>
      </ElTooltip>
    </template>
    <ElTooltip v-for="f in flagMetas" :key="f.key" :disabled="plain || !f.desc" :content="f.desc" placement="top">
      <ElTag :type="f.type" :size="size" :effect="f.key === 'EXPELLED' ? 'dark' : 'plain'">{{ f.label }}</ElTag>
    </ElTooltip>
  </span>
</template>

<style scoped lang="scss">
.partner-status-tag {
  display: inline-flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 4px;
  vertical-align: middle;
}
</style>
