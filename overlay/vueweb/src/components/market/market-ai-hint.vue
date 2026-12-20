<script setup lang="ts">
import { onBeforeUnmount, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import { searchMarket } from '@/service/api/market';

/**
 * AI 生成入口的「市场已有 N 个现成应用」提示（M1 §6.4、契约 §8；由 79-market-fe.mjs 插到首页 AI 横幅与「用 AI 生成系统」对话框）。
 * 用户输入需求停顿 0.8 秒后按需求文字搜一次市场（只取 3 条）；没结果、市场没开、接口出错都不显示，绝不打扰 AI 生成本身。
 */
defineOptions({ name: 'MarketAiHint' });

const props = withDefaults(defineProps<{ text?: string | null; dark?: boolean }>(), { text: '', dark: false });

const router = useRouter();
const total = ref(0);
const top = ref<Api.Market.ProductCard[]>([]);
const query = ref('');
let timer: ReturnType<typeof setTimeout> | null = null;
let seq = 0;

/** 需求描述常是一句话：取前 30 个字作为搜索词，服务端 ngram + 字段词表去匹配 */
function keywordOf(t: string): string {
  return t.replace(/[，。,.;；！!？?\s]+/g, ' ').trim().slice(0, 30);
}

async function run(t: string) {
  const q = keywordOf(t);
  const my = ++seq;
  if (q.length < 2) {
    total.value = 0;
    top.value = [];
    return;
  }
  try {
    const r = await searchMarket({ q, per_page: 3 });
    if (my !== seq) return;
    total.value = r.total;
    top.value = r.items.slice(0, 3);
    query.value = q;
  } catch {
    if (my !== seq) return;
    total.value = 0;
    top.value = [];
  }
}

watch(
  () => props.text,
  (t) => {
    if (timer) clearTimeout(timer);
    timer = setTimeout(() => run(t ?? ''), 800);
  },
);

onBeforeUnmount(() => {
  if (timer) clearTimeout(timer);
});

function openSearch() {
  router.push({ name: 'app-market_search' as never, query: { q: query.value } }).catch(() => undefined);
}

function openOne(p: Api.Market.ProductCard) {
  router.push({ name: 'app-market_detail' as never, query: { code: p.code } }).catch(() => undefined);
}
</script>

<template>
  <div v-if="total > 0" class="mah" :class="{ 'is-dark': dark }">
    <span class="mah__lead">应用市场已有 <b>{{ total }}</b> 个现成应用，装上就能用：</span>
    <button v-for="p in top" :key="p.code" type="button" class="mah__chip" @click="openOne(p)">{{ p.title }}</button>
    <button type="button" class="mah__more" @click="openSearch">去看看 →</button>
  </div>
</template>

<style scoped lang="scss">
.mah {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 6px;
  margin-top: 8px;
  padding: 6px 10px;
  border-radius: 8px;
  font-size: 12px;
  color: var(--el-text-color-regular);
  background: var(--el-color-primary-light-9);

  b {
    color: var(--el-color-primary);
  }

  &__chip,
  &__more {
    padding: 2px 8px;
    border: none;
    border-radius: 10px;
    font-size: 12px;
    cursor: pointer;
  }

  &__chip {
    color: var(--el-text-color-primary);
    background: #fff;

    &:hover {
      color: var(--el-color-primary);
    }
  }

  &__more {
    color: var(--el-color-primary);
    background: transparent;
  }

  &.is-dark {
    background: rgba(255, 255, 255, 0.7);
  }
}
</style>
