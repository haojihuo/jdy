<script setup lang="ts">
import { Document, DataAnalysis, Folder, Promotion } from '@element-plus/icons-vue';
import { ElIcon } from 'element-plus';

/**
 * 目录还没出来时那一栏摆什么。
 *  - 还没说需求：一幅虚线框起来的示意 + 三步说明。名字故意写成「一张表单」「要审批的表单」，
 *    不写具体业务，免得被当成已经建好的东西。
 *  - AI 正在规划：骨架条，告诉他这里马上会有。
 */
defineOptions({ name: 'AiStudioDirectoryPlaceholder' });

defineProps<{
  /** sketch = 示意；waiting = 骨架 */
  mode: 'sketch' | 'waiting';
  /** 骨架要不要流动：AI 没在干活时不动 */
  live?: boolean;
}>();

const ROWS = [
  { icon: Folder, text: '一类业务', indent: 0 },
  { icon: Document, text: '一张表单', indent: 1 },
  { icon: Promotion, text: '要审批的表单', indent: 1 },
  { icon: Folder, text: '另一类业务', indent: 0 },
  { icon: Document, text: '一张表单', indent: 1 },
  { icon: DataAnalysis, text: '数据看板', indent: 0 },
];

const STEPS = [
  { title: '说需求', text: '在左边说说要管什么业务，也可以带上表格或截图。' },
  { title: '确认目录', text: 'AI 先列出要建哪些表单，你觉得对了再往下做。' },
  { title: '看着它做出来', text: '表单、审批、打印、报表依次生成，满意了再发布。' },
];
</script>

<template>
  <div class="dir flex flex-col overflow-hidden">
    <div class="dir__head shrink-0 px-3 text-14px font-600">目录</div>

    <div v-if="mode === 'waiting'" class="flex flex-col gap-3.5 p-3">
      <p class="m-0 text-12px text-[var(--el-text-color-secondary)] leading-relaxed">
        要建的表单会列在这里，你看过、确认了才开始做。
      </p>
      <span
        v-for="i in 9"
        :key="i"
        class="dir__bar"
        :class="{ 'is-live': live }"
        :style="{ width: `${50 + ((i * 13) % 34)}%`, marginLeft: i % 3 === 1 ? '0' : '16px' }"
      />
    </div>

    <div v-else class="min-h-0 flex-1 overflow-y-auto p-3">
      <figure class="dir__sketch m-0 rd-8px px-2.5 pb-2.5 pt-2">
        <figcaption class="mb-1.5 text-12px text-[var(--el-text-color-secondary)]">示意：目录会长这样</figcaption>
        <div
          v-for="(row, i) in ROWS"
          :key="i"
          class="dir__row flex items-center gap-1.5 text-13px"
          :style="{ paddingLeft: `${row.indent * 16}px` }"
        >
          <ElIcon :size="14" class="shrink-0"><component :is="row.icon" /></ElIcon>
          <span class="truncate">{{ row.text }}</span>
        </div>
      </figure>

      <ol class="dir__steps m-0 mt-5 list-none p-0">
        <li v-for="(s, i) in STEPS" :key="s.title" class="flex gap-2">
          <span class="dir__num shrink-0">{{ i + 1 }}</span>
          <div class="min-w-0">
            <div class="text-13px font-600 leading-20px">{{ s.title }}</div>
            <div class="text-12px text-[var(--el-text-color-secondary)] leading-relaxed">{{ s.text }}</div>
          </div>
        </li>
      </ol>
    </div>
  </div>
</template>

<style scoped lang="scss">
.dir__head {
  height: 40px;
  line-height: 40px;
  border-bottom: 1px solid var(--ai-line);
}

.dir__sketch {
  border: 1px dashed var(--el-border-color);
}

.dir__row {
  height: 26px;
  color: var(--el-text-color-placeholder);
}

.dir__steps {
  display: flex;
  flex-direction: column;
  gap: 14px;
}

.dir__num {
  width: 20px;
  height: 20px;
  font-size: 12px;
  font-weight: 600;
  line-height: 20px;
  color: var(--el-color-primary);
  text-align: center;
  border-radius: 50%;
  background: var(--el-color-primary-light-9);
}

.dir__bar {
  display: block;
  height: 10px;
  border-radius: 4px;
  background: var(--el-fill-color);

  &.is-live {
    background: linear-gradient(
      90deg,
      var(--el-fill-color) 25%,
      var(--el-fill-color-light) 37%,
      var(--el-fill-color) 63%
    );
    background-size: 400% 100%;
    animation: dir-shimmer 1.4s ease-in-out infinite;
  }
}

@keyframes dir-shimmer {
  from {
    background-position: 100% 50%;
  }

  to {
    background-position: 0 50%;
  }
}
</style>
