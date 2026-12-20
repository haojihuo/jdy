<script setup lang="ts">
import { cubeAi } from './controller';

/** 系统还是空的时候，右边这块就是两条路：让 AI 搭，或者自己搭 */
defineOptions({ name: 'CubeAiEmptyStart' });
</script>

<template>
  <div class="cai-empty" :class="{ 'is-aside': cubeAi.state.mode === 'window' }">
    <h2>这个系统还是空的</h2>
    <p>想怎么开始都行，两种方式随时可以换着来。</p>
    <button type="button" class="cai-btn is-ai" @click="cubeAi.openWindow()">让 AI 搭给我看</button>
    <button type="button" class="cai-btn" @click="cubeAi.openAddMenu()">我自己搭</button>
  </div>
</template>
