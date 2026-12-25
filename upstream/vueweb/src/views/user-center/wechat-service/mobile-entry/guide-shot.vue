<script setup lang="ts">
import { computed, nextTick, ref } from 'vue';
import { SHOT_WIDTH, type ShotName, shotOf } from './shots';

/** 步骤旁边的真实截图：点开看大图；加载失败时换成一句文字，不影响照着正文做 */
defineOptions({ name: 'BindGuideShot' });

const props = defineProps<{ name: ShotName }>();

const shot = computed(() => shotOf(props.name));
const failed = ref(!shot.value.src);
const open = ref(false);
const zoomed = ref(false);
const viewer = ref<HTMLDialogElement>();

async function show() {
  zoomed.value = false;
  open.value = true;
  await nextTick();
  viewer.value?.showModal();
}
</script>

<template>
  <figure class="wxb-shot" :data-test="`shot-${name}`">
    <p v-if="failed" class="wxb-shot__failed">图片没有显示出来，照着文字做就行。图上是：{{ shot.alt }}。</p>
    <button v-else type="button" class="wxb-shot__thumb" @click="show">
      <img
        :src="shot.src"
        :alt="shot.alt"
        :width="SHOT_WIDTH"
        :height="shot.height"
        loading="lazy"
        decoding="async"
        @error="failed = true"
      />
      <span>点开看大图</span>
    </button>

    <!-- 原生 dialog：Esc 关闭、焦点回到缩略图都由浏览器负责；关掉就销毁 -->
    <dialog
      v-if="open"
      ref="viewer"
      class="wxb-viewer"
      aria-label="大图"
      data-test="shot-viewer"
      @close="open = false"
      @click.self="viewer?.close()"
    >
      <div class="wxb-viewer__bar">
        <button type="button" class="wxb-viewer__zoom" @click="zoomed = !zoomed">
          {{ zoomed ? '缩小' : '再放大' }}
        </button>
        <button type="button" data-test="shot-close" @click="viewer?.close()">关闭</button>
      </div>
      <div class="wxb-viewer__body" :class="{ 'is-zoomed': zoomed }">
        <img
          :src="shot.src"
          :alt="shot.alt"
          :width="SHOT_WIDTH"
          :height="shot.height"
          @click="zoomed = !zoomed"
        />
      </div>
    </dialog>
  </figure>
</template>
