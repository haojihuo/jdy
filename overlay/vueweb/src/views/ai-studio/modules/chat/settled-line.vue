<script setup lang="ts">
import { ref } from 'vue';
import { ElIcon } from 'element-plus';
import { ArrowRight, CircleCheck, CircleClose, Remove, WarningFilled } from '@element-plus/icons-vue';

/** 处理完的卡收成的这一行。有明细就能点开看。 */
defineOptions({ name: 'AiStudioSettledLine' });

withDefaults(
  defineProps<{ text: string; tone?: 'ok' | 'off' | 'fail' | 'warn'; details?: string[] }>(),
  { tone: 'ok', details: () => [] },
);

const open = ref(false);
const ICONS = { ok: CircleCheck, off: Remove, fail: CircleClose, warn: WarningFilled };
</script>

<template>
  <div class="settled" :class="`is-${tone}`">
    <component
      :is="details.length ? 'button' : 'div'"
      :type="details.length ? 'button' : undefined"
      :aria-expanded="details.length ? open : undefined"
      class="settled__head"
      @click="details.length && (open = !open)"
    >
      <ElIcon :size="14" class="settled__icon"><component :is="ICONS[tone]" /></ElIcon>
      <span class="settled__text">{{ text }}</span>
      <ElIcon v-if="details.length" :size="12" class="settled__more" :class="{ 'is-open': open }">
        <ArrowRight />
      </ElIcon>
    </component>
    <ul v-if="open && details.length" class="settled__list">
      <li v-for="(d, i) in details" :key="i">{{ d }}</li>
    </ul>
    <slot v-if="$slots.default" />
  </div>
</template>

<style scoped lang="scss">
.settled {
  font-size: 13px;
  line-height: 1.6;
  color: var(--el-text-color-secondary);
}

.settled__head {
  display: flex;
  max-width: 100%;
  align-items: flex-start;
  gap: 6px;
  padding: 0;
  border: 0;
  background: none;
  color: inherit;
  font: inherit;
  text-align: left;
}

button.settled__head {
  cursor: pointer;

  &:hover {
    color: var(--el-text-color-primary);
  }
}

.settled__icon {
  flex-shrink: 0;
  margin-top: 3px;
  color: var(--el-color-success);

  .settled.is-off & {
    color: var(--el-text-color-placeholder);
  }

  .settled.is-fail & {
    color: var(--el-color-danger);
  }

  .settled.is-warn & {
    color: var(--el-color-warning);
  }
}

.settled__text {
  min-width: 0;
  overflow-wrap: anywhere;
}

.settled__more {
  flex-shrink: 0;
  margin-top: 4px;
  transition: transform 0.15s;

  &.is-open {
    transform: rotate(90deg);
  }
}

.settled__list {
  margin: 4px 0 0;
  padding: 0 0 0 34px;
  list-style: disc;

  li {
    overflow-wrap: anywhere;
  }
}
</style>
