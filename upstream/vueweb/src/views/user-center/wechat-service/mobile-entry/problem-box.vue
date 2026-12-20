<script setup lang="ts">
import { onMounted, ref } from 'vue';
import { CircleCloseFilled } from '@element-plus/icons-vue';
import type { BindProblem } from '@/service/api/weixin-bind';
import { reveal } from './bind-flow';
import CopyRow from './copy-row.vue';

/** 出错提示固定三句：哪里不对、去哪改、改完点哪个按钮 */
defineOptions({ name: 'BindProblemBox' });

defineProps<{
  problem: BindProblem;
  /** 改完要点的按钮名，必须和页面上的按钮一字不差 */
  retry: string;
}>();

const box = ref<HTMLElement>();
// 屏幕矮的时候提示可能在看不见的地方，出现时滚到眼前
onMounted(() => reveal(box.value));
</script>

<template>
  <div ref="box" class="wxb-problem" role="alert" data-test="problem">
    <ElIcon class="wxb-problem__icon"><CircleCloseFilled /></ElIcon>
    <div class="wxb-problem__main">
      <p class="wxb-problem__title">{{ problem.message }}</p>
      <p v-if="problem.action" class="wxb-problem__line">
        <b>怎么改：</b>
        {{ problem.action }}
      </p>
      <CopyRow v-if="problem.ip" :text="problem.ip" />
      <p v-if="!problem.action.includes(`「${retry}」`)" class="wxb-problem__line">
        <b>改完以后：</b>
        点「{{ retry }}」。
      </p>
    </div>
  </div>
</template>
