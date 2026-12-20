<script setup lang="ts">
import { computed, inject, ref } from 'vue';
import { ElButton, ElInput, ElMessage } from 'element-plus';
import { type AssistantPlanEvent, assistantKey } from './use-assistant';

/**
 * 一份方案：页面助手动手之前写的「打算怎么做」——页面分几块、读哪些数据、谁看得到。
 * 「方案」页签里是完整的样子；对话里是短的那种（brief），只有标题、一句话和两个按钮。
 * 等人定的时候：「照这个做」，或者写下哪里要改让它重出一份。
 */
defineOptions({ name: 'CustomPagePlanView' });

const props = withDefaults(defineProps<{ plan: AssistantPlanEvent; brief?: boolean }>(), { brief: false });
const emit = defineEmits<{ detail: [] }>();

const assistant = inject(assistantKey)!;
const feedback = ref('');
const revising = ref(false);
const working = ref<'' | 'accept' | 'revise'>('');

const pending = computed(() => props.plan.status === 'pending');
const status = computed(() => {
  switch (props.plan.status) {
    case 'pending':
      return { text: '等你确认', cls: 'is-warn' };
    case 'accepted':
      return { text: '已确认，照这个做', cls: 'is-ok' };
    case 'revised':
      return { text: '已提意见，重新出方案', cls: '' };
    default:
      return { text: '已作废', cls: '' };
  }
});
const personalCount = computed(() => props.plan.sources.filter((s) => s.personal).length);

async function accept() {
  if (working.value) return;
  working.value = 'accept';
  const result = await assistant.decide(props.plan.id, 'accept');
  working.value = '';
  if (!result.ok) ElMessage.error(result.message);
}

async function revise() {
  const text = feedback.value.trim();
  if (!text) {
    ElMessage.info('先写下哪里要改');
    return;
  }
  if (working.value) return;
  working.value = 'revise';
  const result = await assistant.decide(props.plan.id, 'revise', text);
  working.value = '';
  if (!result.ok) {
    ElMessage.error(result.message);
    return;
  }
  feedback.value = '';
  revising.value = false;
}
</script>

<template>
  <article class="pg-plan" :class="{ 'is-brief': brief, 'is-pending': pending }">
    <header class="pg-plan__head">
      <h3 class="pg-plan__title">{{ plan.title || '页面方案' }}</h3>
      <span class="atx-status" :class="status.cls">{{ status.text }}</span>
    </header>
    <p v-if="plan.summary" class="pg-plan__summary">{{ plan.summary }}</p>

    <template v-if="!brief">
      <section v-if="plan.blocks.length" class="pg-plan__section">
        <h4 class="pg-plan__label">页面分 {{ plan.blocks.length }} 块</h4>
        <ol class="pg-plan__blocks">
          <li v-for="(block, index) in plan.blocks" :key="index" class="pg-plan__block">
            <span class="pg-plan__index">{{ index + 1 }}</span>
            <div class="pg-plan__block-body">
              <strong>{{ block.title }}</strong>
              <p v-if="block.desc">{{ block.desc }}</p>
              <p v-if="block.sources?.length" class="atx-hint">
                用到的数据：
                <code v-for="key in block.sources" :key="key" class="atx-key pg-plan__key">{{ key }}</code>
              </p>
            </div>
          </li>
        </ol>
      </section>

      <section v-if="plan.sources.length" class="pg-plan__section">
        <h4 class="pg-plan__label">要读的数据</h4>
        <p class="pg-plan__lead">
          下面的记录，每个人只看得到自己在表单里有权限看的那些。
          <template v-if="personalCount">其中 {{ personalCount }} 项只给本人看。</template>
        </p>
        <ul class="pg-plan__sources">
          <li v-for="source in plan.sources" :key="source.key" class="pg-plan__source">
            <div class="pg-plan__source-head">
              <strong>{{ source.from_label || source.key }}</strong>
              <code class="atx-key">{{ source.key }}</code>
              <span v-if="source.personal" class="atx-tag atx-tag--green">只给本人看</span>
            </div>
            <p v-if="source.scope">看得到多少：{{ source.scope }}</p>
            <p v-if="source.fields?.length">字段：{{ source.fields.join('、') }}</p>
          </li>
        </ul>
      </section>

      <section v-if="plan.notes?.length" class="pg-plan__section">
        <h4 class="pg-plan__label">要知道的</h4>
        <ul class="pg-plan__notes">
          <li v-for="(note, index) in plan.notes" :key="index">{{ note }}</li>
        </ul>
      </section>

      <p v-if="plan.status === 'revised' && plan.feedback" class="pg-plan__feedback">你提的意见：{{ plan.feedback }}</p>
    </template>

    <p v-else class="pg-plan__brief-meta">
      {{ plan.blocks.length }} 块内容，读 {{ plan.sources.length }} 项数据
      <button type="button" class="atx-link" @click="emit('detail')">看完整方案</button>
    </p>

    <footer v-if="pending" class="pg-plan__actions">
      <div v-if="revising" class="pg-plan__revise">
        <ElInput
          v-model="feedback"
          type="textarea"
          :autosize="{ minRows: 2, maxRows: 6 }"
          maxlength="2000"
          placeholder="哪里要改？比如：排行榜不要，换成近 30 天的趋势图"
          aria-label="对方案的意见"
        />
        <div class="pg-plan__buttons">
          <ElButton size="small" :disabled="working !== ''" @click="revising = false">取消</ElButton>
          <ElButton size="small" :loading="working === 'revise'" :disabled="working === 'accept'" @click="revise">
            发给助手，重新出方案
          </ElButton>
        </div>
      </div>
      <div v-else class="pg-plan__buttons">
        <ElButton :size="brief ? 'small' : 'default'" :disabled="working !== ''" @click="revising = true">再改改</ElButton>
        <ElButton
          type="primary"
          :size="brief ? 'small' : 'default'"
          :loading="working === 'accept'"
          @click="accept"
        >
          照这个做
        </ElButton>
      </div>
    </footer>
  </article>
