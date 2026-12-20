<script setup lang="ts">
import { cubeAi } from './controller';
import { computed } from 'vue';
import type { FinishCheck, FinishItem, FinishReport } from './types';

/** 搭完以后：搭了什么、还差什么、下一步去哪点。发布和启用都由人自己点 */
defineOptions({ name: 'CubeAiFinishCard' });

const props = defineProps<{ report: FinishReport; stopped?: boolean; busy?: string }>();
const emit = defineEmits<{
  open: [item: FinishItem];
  go: [check: FinishCheck];
  publish: [];
  retry: [];
}>();

const todo = computed(() => props.report.checks.filter((c) => !c.ok));
const firstForm = computed(() => props.report.items.find((i) => i.kind === 'form' && i.state !== 'failed' && i.columnId) ?? null);
</script>

<template>
  <!-- data-ask：卡比窗口高时停在开头，先看到搭了什么、哪张没搭成 -->
  <div class="cai-m" data-ask @pointerenter="cubeAi.refreshReport()">
    {{ stopped ? '先停在这里，已经搭好的都留着' : '搭好了' }}<template v-if="report.points !== null">，这次一共用了 {{ Math.round(report.points).toLocaleString('zh-CN') }} 点</template>。每一张都能点开看，想改哪里直接跟我说，或者自己动手改。
    <div v-if="report.items.length" class="cai-box">
      <ul>
        <li v-for="item in report.items" :key="item.key">
          <button type="button" class="cai-item" :disabled="!item.columnId" @click="emit('open', item)">{{ item.name }}</button>
          <em :class="{ 'is-ok': item.state === 'ok', 'is-todo': item.state === 'todo', 'is-bad': item.state === 'failed' }">{{ item.detail }}</em>
        </li>
      </ul>
    </div>

    <p v-for="(text, i) in report.kept" :key="`k${i}`" class="cai-meta">{{ text }}</p>

    <div v-if="report.issues.length" class="cai-tip is-warn">
      有 {{ report.issues.length }} 张没搭成：
      <div v-for="issue in report.issues" :key="issue.id">{{ issue.name }}，{{ issue.reason }}</div>
      <div class="cai-acts">
        <button type="button" class="cai-btn is-sm" :disabled="Boolean(busy)" @click="emit('retry')">
          再搭一次这几张
        </button>
      </div>
    </div>

    <div v-if="report.checks.length" class="cai-box">
      <b class="cai-box__title">{{ todo.length ? `发布前还差 ${todo.length} 件事` : '发布前检查都过了' }}</b>
      <ul class="cai-checks">
        <li v-for="c in report.checks" :key="c.key" :class="{ 'is-done': c.ok }">
          <i aria-hidden="true">{{ c.ok ? '✓' : '' }}</i>
          <span>{{ c.text }}<span v-if="c.ok" class="cai-sr">，已完成</span></span>
          <button v-if="!c.ok && c.action" type="button" class="cai-link" @click="emit('go', c)">
            {{ c.action === 'flow' ? '去启用' : c.action === 'publish' ? '去设置' : c.action === 'members' ? '去加人' : '去看看' }}
          </button>
        </li>
      </ul>
    </div>

    <div v-if="report.notes.length" class="cai-meta">
      这几处要你自己补一下：
      <ul class="cai-notes">
        <li v-for="(text, i) in report.notes" :key="i">{{ text }}</li>
      </ul>
    </div>

    <p class="cai-meta">现在还没发布，员工看不到。</p>
    <div v-if="report.items.length" class="cai-acts">
      <button type="button" class="cai-btn is-sm is-ai" @click="emit('publish')">发布给员工</button>
      <button v-if="firstForm" type="button" class="cai-btn is-sm" @click="emit('open', firstForm)">先试填一张</button>
    </div>
  </div>
</template>
