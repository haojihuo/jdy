<script setup lang="ts">
import { computed, inject, ref } from 'vue';
import { ElIcon } from 'element-plus';
import { ArrowRight, CircleCheckFilled, Loading, WarningFilled } from '@element-plus/icons-vue';
import ShotThumb from './shot-thumb.vue';
import { type WorkGroup, isSlowTool } from './chat-timeline';
import { assistantKey } from './use-assistant';
import { spanText, studioKey } from './use-studio';

/**
 * 对话里的「过程」：助手一步一步在干什么。正在做的时候是展开的，每一步有状态；
 * 超过十来秒的写上已经多久了，写页面、看截图这两样慢的写明「一般要一两分钟」——人知道它没卡住。
 * 做完以后收成一行，点开还能看。
 */
defineOptions({ name: 'CustomPageChatWork' });

const props = defineProps<{ group: WorkGroup; live: boolean }>();

const assistant = inject(assistantKey)!;
const studio = inject(studioKey)!;
/** 人点过展开 / 收起以后就听人的 */
const picked = ref<boolean | null>(null);
const openErrors = ref<Set<number>>(new Set());

const active = computed(() => props.live && props.group.running);
const open = computed(() => picked.value ?? active.value);
const pageId = computed(() => studio.page.value?.id ?? 0);

const headText = computed(() => {
  if (active.value) {
    const current = [...props.group.rows].reverse().find((row) => row.kind === 'step' && row.event.status === 'running');
    return current && current.kind === 'step' ? current.event.label : '正在做…';
  }
  const took = props.group.seconds >= 5 ? `，用了 ${spanText(props.group.seconds)}` : '';
  return `${props.group.summary}${took}`;
});

function elapsed(seq: number, running: boolean): string {
  const seconds = assistant.stepSeconds(seq);
  if (seconds === null || seconds < 10) return '';
  return running ? `已经 ${spanText(seconds)}` : `用了 ${spanText(seconds)}`;
}

function toggleErrors(seq: number) {
  const next = new Set(openErrors.value);
  if (next.has(seq)) next.delete(seq);
  else next.add(seq);
  openErrors.value = next;
}
</script>

<template>
  <div class="pg-work" :class="{ 'is-active': active }">
    <button type="button" class="pg-work__head" :aria-expanded="open" @click="picked = !open">
      <ElIcon v-if="active" class="pg-work__spin is-loading"><Loading /></ElIcon>
      <ElIcon v-else-if="group.failed" class="pg-work__state is-warn"><WarningFilled /></ElIcon>
      <ElIcon v-else class="pg-work__state is-ok"><CircleCheckFilled /></ElIcon>
      <span class="pg-work__head-text">{{ headText }}</span>
      <ElIcon class="pg-work__arrow" :class="{ 'is-open': open }"><ArrowRight /></ElIcon>
    </button>

    <ol v-if="open" class="pg-work__rows">
      <li v-for="row in group.rows" :key="row.seq" class="pg-work__row">
        <template v-if="row.kind === 'step'">
          <span class="pg-work__mark" :class="`is-${row.event.status}`" aria-hidden="true">
            <ElIcon v-if="row.event.status === 'running'" class="is-loading"><Loading /></ElIcon>
          </span>
          <div class="pg-work__body">
            <p class="pg-work__label" :class="{ 'is-failed': row.event.status === 'failed' }">
              {{ row.event.label }}
              <span v-if="row.event.status === 'failed'" class="pg-work__tag">没成</span>
            </p>
            <p v-if="row.event.detail" class="pg-work__detail">{{ row.event.detail }}</p>
            <p v-if="row.event.status === 'running'" class="pg-work__detail">
              <template v-if="isSlowTool(row.event.tool)">这一步一般要一两分钟。</template>
              {{ elapsed(row.seq, true) }}
            </p>
            <p v-else-if="elapsed(row.seq, false)" class="pg-work__detail">{{ elapsed(row.seq, false) }}</p>
          </div>
        </template>

        <template v-else-if="row.kind === 'build'">
          <span class="pg-work__mark is-failed" aria-hidden="true" />
          <div class="pg-work__body">
            <button type="button" class="atx-link is-danger" :aria-expanded="openErrors.has(row.seq)" @click="toggleErrors(row.seq)">
              编译没过，{{ row.event.errors.length }} 处问题（它会接着改）
            </button>
            <ul v-if="openErrors.has(row.seq)" class="pg-work__errors">
              <li v-for="(item, index) in row.event.errors.slice(0, 30)" :key="index">
                <span v-if="item.line" class="pg-work__line">第 {{ item.line }} 行</span>{{ item.message }}
              </li>
            </ul>
          </div>
        </template>

        <template v-else-if="row.kind === 'version'">
          <span class="pg-work__mark is-saved" aria-hidden="true" />
          <div class="pg-work__body">
            <p class="pg-work__label">
              存为第 {{ row.event.no }} 版
              <button type="button" class="atx-link" @click="studio.view(row.event.version_id)">看这一版</button>
            </p>
            <p v-if="row.event.note" class="pg-work__detail">{{ row.event.note }}</p>
          </div>
        </template>

        <template v-else>
          <span class="pg-work__mark is-ok" aria-hidden="true" />
          <div class="pg-work__body">
            <p class="pg-work__label">它看了一眼预览的样子</p>
            <ShotThumb
              v-if="pageId"
              :page-id="pageId"
              :shot-id="row.event.id"
              :width="row.event.width"
              :height="row.event.height"
            />
            <p v-if="row.event.data_mode === 'sample'" class="pg-work__detail">
              截图里是假数据（这家企业没有开外部 AI 授权，真实数据不发给模型）。
            </p>
            <ul v-if="row.event.findings?.length" class="pg-work__findings">
              <li v-for="(text, index) in row.event.findings" :key="index">{{ text }}</li>
            </ul>
            <p v-else class="pg-work__detail">程序检查没发现问题。</p>
          </div>
        </template>
      </li>
    </ol>
  </div>
