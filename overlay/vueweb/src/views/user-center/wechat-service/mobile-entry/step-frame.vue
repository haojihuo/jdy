<script setup lang="ts">
/** 每一屏的固定版式：标题、一句话说明、要做的事、示意图、按钮 */
defineOptions({ name: 'BindStepFrame' });

defineProps<{
  title: string;
  lead?: string;
  /** 「第几小步」，没有小步就不传 */
  part?: string;
}>();
</script>

<template>
  <section class="wxb-frame">
    <div class="wxb-frame__main">
      <p v-if="part" class="wxb-frame__part">{{ part }}</p>
      <h3 class="wxb-frame__title">{{ title }}</h3>
      <p v-if="lead" class="wxb-frame__lead">{{ lead }}</p>
      <slot />
      <div class="wxb-frame__footer"><slot name="footer" /></div>
    </div>
    <aside v-if="$slots.side" class="wxb-frame__side"><slot name="side" /></aside>
  </section>
</template>
