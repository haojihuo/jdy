<script setup lang="ts">
/** 四步进度条（手机上只显示当前这一步的名字） */
defineOptions({ name: 'SiteDomainStepBar' });
const props = defineProps<{ step: number; done?: boolean; failed?: boolean }>();
const NAMES = ['填域名', '证明是你的', '指到官网', '完成'];
</script>

<template>
  <ol class="sb" :aria-label="`第 ${props.step} 步，共 4 步`">
    <li v-for="(n, i) in NAMES" :key="n" :class="{ ok: props.done || i + 1 < props.step, now: !props.done && i + 1 === props.step, bad: props.failed && i + 1 === props.step }">
      <i>{{ props.done || i + 1 < props.step ? '✓' : i + 1 }}</i><span>{{ n }}</span>
    </li>
  </ol>
</template>

<style scoped lang="scss">
.sb {
  display: flex;
  max-width: 640px;
  margin: 14px 0 4px;
  li {
    position: relative;
    display: flex;
    flex: 1;
    flex-direction: column;
    gap: 6px;
    align-items: center;
    font-size: 12px;
    color: var(--el-text-color-secondary);
    text-align: center;
  }
  li + li::before {
    position: absolute;
    top: 12px;
    right: calc(50% + 16px);
    left: calc(-50% + 16px);
    height: 2px;
    content: '';
    background: var(--el-border-color);
  }
  i {
    width: 26px;
    height: 26px;
    font-style: normal;
    line-height: 24px;
    border: 1px solid var(--el-border-color);
    border-radius: 50%;
  }
  .ok i {
    color: var(--el-color-primary);
    border-color: var(--el-color-primary);
  }
  .ok + li::before {
    background: var(--el-color-primary);
  }
  .now {
    font-weight: 600;
    color: var(--el-text-color-primary);
    i {
      color: #fff;
      background: var(--el-color-primary);
      border-color: var(--el-color-primary);
    }
  }
  .bad i {
    background: var(--el-color-danger);
    border-color: var(--el-color-danger);
  }
}
</style>
