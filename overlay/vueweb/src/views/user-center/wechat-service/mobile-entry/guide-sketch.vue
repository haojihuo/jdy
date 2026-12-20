<script setup lang="ts">
/** 示意图：用方框画「左边点哪里、右边点哪里」，圆圈数字和左侧步骤的数字对应。不是微信的真实页面 */
defineOptions({ name: 'BindGuideSketch' });

interface SketchNav {
  text: string;
  /** 对应第几步；不填就是普通菜单 */
  no?: number;
}

interface SketchRow {
  label: string;
  value?: string;
  button?: string;
  no?: number;
}

defineProps<{
  nav: SketchNav[];
  title: string;
  rows: SketchRow[];
  /** 右侧画成弹窗 */
  popup?: boolean;
}>();
</script>

<template>
  <figure class="wxb-sketch" aria-hidden="true">
    <div class="wxb-sketch__window">
      <div class="wxb-sketch__bar"><i></i><i></i><i></i></div>
      <div class="wxb-sketch__body">
        <ul class="wxb-sketch__nav">
          <li v-for="item in nav" :key="item.text" :class="{ 'is-hot': item.no }">
            <span>{{ item.text }}</span>
            <em v-if="item.no">{{ item.no }}</em>
          </li>
        </ul>
        <div class="wxb-sketch__page" :class="{ 'is-popup': popup }">
          <p class="wxb-sketch__title">{{ title }}</p>
          <div
            v-for="row in rows"
            :key="row.label"
            class="wxb-sketch__row"
            :class="{ 'is-hot': row.no }"
          >
            <span class="wxb-sketch__label">{{ row.label }}</span>
            <span v-if="row.value" class="wxb-sketch__value">{{ row.value }}</span>
            <b v-if="row.button">{{ row.button }}</b>
            <em v-if="row.no">{{ row.no }}</em>
          </div>
        </div>
      </div>
    </div>
    <figcaption>示意图，数字对应左边的步骤。微信后台的样子可能略有不同。</figcaption>
  </figure>
</template>
