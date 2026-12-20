<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { ElAlert, ElCollapse, ElCollapseItem, ElEmpty } from 'element-plus';

/**
 * 发布 / 回滚报告：做了什么、哪些对象跳过、哪些补偿不完整。
 * 补偿不完整的照实列出并默认展开（P5 §3.5「不谎报」），让企业知道哪些要找平台清理。
 */
defineOptions({ name: 'DelegationReviewPublishReport' });
// W1（G §5 ⑤）：灰度没找到审核人时只发布给了超管，报告顶部标出来；残留条数提示企业「平台在处理」

const props = defineProps<{ report: Api.PartnerSandbox.PublishRecord['report'] | Record<string, unknown> | null | undefined }>();

function list(v: unknown): string[] {
  return Array.isArray(v) ? v.map((x) => (typeof x === 'string' ? x : JSON.stringify(x))) : [];
}

const sections = computed(() => {
  const r = (props.report ?? {}) as Record<string, unknown>;
  return [
    { name: 'changes', title: '已完成的变更', items: list(r.changes), tone: 'ok' },
    { name: 'skipped', title: '跳过的对象', items: list(r.skipped), tone: 'warn' },
    { name: 'incomplete', title: '补偿不完整（需平台清理）', items: list(r.incomplete), tone: 'bad' },
  ].filter((s) => s.items.length);
});

const grayAudience = computed(() => String(((props.report ?? {}) as Record<string, unknown>).gray_audience ?? ''));
const residualsOpen = computed(() => Number(((props.report ?? {}) as Record<string, unknown>).residuals_open ?? 0));

// 跳过 / 不完整默认展开；只有「已完成」一组时也展开，省一次点击
const open = ref<string[]>([]);
watch(
  sections,
  (v) => {
    open.value = v.filter((s) => s.name !== 'changes' || v.length === 1).map((s) => s.name);
  },
  { immediate: true },
);
</script>

<template>
  <ElAlert
    v-if="grayAudience === 'super_admins'"
    class="dr-report__alert"
    type="warning"
    :closable="false"
    show-icon
    title="灰度：没找到审核人，新表单 / 页面只发布给了超管"
    description="请超管确认后，在发布范围里放开给需要的成员。"
  />
  <ElAlert
    v-if="residualsOpen > 0"
    class="dr-report__alert"
    type="error"
    :closable="false"
    show-icon
    :title="`有 ${residualsOpen} 条没撤干净的内容已进入平台残留清理队列，平台处理完会更新这里`"
  />
  <ElEmpty v-if="!sections.length" :image-size="56" description="暂无报告明细" />
  <ElCollapse v-else v-model="open" class="dr-report">
    <ElCollapseItem v-for="s in sections" :key="s.name" :name="s.name">
      <template #title>
        <span class="dr-report__title" :class="`is-${s.tone}`">{{ s.title }}（{{ s.items.length }}）</span>
      </template>
      <ul>
        <li v-for="(it, i) in s.items" :key="i">{{ it }}</li>
      </ul>
    </ElCollapseItem>
  </ElCollapse>
</template>

<style scoped lang="scss">
.dr-report {
  &__alert {
    margin-bottom: 8px;
  }

  &__title {
    font-weight: 500;

    &.is-ok {
      color: var(--el-color-success);
    }

    &.is-warn {
      color: var(--el-color-warning);
    }

    &.is-bad {
      color: var(--el-color-danger);
    }
  }

  ul {
    margin: 0;
    padding-left: 18px;
    font-size: 12px;
    line-height: 1.8;
    color: var(--el-text-color-regular);
  }
}
</style>
