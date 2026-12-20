<script setup lang="ts">
import { useRouter } from 'vue-router';
import type { RouteLocationRaw } from 'vue-router';
import { ElButton, ElResult } from 'element-plus';

/**
 * 缺少上下文参数时的引导页（审计 Z-177 / UI-08）。
 *
 * 设计器类页面靠 URL 上的系统 / 栏目参数工作。通过书签、刷新丢参或别人转发的链接进来时，
 * 原来仍显示一个能点「保存」却永远保存不了的空编辑器。这里整块盖住编辑器，
 * 说明原因并给一个返回入口。用 fixed 盖住整个视口：这样只需在编辑器模板里插一行，
 * 不用给上游编辑器根元素加 v-if / v-else（锚点补丁只能插不能改）。
 */
defineOptions({ name: 'Jdy2MissingContext' });

const props = withDefaults(
  defineProps<{
    title?: string;
    description?: string;
    backText?: string;
    /** 返回目标，不传则 router.back() */
    backTo?: RouteLocationRaw;
  }>(),
  {
    title: '缺少必要的参数',
    description: '请从「基础设置 → CUBE 系统」中选择具体的系统和栏目后再进入。',
    backText: '返回',
    backTo: undefined,
  },
);

const router = useRouter();

function goBack(): void {
  if (props.backTo) {
    router.push(props.backTo);
    return;
  }
  router.back();
}
</script>

<template>
  <div class="jdy2-missing-context" role="alert">
    <ElResult icon="info" :title="title" :sub-title="description">
      <template #extra>
        <ElButton type="primary" @click="goBack">{{ backText }}</ElButton>
      </template>
    </ElResult>
  </div>
</template>

<style scoped>
.jdy2-missing-context {
  position: fixed;
  inset: 0;
  z-index: 2000;
  display: flex;
  align-items: center;
  justify-content: center;
  background: var(--el-bg-color, #fff);
}
</style>
