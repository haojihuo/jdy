<script setup lang="ts">
import { computed, ref } from 'vue';
import { ElButton } from 'element-plus';
import type { AiStudioReview, AiStudioReviewItem } from '@/service/api/ai-studio';
import CardShell from './card-shell.vue';

/**
 * 生成后的检查：单子会不会走到一半没人管、能自动带的是不是还在手填。
 *
 * 只提醒，不影响发布。先列 5 条；「不用管」的以后不再提；能由程序改的一键改，要 AI 改的只把话填进输入框。
 */
defineOptions({ name: 'AiStudioReviewCard' });

const props = defineProps<{ review: AiStudioReview; busy: boolean; open: boolean }>();
const emit = defineEmits<{
  toggle: [];
  jump: [place: AiStudioReviewItem['places'][number], rule: string];
  fix: [item: AiStudioReviewItem];
  ask: [text: string];
  dismiss: [keys: string[]];
  restore: [];
}>();

const SHOWN = 5;
const all = ref(false);
const shown = computed(() => (all.value ? props.review.items : props.review.items.slice(0, SHOWN)));
const groups = computed(() =>
  [
    { key: 'todo', title: '发布时先没建的' },
    { key: 'flow', title: '流程' },
    { key: 'link', title: '联动' },
  ]
    .map((g) => ({ ...g, items: shown.value.filter((i) => i.group === g.key) }))
    .filter((g) => g.items.length),
);
const title = computed(() => (props.review.total ? `检查了一遍，有 ${props.review.total} 条建议` : '检查了一遍，没有要提醒的'));
</script>

<template>
  <CardShell :title="title" meta="不影响发布">
    <template v-if="open">
      <section v-for="g in groups" :key="g.key" class="review__group">
        <h4>{{ g.title }}</h4>
        <article v-for="item in g.items" :key="item.key" class="review__item">
          <p>
            <em v-if="item.confirm">请确认：</em>{{ item.text }}
          </p>
          <div class="review__acts">
            <ElButton v-if="item.fix?.type === 'program'" size="small" type="primary" plain :disabled="busy" @click="emit('fix', item)">
              {{ item.fix.label }}
            </ElButton>
            <ElButton v-else-if="item.fix?.ask" size="small" plain :disabled="busy" title="把话填进输入框，您看过再发" @click="emit('ask', item.fix.ask)">
              {{ item.fix.label }}
            </ElButton>
            <ElButton v-for="p in item.places.slice(0, 1)" :key="p.form" size="small" text @click="emit('jump', p, item.rule)">
              {{ item.places.length > 1 ? `看「${p.name}」` : '去看看' }}
            </ElButton>
            <ElButton size="small" text :disabled="busy" @click="emit('dismiss', item.keys)">不用管</ElButton>
          </div>
        </article>
      </section>
      <button v-if="review.items.length > SHOWN" type="button" class="review__more" @click="all = !all">
        {{ all ? '只看前 5 条' : `还有 ${review.items.length - SHOWN} 条` }}
      </button>
    </template>

    <template #footer>
      <ElButton v-if="review.total" size="small" text @click="emit('toggle')">{{ open ? '收起' : '展开看看' }}</ElButton>
      <ElButton v-if="review.dismissed" size="small" text :disabled="busy" @click="emit('restore')">
        找回「不用管」的 {{ review.dismissed }} 条
      </ElButton>
      <slot name="more" />
    </template>
  </CardShell>
</template>

<style scoped lang="scss">
.review__group {
  & + & {
    margin-top: 10px;
  }

  h4 {
    margin: 0 0 4px;
    font-size: 12px;
    font-weight: 600;
    color: var(--el-text-color-secondary);
  }
}

.review__item {
  padding: 8px 0;
  border-top: 1px solid var(--el-border-color-lighter);

  p {
    margin: 0;
    overflow-wrap: anywhere;
    color: var(--el-text-color-primary);
  }

  em {
    font-style: normal;
    color: var(--el-color-warning-dark-2);
  }
}

.review__acts {
  display: flex;
  flex-wrap: wrap;
  gap: 4px;
  margin-top: 6px;

  :deep(.el-button + .el-button) {
    margin-left: 0;
  }
}

.review__more {
  width: 100%;
  padding: 6px 0;
  border: 0;
  background: none;
  font-size: 12px;
  color: var(--el-color-primary);
  cursor: pointer;
}
</style>
