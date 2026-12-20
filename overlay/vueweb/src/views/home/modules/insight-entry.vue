<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import { ElDropdown, ElDropdownItem, ElDropdownMenu, ElIcon, ElSkeleton } from 'element-plus';
import { ArrowDown, ArrowRight, ChatLineRound, Coin, DataAnalysis, Document, Promotion, TrendCharts } from '@element-plus/icons-vue';
import type { AiInsightSystem } from '@/service/api/ai-insight';

/**
 * 「AI 问数」卡片：数据源选择胶囊 + 常用提问标签 + 底部自然语言提问输入框。
 * 点击标签或输入问题回车/点发送，直接跳到 AI 问数页并带入该系统与问题。
 */
defineOptions({ name: 'HomeInsightEntry' });

const props = defineProps<{
  systems: AiInsightSystem[] | null;
  loading: boolean;
}>();

const router = useRouter();

const SAMPLES = [
  { text: '最近7天有哪些异常？', full: '最近 7 天有什么异常需要我关注？', icon: TrendCharts },
  { text: '本月各部门提交量对比', full: '本月各部门的提交量对比，谁最多？', icon: DataAnalysis },
  { text: '生成本周数据周报', full: '帮我出一份本周的数据周报', icon: Document },
];

const list = computed(() => props.systems ?? []);
const selectedId = ref<number | null>(null);
const question = ref('');

watch(
  list,
  (arr) => {
    if (arr.length && (!selectedId.value || !arr.some((s) => s.system_app_id === selectedId.value))) {
      selectedId.value = arr[0].system_app_id;
    }
  },
  { immediate: true },
);

const current = computed(() => list.value.find((s) => s.system_app_id === selectedId.value) ?? list.value[0] ?? null);

function selectSystem(id: number) {
  selectedId.value = id;
}

function goInsight(q?: string) {
  const sysId = current.value?.system_app_id;
  const query: Record<string, string> = {};
  if (sysId) query.system = String(sysId);
  const text = (q ?? question.value).trim();
  if (text) query.q = text;
  router.push({ name: 'ai-insight' as never, query });
}

function onSampleClick(full: string) {
  goInsight(full);
}

function onSubmit() {
  goInsight();
}
</script>

<template>
  <section class="ins">
    <header class="ins__head">
      <div class="ins__brand">
        <span class="ins__mark">
          <ElIcon :size="18"><ChatLineRound /></ElIcon>
        </span>
        <div>
          <h2 class="ins__title">AI 问数</h2>
          <p class="ins__sub">用自然语言，探索业务数据。</p>
        </div>
      </div>
      <button v-if="list.length" type="button" class="ins__more" @click="goInsight('')">
        <span>进入问数</span>
        <ElIcon :size="13"><ArrowRight /></ElIcon>
      </button>
    </header>

    <ElSkeleton v-if="loading && !systems" :rows="3" animated />

    <div v-else class="ins__well">
      <div class="ins__source-row">
        <ElDropdown v-if="list.length > 1" trigger="click" @command="selectSystem">
          <button type="button" class="ins__source">
            <span class="ins__source-dot">
              <ElIcon :size="13"><Coin /></ElIcon>
            </span>
            <span class="ins__source-name">{{ current?.name }}</span>
            <span class="ins__source-meta">· {{ current?.forms ?? 0 }}张表</span>
            <ElIcon :size="12" class="ins__source-caret"><ArrowDown /></ElIcon>
          </button>
          <template #dropdown>
            <ElDropdownMenu>
              <ElDropdownItem
                v-for="s in list"
                :key="s.system_app_id"
                :command="s.system_app_id"
              >
                {{ s.name }}（{{ s.forms }} 张表）
              </ElDropdownItem>
            </ElDropdownMenu>
          </template>
        </ElDropdown>

        <button
          v-else-if="current"
          type="button"
          class="ins__source"
          @click="goInsight('')"
        >
          <span class="ins__source-dot">
            <ElIcon :size="13"><Coin /></ElIcon>
          </span>
          <span class="ins__source-name">{{ current.name }}</span>
          <span class="ins__source-meta">· {{ current.forms }}张表</span>
          <ElIcon :size="12" class="ins__source-caret"><ArrowDown /></ElIcon>
        </button>

        <span v-else class="ins__source ins__source--empty">
          发布一套 AI 托管系统后即可直接向数据提问
        </span>
      </div>

      <div class="ins__chips">
        <button
          v-for="s in SAMPLES"
          :key="s.text"
          type="button"
          class="ins__chip"
          @click="onSampleClick(s.full)"
        >
          <ElIcon :size="13" class="ins__chip-icon">
            <component :is="s.icon" />
          </ElIcon>
          <span>{{ s.text }}</span>
        </button>
      </div>

      <form class="ins__ask" @submit.prevent="onSubmit">
        <input
          v-model="question"
          type="text"
          class="ins__input"
          aria-label="向你的数据提问"
          placeholder="向你的数据提问，例如：本月设备异常数量是多少？"
        />
        <button type="submit" class="ins__send" title="提问" aria-label="提问">
          <ElIcon :size="16"><Promotion /></ElIcon>
        </button>
      </form>
    </div>
  </section>