</template>

<style lang="scss">
.pg-work {
  background: var(--at-fill);
  border-radius: var(--at-radius-sm);

  &.is-active {
    background: var(--at-blue-soft);
  }
}

.pg-work__head {
  display: flex;
  gap: 8px;
  align-items: center;
  width: 100%;
  min-height: 36px;
  padding: 6px 10px;
  font: inherit;
  font-size: 13px;
  color: var(--at-text);
  text-align: left;
  cursor: pointer;
  background: none;
  border: none;
  border-radius: var(--at-radius-sm);

  &:hover .pg-work__arrow {
    color: var(--at-ink);
  }
}

.pg-work__head-text {
  flex: 1;
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.pg-work__spin {
  flex: none;
  font-size: 15px;
  color: var(--at-blue);
}

.pg-work__state {
  flex: none;
  font-size: 15px;

  &.is-ok {
    color: var(--at-green-dot);
  }

  &.is-warn {
    color: #e0a030;
  }
}

.pg-work__arrow {
  flex: none;
  font-size: 12px;
  color: var(--at-faint);
  transition: transform 0.2s var(--at-ease);

  &.is-open {
    transform: rotate(90deg);
  }
}

.pg-work__rows {
  display: flex;
  flex-direction: column;
  gap: 8px;
  margin: 0;
  padding: 2px 10px 10px 13px;
  list-style: none;
}

.pg-work__row {
  display: flex;
  gap: 10px;
  align-items: flex-start;
}

.pg-work__mark {
  display: inline-flex;
  flex: none;
  align-items: center;
  justify-content: center;
  width: 10px;
  height: 20px;
  font-size: 12px;
  color: var(--at-blue);

  &::before {
    width: 6px;
    height: 6px;
    content: '';
    background: var(--at-green-dot);
    border-radius: 50%;
  }

  &.is-running::before {
    display: none;
  }

  &.is-failed::before {
    background: var(--at-red);
  }

  &.is-saved::before {
    background: var(--at-blue);
  }
}

.pg-work__body {
  flex: 1;
  min-width: 0;
}

.pg-work__label {
  display: flex;
  flex-wrap: wrap;
  gap: 4px 8px;
  align-items: baseline;
  margin: 0;
  font-size: 13px;
  line-height: 20px;
  color: var(--at-text);
  overflow-wrap: anywhere;

  &.is-failed {
    color: var(--el-color-danger-dark-2);
  }
}

.pg-work__tag {
  font-size: 12px;
  color: var(--at-red);
}

.pg-work__detail {
  margin: 0;
  font-size: 12px;
  line-height: 1.6;
  color: var(--at-faint);
  overflow-wrap: anywhere;
}

.pg-work__errors,
.pg-work__findings {
  margin: 4px 0 0;
  padding: 0;
  font-size: 12px;
  line-height: 1.7;
  list-style: none;
  color: var(--at-text);
  overflow-wrap: anywhere;
}

.pg-work__findings li {
  color: var(--at-amber);
}

.pg-work__line {
  margin-right: 6px;
  font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
  color: var(--at-red);
}
</style>
