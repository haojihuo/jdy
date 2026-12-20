<script setup lang="ts">
import { computed, ref } from 'vue';
import { ElButton } from 'element-plus';
import { INDUSTRY_GROUPS, type IndustryTemplate } from '../../industry-templates';

/**
 * 还没说需求时，主内容区摆行业示例：点一块，整段需求填进左边输入框，由他改完再发。
 * 不替他发送 —— 示例的作用是示范「要说到哪个程度」，不是让人一键生成一套别人的系统。
 */
defineOptions({ name: 'AiStudioExamplesBoard' });

const emit = defineEmits<{
  (e: 'pick', template: IndustryTemplate): void;
  (e: 'experts'): void;
}>();

defineProps<{
  /** 已经填进输入框的那一条 */
  picked: string;
}>();

const ALL = 'all';
const filter = ref(ALL);

const tabs = computed(() => [{ key: ALL, name: '全部' }, ...INDUSTRY_GROUPS.map((g) => ({ key: g.key, name: g.name }))]);
const groups = computed(() => INDUSTRY_GROUPS.filter((g) => filter.value === ALL || g.key === filter.value));
</script>

<template>
  <div class="examples h-full overflow-y-auto">
    <div class="examples__inner">
      <h2 class="m-0 text-20px font-600 leading-snug">想做一套什么系统？</h2>
      <p class="mb-0 mt-1.5 text-14px text-[var(--el-text-color-regular)] leading-relaxed">
        直接在左边说你要管的业务就行。不知道怎么说，就点一个接近的示例，它会填进左边的输入框，改好了再发送。
      </p>

      <slot name="hint" />

      <div class="examples__tabs" role="group" aria-label="按行业筛选">
        <button
          v-for="t in tabs"
          :key="t.key"
          type="button"
          class="examples__tab"
          :class="{ 'is-active': t.key === filter }"
          :aria-pressed="t.key === filter"
          @click="filter = t.key"
        >
          {{ t.name }}
        </button>
      </div>

      <section v-for="g in groups" :key="g.key" class="examples__group">
        <h3 class="m-0 mb-2 text-14px font-600">{{ g.name }}</h3>
        <div class="examples__grid" :class="{ 'is-three': g.templates.length > 2 }">
          <button
            v-for="t in g.templates"
            :key="t.title"
            type="button"
            class="examples__card"
            :class="{ 'is-picked': picked === t.title }"
            :title="t.prompt"
            @click="emit('pick', t)"
          >
            <span class="examples__title">{{ t.title }}</span>
            <span class="examples__brief">{{ t.brief }}</span>
            <span class="examples__action">{{ picked === t.title ? '已填到左边，改好后发送' : '填到左边' }}</span>
          </button>
        </div>
      </section>

      <p class="mb-0 mt-6 text-13px text-[var(--el-text-color-secondary)]">
        AI 会按你的需求自动匹配行业专家。想自己定？
        <ElButton link type="primary" class="!text-13px" @click="emit('experts')">指定专家</ElButton>
      </p>
    </div>
  </div>
</template>

<style scoped lang="scss">
.examples {
  container-type: inline-size;
  background: var(--el-bg-color-page);
}

.examples__inner {
  max-width: 1080px;
  margin: 0 auto;
  /* 右边多留一点：悬浮球默认停在那儿，别压住卡片上的字 */
  padding: 28px 64px 88px 28px;
}

.examples__tabs {
  display: flex;
  flex-wrap: wrap;
  gap: 4px;
  margin: 18px -10px 14px;
}

.examples__tab {
  height: 30px;
  padding: 0 10px;
  font-size: 13px;
  color: var(--el-text-color-regular);
  cursor: pointer;
  border: none;
  border-radius: 6px;
  background: transparent;

  &:hover {
    background: var(--el-fill-color);
  }

  &:focus-visible {
    outline: 2px solid var(--el-color-primary-light-5);
  }

  &.is-active {
    font-weight: 600;
    color: var(--el-color-primary);
    background: var(--el-color-primary-light-9);
  }
}

.examples__group + .examples__group {
  margin-top: 20px;
}

.examples__grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 12px;
}

@container (min-width: 960px) {
  .examples__grid.is-three {
    grid-template-columns: repeat(3, minmax(0, 1fr));
  }
}

@container (max-width: 520px) {
  .examples__grid {
    grid-template-columns: minmax(0, 1fr);
  }
}

.examples__card {
  display: flex;
  min-height: 112px;
  flex-direction: column;
  padding: 14px 16px 12px;
  text-align: left;
  cursor: pointer;
  border: 1px solid var(--el-border-color-light);
  border-radius: 8px;
  background: var(--el-bg-color);
  transition: border-color 0.15s;

  &:hover {
    border-color: var(--el-color-primary-light-3);
  }

  &:focus-visible {
    outline: 2px solid var(--el-color-primary-light-5);
    outline-offset: 1px;
  }

  &.is-picked {
    border-color: var(--el-color-primary);
  }
}

.examples__title {
  font-size: 15px;
  font-weight: 600;
  line-height: 22px;
  color: var(--el-text-color-primary);
}

.examples__brief {
  margin-top: 4px;
  font-size: 13px;
  line-height: 20px;
  color: var(--el-text-color-secondary);
}

.examples__action {
  margin-top: auto;
  padding-top: 8px;
  font-size: 13px;
  line-height: 20px;
  color: var(--el-color-primary);
}
</style>