</template>

<style lang="scss">
.pg-plan {
  display: flex;
  flex-direction: column;
  gap: 16px;
  padding: 24px;
  background: var(--at-surface);
  border: 1px solid var(--at-line);
  border-radius: var(--at-radius);

  &.is-pending {
    border-color: var(--at-blue-line);
  }

  &.is-brief {
    gap: 8px;
    padding: 12px 14px;
    border-radius: var(--at-radius-sm);
  }
}

.pg-plan__head {
  display: flex;
  flex-wrap: wrap;
  gap: 6px 12px;
  align-items: center;
  justify-content: space-between;
}

.pg-plan__title {
  margin: 0;
  font-size: 18px;
  font-weight: 600;
  line-height: 1.4;
  color: var(--at-ink);

  .is-brief & {
    font-size: 14px;
  }
}

.pg-plan__summary {
  max-width: 680px;
  margin: 0;
  font-size: 14px;
  line-height: 1.7;
  color: var(--at-text);
  white-space: pre-line;

  .is-brief & {
    font-size: 13px;
  }
}

.pg-plan__section {
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.pg-plan__label {
  margin: 0;
  font-size: 14px;
  font-weight: 600;
  color: var(--at-ink);
}

.pg-plan__lead {
  max-width: 680px;
  margin: 0;
  font-size: 13px;
  color: var(--at-muted);
}

.pg-plan__blocks,
.pg-plan__sources,
.pg-plan__notes {
  display: flex;
  flex-direction: column;
  gap: 8px;
  margin: 0;
  padding: 0;
  list-style: none;
}

.pg-plan__block {
  display: flex;
  gap: 12px;
  align-items: flex-start;
  padding: 10px 12px;
  background: var(--at-fill);
  border-radius: var(--at-radius-sm);

  p {
    margin: 2px 0 0;
    font-size: 13px;
    line-height: 1.7;
    color: var(--at-text);
  }

  strong {
    font-size: 14px;
    font-weight: 600;
    color: var(--at-ink);
  }
}

.pg-plan__block-body {
  min-width: 0;
}

.pg-plan__index {
  flex: none;
  width: 22px;
  height: 22px;
  font-size: 12px;
  font-weight: 600;
  line-height: 22px;
  color: var(--at-muted);
  text-align: center;
  background: var(--at-surface);
  border: 1px solid var(--at-line);
  border-radius: 50%;
}

.pg-plan__key {
  margin-right: 6px;
}

.pg-plan__source {
  padding: 10px 12px;
  border: 1px solid var(--at-line);
  border-radius: var(--at-radius-sm);

  p {
    margin: 4px 0 0;
    font-size: 13px;
    line-height: 1.7;
    color: var(--at-text);
  }
}

.pg-plan__source-head {
  display: flex;
  flex-wrap: wrap;
  gap: 6px 10px;
  align-items: center;

  strong {
    font-size: 14px;
    font-weight: 600;
    color: var(--at-ink);
  }
}

.pg-plan__notes li {
  position: relative;
  padding-left: 14px;
  font-size: 13px;
  line-height: 1.7;
  color: var(--at-text);

  &::before {
    position: absolute;
    top: 10px;
    left: 2px;
    width: 4px;
    height: 4px;
    content: '';
    background: var(--at-faint);
    border-radius: 50%;
  }
}

.pg-plan__feedback {
  margin: 0;
  padding: 8px 12px;
  font-size: 13px;
  color: var(--at-text);
  background: var(--at-fill);
  border-radius: var(--at-radius-sm);
}

.pg-plan__brief-meta {
  display: flex;
  gap: 10px;
  align-items: center;
  margin: 0;
  font-size: 12px;
  color: var(--at-faint);
}

.pg-plan__actions {
  padding-top: 4px;
}

.pg-plan__buttons {
  display: flex;
  gap: 8px;
  justify-content: flex-end;
}

.pg-plan__revise {
  display: flex;
  flex-direction: column;
  gap: 8px;
}
</style>
