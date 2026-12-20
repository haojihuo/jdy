<script setup lang="ts">
import { computed } from 'vue';
import { ElTag, ElTooltip } from 'element-plus';
import type { GuideVerdict } from '@/service/api/ai-guide';
import { pointMeta, supportMeta } from '../../sys-guide/modules/guide-view';

/** 结论卡：总结论 + 逐项对照，每项能点角标看依据；推断出来的做法单独标明。颜色只是辅助，文字标签一直在 */
const props = defineProps<{ verdict: GuideVerdict }>();
const emit = defineEmits<{ cite: [no: number] }>();
const meta = computed(() => pointMeta(props.verdict));
/** 依据的编号，和正文角标、来源列表一致 */
const numbers = (ids: string[]) =>
  ids.map((id) => props.verdict.refs.findIndex((r) => r.id === id) + 1).filter((n) => n > 0);
</script>

<template>
  <div class="verdict" :class="`is-${meta.key}`">
    <div class="verdict__head">
      <span class="verdict__label">{{ meta.label }}</span>
      <p class="verdict__text">{{ verdict.summary }}</p>
    </div>
    <ul v-if="verdict.points.length" class="verdict__points">
      <li v-for="p in verdict.points" :key="p.name">
        <ElTag :type="supportMeta(p.support).type" size="small" class="verdict__tag">
          {{ pointMeta(p).label }}
        </ElTag>
        <div class="verdict__point">
          <strong>{{ p.name }}</strong>
          <span v-if="p.feature" class="verdict__feature">{{ p.feature }}</span>
          <span v-if="p.note">{{ p.note }}</span>
          <button
            v-for="n in numbers(p.refs)"
            :key="n"
            type="button"
            class="verdict__cite"
            :aria-label="`查看依据 ${n}`"
            @click="emit('cite', n)"
          >
            {{ n }}
          </button>
          <ElTooltip
            v-if="p.basis === 'combined'"
            content="没有现成教程，是把几项有资料的功能拼起来的做法，先试搭再答应客户"
            placement="top"
          >
            <span class="verdict__guess" tabindex="0">组合推断</span>
          </ElTooltip>
        </div>
      </li>
    </ul>
  </div>
</template>

<style scoped lang="scss">
.verdict {
  --tone: var(--el-color-info);

  padding: 12px 14px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 8px;
  background: color-mix(in srgb, var(--tone) 9%, var(--el-bg-color));

  &.is-yes {
    --tone: var(--el-color-success);
  }

  &.is-partial {
    --tone: var(--el-color-warning);
  }

  &.is-no {
    --tone: var(--el-color-danger);
  }

  &.is-info {
    --tone: var(--el-color-primary);
  }
}

.verdict__head {
  display: flex;
  align-items: flex-start;
  gap: 10px;
}

.verdict__label {
  flex: none;
  padding: 1px 9px;
  border: 1px solid var(--tone);
  border-radius: 4px;
  color: color-mix(in srgb, var(--tone) 75%, var(--el-text-color-primary));
  font-size: 13px;
  font-weight: 600;
  line-height: 22px;
}

.verdict__text {
  margin: 0;
  font-weight: 500;
  line-height: 26px;
}

.verdict__points {
  margin: 10px 0 0;
  padding: 0;
  list-style: none;

  li {
    display: flex;
    align-items: flex-start;
    gap: 10px;
    padding: 8px 0;
    border-top: 1px solid var(--el-border-color-lighter);
  }

  li:last-child {
    padding-bottom: 0;
  }
}

.verdict__tag {
  flex: none;
  min-width: 64px;
}

.verdict__point {
  min-width: 0;
  font-size: 13px;
  line-height: 22px;

  strong {
    margin-right: 8px;
    font-weight: 600;
  }

  span {
    color: var(--el-text-color-regular);
  }

  .verdict__feature {
    margin-right: 8px;
    color: var(--el-text-color-secondary);
  }

  .verdict__guess {
    margin-left: 6px;
    padding: 0 6px;
    border: 1px dashed var(--el-color-warning);
    border-radius: 4px;
    font-size: 12px;
    white-space: nowrap;
  }
}

.verdict__cite {
  margin-left: 3px;
  padding: 0 4px;
  border: 0;
  border-radius: 4px;
  background: var(--el-fill-color);
  color: var(--el-color-primary);
  font-size: 11px;
  line-height: 16px;
  cursor: pointer;

  &:focus-visible {
    outline: 2px solid var(--el-color-primary);
  }
}
</style>