</template>

<style scoped lang="scss">
.ins {
  display: flex;
  flex-direction: column;
  padding: 22px 24px;
  border-radius: 12px;
  border: 1px solid #e6ebf5;
  background: #ffffff;
  box-shadow: 0 1px 4px rgba(15, 23, 42, 0.03);

  &__head {
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    gap: 12px;
    margin-bottom: 14px;
  }

  &__brand {
    display: flex;
    align-items: center;
    gap: 10px;
  }

  &__mark {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 36px;
    height: 36px;
    flex-shrink: 0;
    border-radius: 10px;
    color: #ffffff;
    background: linear-gradient(135deg, #3b82f6, #4f46e5);
  }

  &__title {
    margin: 0;
    font-size: 16px;
    font-weight: 600;
    color: #1e293b;
  }

  &__sub {
    margin: 2px 0 0;
    font-size: 12px;
    color: #64748b;
  }

  &__more {
    display: inline-flex;
    align-items: center;
    gap: 3px;
    padding: 0;
    border: 0;
    background: transparent;
    font-size: 13px;
    font-weight: 500;
    color: #4f46e5;
    cursor: pointer;

    &:hover {
      color: #4338ca;
    }
  }

  &__well {
    display: flex;
    flex-direction: column;
    gap: 12px;
    flex: 1;
    padding: 14px 16px;
    border-radius: 10px;
    border: 1px solid #edf1f9;
    background: #f8fafd;
  }

  &__source-row {
    display: flex;
    align-items: center;
  }

  &__source {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 5px 12px 5px 8px;
    border-radius: 999px;
    border: 1px solid #e2e8f4;
    background: #ffffff;
    font-size: 12px;
    color: #334155;
    cursor: pointer;
    transition: border-color 0.16s ease;

    &:hover {
      border-color: #a5b4fc;
    }

    &--empty {
      color: #64748b;
      cursor: default;
    }

    &-dot {
      display: inline-flex;
      align-items: center;
      justify-content: center;
      width: 20px;
      height: 20px;
      border-radius: 999px;
      color: #047857; /* 审计 Z-181：浅绿底上 #059669 不足 4.5:1 */
      background: #ecfdf5;
    }

    &-name {
      font-weight: 600;
      color: #1e293b;
    }

    &-meta {
      color: #64748b;
    }

    &-caret {
      color: #64748b; /* 审计 Z-181：slate-400 在白底只有 2.56:1，提到 slate-500（4.76:1） */
    }
  }

  &__chips {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
  }

  &__chip {
    display: inline-flex;
    align-items: center;
    gap: 5px;
    padding: 6px 12px;
    border-radius: 8px;
    border: 1px solid #e4eaf6;
    background: #ffffff;
    font-size: 12px;
    color: #334155;
    cursor: pointer;
    transition: all 0.16s ease;

    &:hover {
      color: #4f46e5;
      border-color: #c7d2fe;
      background: #f5f7ff;
    }

    &-icon {
      color: #4f46e5;
    }
  }

  &__ask {
    display: flex;
    align-items: center;
    gap: 8px;
    margin-top: auto;
    padding: 6px 10px 6px 14px;
    border-radius: 9px;
    border: 1px solid #e2e8f4;
    background: #ffffff;
    transition: border-color 0.16s ease, box-shadow 0.16s ease;

    &:focus-within {
      border-color: #6366f1;
      box-shadow: 0 2px 8px rgba(79, 70, 229, 0.08);
    }
  }

  &__input {
    flex: 1;
    min-width: 0;
    height: 28px;
    padding: 0;
    border: 0;
    outline: none;
    background: transparent;
    font-size: 13px;
    color: #1e293b;

    &::placeholder {
      color: #64748b; /* 审计 Z-181：slate-400 在白底只有 2.56:1，提到 slate-500（4.76:1） */
    }
  }

  &__send {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 28px;
    height: 28px;
    flex-shrink: 0;
    border: 0;
    border-radius: 7px;
    color: #64748b;
    background: transparent;
    cursor: pointer;
    transition: color 0.16s ease, background 0.16s ease;

    &:hover {
      color: #4f46e5;
      background: #eef2ff;
    }
  }
}
</style>
