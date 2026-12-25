<script setup lang="ts">
import { computed } from 'vue';
import type { ExtCard } from '@/service/api/ext-build';
import { extName } from '@/utils/ext-name';
import { consentText } from './view-model';

/** 说明卡：由定义算出来的（后台给什么写什么），不是 AI 另写的一段话 */
defineOptions({ name: 'ExtSpecCard' });

const props = defineProps<{ card: ExtCard | null; published: boolean; version: number | null }>();
defineEmits<{ (e: 'consent'): void }>();

const consent = computed(() => (props.card ? consentText(props.card) : null));
const status = computed(() => (props.published ? `已发布${props.version ? ` 第 ${props.version} 版` : ''}` : '草稿，没有发布'));
</script>

<template>
  <section class="bp-card" aria-label="说明卡">
    <header class="bp-card__head">
      <h2 class="bp-card__title">{{ card ? `说明卡：${card.name}` : '说明卡' }}</h2>
      <span v-if="card" class="atx-tag" :class="published ? 'atx-tag--green' : 'atx-tag--blue'">{{ status }}</span>
    </header>
    <p v-if="!card" class="bp-empty">说清楚以后，这里会写明：给它什么、它给出什么、分几步、每次几点。</p>
    <dl v-else class="sc-list">
      <dt>给它什么</dt>
      <dd>{{ card.inputs.map((p) => p.label).join('、') || '暂时没有' }}</dd>
      <dt>它给出什么</dt>
      <dd>
        <span v-for="(o, i) in card.outputs" :key="o.key">
          {{ o.label }}<span v-if="o.added" class="atx-tag atx-tag--amber sc-new">刚加上</span><template v-if="i < card.outputs.length - 1">、</template>
        </span>
        <template v-if="!card.outputs.length">暂时没有</template>
      </dd>
      <template v-if="card.steps.length">
        <dt>分几步</dt>
        <dd>
          <ol class="sc-steps">
            <li v-for="(s, i) in card.steps" :key="i">{{ i + 1 }} {{ s }}</li>
          </ol>
        </dd>
      </template>
      <dt>谁来干</dt>
      <dd>{{ card.provider?.text || '暂时没有' }}</dd>
      <dt>数据授权</dt>
      <dd :class="{ 'is-warn': !consent?.ok }">
        {{ consent?.text }}
        <button v-if="!consent?.ok && card.consent?.can_grant" type="button" class="atx-link" @click="$emit('consent')">去授权</button>
      </dd>
      <dt>每次几点</dt>
      <dd>{{ card.price?.text || '按用量扣点' }}</dd>
      <dt>挂在哪里</dt>
      <dd>{{ card.attach?.text || `先不挂。发布以后，随时可以把这个${extName.item}挂到表单上` }}</dd>
    </dl>
  </section>
</template>

<style scoped lang="scss">
.sc-list {
  display: grid;
  grid-template-columns: 76px minmax(0, 1fr);
  gap: 10px 18px;
  margin: 0;
  font-size: 14px;
  line-height: 1.6;

  dt {
    color: var(--at-muted);
  }

  dd {
    min-width: 0;
    margin: 0;
    color: var(--at-ink);
    overflow-wrap: anywhere;

    &.is-warn {
      color: var(--at-amber);
    }
  }

  .atx-link,
  .sc-new {
    margin-left: 6px;
  }
}

.sc-steps {
  display: flex;
  flex-wrap: wrap;
  gap: 2px 8px;
  padding: 0;
  margin: 0;
  list-style: none;

  li:not(:last-child)::after {
    margin-left: 8px;
    color: var(--at-faint);
    content: '→';
  }
}

@media (max-width: 480px) {
  .sc-list {
    grid-template-columns: 68px minmax(0, 1fr);
    column-gap: 10px;
  }
}
</style>
