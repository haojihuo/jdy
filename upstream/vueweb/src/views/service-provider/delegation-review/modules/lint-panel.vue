<script setup lang="ts">
import { computed } from 'vue';
import { ElAlert, ElEmpty, ElTag } from 'element-plus';

/**
 * lint 结果：按 错误 / 警告 / 提示 分组。错误级会挡住发布（预检里的 blocking_lint 同源），放最前面。
 * 带 ref 的条目可点，交给页面在差异树里定位到对应对象。
 */
defineOptions({ name: 'DelegationReviewLintPanel' });

const props = defineProps<{ lint: Api.PartnerSandbox.LintItem[] }>();

const emit = defineEmits<{ locate: [ref: string] }>();

const GROUPS: { level: Api.PartnerSandbox.LintLevel; title: string; type: 'error' | 'warning' | 'info' }[] = [
  { level: 'error', title: '错误（必须处理后才能发布）', type: 'error' },
  { level: 'warning', title: '警告', type: 'warning' },
  { level: 'info', title: '提示', type: 'info' },
];

const groups = computed(() =>
  GROUPS.map((g) => ({ ...g, items: props.lint.filter((i) => (i.level ?? 'info') === g.level) })).filter(
    (g) => g.items.length,
  ),
);

function onClick(item: Api.PartnerSandbox.LintItem) {
  if (item.ref) emit('locate', item.ref);
}
</script>

<template>
  <div class="dr-lint">
    <ElEmpty v-if="!lint.length" :image-size="64" description="规则检查未发现问题" />
    <div v-for="g in groups" :key="g.level" class="dr-lint__group">
      <h4>
        {{ g.title }}
        <ElTag size="small" :type="g.type === 'error' ? 'danger' : g.type" round>{{ g.items.length }}</ElTag>
      </h4>
      <ElAlert
        v-for="(item, i) in g.items"
        :key="`${g.level}-${i}`"
        :type="g.type"
        :closable="false"
        show-icon
        class="dr-lint__item"
        :class="{ 'is-link': Boolean(item.ref) }"
        @click="onClick(item)"
      >
        <template #title>
          <span>{{ item.msg }}</span>
        </template>
        <div class="dr-lint__meta">
          <code v-if="item.code">{{ item.code }}</code>
          <span v-if="item.ref">定位：{{ item.ref }}</span>
        </div>
      </ElAlert>
    </div>
  </div>
</template>

<style scoped lang="scss">
.dr-lint {
  &__group + &__group {
    margin-top: 14px;
  }

  h4 {
    display: flex;
    align-items: center;
    gap: 8px;
    margin: 0 0 8px;
    font-size: 13px;
    font-weight: 600;
    color: var(--el-text-color-regular);
  }

  &__item {
    margin-bottom: 8px;

    &.is-link {
      cursor: pointer;
      transition: transform 0.15s ease;

      &:hover {
        transform: translateX(2px);
      }
    }
  }

  &__meta {
    display: flex;
    flex-wrap: wrap;
    gap: 12px;
    font-size: 12px;
    opacity: 0.85;

    code {
      font-size: 11px;
    }
  }
}
</style>
