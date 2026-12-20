<script setup lang="ts">
import { computed } from 'vue';
import { ElButton, ElDialog, ElTag } from 'element-plus';
import type { AiToolRunResult } from '@/service/api/ai-tools';

/**
 * 填写体检结果卡（confirm = notify）：只把 AI 的检查结论给人看，不写任何字段。
 * 提交前触发时给「返回修改 / 仍然提交」两个按钮；按钮 / 失焦触发时只有「知道了」。
 */

export interface CheckItem {
  key: string;
  label: string;
  display: string;
  evidence?: string;
  /** 是否 / 合格类：true = 通过 */
  pass?: boolean | null;
}

const props = defineProps<{
  visible: boolean;
  title: string;
  items: CheckItem[];
  result: AiToolRunResult | null;
  /** 提交前触发：显示「仍然提交」 */
  submitFlow: boolean;
}>();

const emit = defineEmits<{
  (e: 'update:visible', v: boolean): void;
  /** 继续提交 / 知道了 */
  (e: 'proceed'): void;
  /** 返回修改 */
  (e: 'back'): void;
}>();

const verdict = computed<'pass' | 'fail' | null>(() => {
  const flags = props.items.map((i) => i.pass).filter((p): p is boolean => typeof p === 'boolean');
  if (!flags.length) return null;
  return flags.every(Boolean) ? 'pass' : 'fail';
});

function close(kind: 'proceed' | 'back') {
  emit('update:visible', false);
  if (kind === 'proceed') emit('proceed');
  else emit('back');
}
</script>

<template>
  <ElDialog
    :model-value="visible"
    :title="title"
    width="600px"
    append-to-body
    destroy-on-close
    :close-on-click-modal="false"
    class="ai-check-card"
    @update:model-value="(v: boolean) => (v ? emit('update:visible', true) : close('back'))"
  >
    <div v-if="verdict" class="ai-check-card__verdict" :class="`is-${verdict}`">
      {{ verdict === 'pass' ? 'AI 没有发现明显问题' : 'AI 发现了需要留意的地方' }}
    </div>

    <ul v-if="result?.warnings?.length" class="ai-check-card__warnings">
      <li v-for="(w, i) in result.warnings" :key="i">{{ w }}</li>
    </ul>

    <div v-for="item in items" :key="item.key" class="ai-check-card__item">
      <div class="ai-check-card__label">
        {{ item.label }}
        <ElTag v-if="item.pass === true" size="small" type="success" effect="light">通过</ElTag>
        <ElTag v-else-if="item.pass === false" size="small" type="danger" effect="light">有问题</ElTag>
      </div>
      <div class="ai-check-card__value">{{ item.display }}</div>
      <div v-if="item.evidence" class="ai-check-card__evidence">依据：{{ item.evidence }}</div>
    </div>

    <div v-if="result?.sources?.length" class="ai-check-card__sources">
      参考资料：{{ result.sources.map((s) => s.name).join('、') }}
    </div>

    <template #footer>
      <div class="ai-check-card__footer">
        <span class="ai-check-card__hint">AI 只提示，不会改动任何字段。</span>
        <div v-if="submitFlow">
          <ElButton @click="close('back')">返回修改</ElButton>
          <ElButton type="primary" @click="close('proceed')">仍然提交</ElButton>
        </div>
        <div v-else>
          <ElButton type="primary" @click="close('proceed')">知道了</ElButton>
        </div>
      </div>
    </template>
  </ElDialog>
</template>

<style scoped lang="scss">
.ai-check-card__verdict {
  padding: 10px 12px;
  margin-bottom: 10px;
  font-size: 13px;
  font-weight: 600;
  border-radius: 6px;

  &.is-pass {
    color: var(--el-color-success-dark-2);
    background: var(--el-color-success-light-9);
  }

  &.is-fail {
    color: var(--el-color-danger-dark-2);
    background: var(--el-color-danger-light-9);
  }
}

.ai-check-card__warnings {
  margin: 0 0 10px;
  padding: 8px 12px 8px 26px;
  font-size: 12px;
  line-height: 1.7;
  color: var(--el-color-warning-dark-2);
  background: var(--el-color-warning-light-9);
  border-radius: 6px;
}

.ai-check-card__item {
  padding: 8px 0;
  border-bottom: 1px solid var(--el-border-color-lighter);
}

.ai-check-card__label {
  display: flex;
  gap: 6px;
  align-items: center;
  font-size: 13px;
  font-weight: 500;
}

.ai-check-card__value {
  margin-top: 4px;
  font-size: 13px;
  line-height: 1.7;
  white-space: pre-wrap;
  word-break: break-all;
}

.ai-check-card__evidence,
.ai-check-card__sources {
  margin-top: 4px;
  font-size: 12px;
  color: var(--el-text-color-secondary);
}

.ai-check-card__sources {
  margin-top: 10px;
}

.ai-check-card__footer {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
}

.ai-check-card__hint {
  font-size: 12px;
  color: var(--el-text-color-placeholder);
}
</style>
