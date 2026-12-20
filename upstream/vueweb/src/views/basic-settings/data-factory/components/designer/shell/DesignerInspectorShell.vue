<script setup lang="ts">
defineProps<{
  height: number;
  selectedNodeType: string | undefined;
  hasSelectedNode: boolean;
  unionIncomingCount: number;
  unionOutgoingCount: number;
  nodeValidationErrors: string[];
}>();

const bottomTab = defineModel<'config' | 'fields'>('bottomTab', { required: true });
const nodeName = defineModel<string>('nodeName', { required: true });
const unionOutgoingWarnOpen = defineModel<boolean>('unionOutgoingWarnOpen', { required: true });
const nodeValidationFabOpen = defineModel<boolean>('nodeValidationFabOpen', { required: true });

defineEmits<{
  resizeStart: [ev: MouseEvent];
}>();
</script>

<template>
  <section class="inspector bottom-config-panel" :style="{ height: `${height}px` }">
    <div class="inspector__resize-handle" @mousedown="$emit('resizeStart', $event)">
      <span class="inspector__resize-grip" />
    </div>
    <div class="node-config-header">
      <div class="node-config-header__left">
        <div class="inspector__tabs" role="tablist">
          <button
            v-if="selectedNodeType !== 'input'"
            type="button"
            role="tab"
            :aria-selected="bottomTab === 'config'"
            class="inspector__tab"
            :class="{ 'inspector__tab--active': bottomTab === 'config' }"
            @click="bottomTab = 'config'"
          >
            节点配置
          </button>
          <button
            type="button"
            role="tab"
            :aria-selected="bottomTab === 'fields'"
            class="inspector__tab"
            :class="{ 'inspector__tab--active': bottomTab === 'fields' }"
            @click="bottomTab = 'fields'"
          >
            数据预览
          </button>
          <div class="inspector__tabs-spacer" aria-hidden="true" />
          <div
            v-if="selectedNodeType === 'union' && unionIncomingCount >= 2 && unionOutgoingCount < 1"
            class="inspector-tab-warn-fab"
          >
            <button
              type="button"
              class="inspector-err-fab__btn inspector-err-fab__btn--compact"
              :aria-expanded="unionOutgoingWarnOpen"
              aria-label="出线不足，点击查看说明"
              title="最少需要1条出线"
              @click="unionOutgoingWarnOpen = !unionOutgoingWarnOpen"
            >
              <span class="inspector-err-fab__glyph" aria-hidden="true">!</span>
            </button>
            <div
              v-show="unionOutgoingWarnOpen"
              class="inspector-err-fab__panel inspector-err-fab__panel--solo"
              role="region"
            >
              <p class="inspector-err-fab__solo">最少需要1条出线</p>
            </div>
          </div>
        </div>
      </div>
      <div v-if="hasSelectedNode" class="node-config-header__right">
        <div
          v-if="nodeValidationErrors.length > 0"
          class="inspector-err-fab inspector-err-fab--header"
        >
          <button
            type="button"
            class="inspector-err-fab__btn"
            :class="{ 'inspector-err-fab__btn--compact': nodeValidationErrors.length <= 1 }"
            :aria-expanded="nodeValidationFabOpen"
            aria-label="查看该节点校验错误"
            title="校验错误"
            @click="nodeValidationFabOpen = !nodeValidationFabOpen"
          >
            <span class="inspector-err-fab__glyph" aria-hidden="true">!</span>
            <span v-if="nodeValidationErrors.length > 1" class="inspector-err-fab__badge">
              {{ nodeValidationErrors.length }}
            </span>
          </button>
          <div
            v-show="nodeValidationFabOpen"
            class="inspector-err-fab__panel inspector-err-fab__panel--header"
            role="region"
            aria-label="错误详情"
          >
            <ul class="inspector-err-fab__list">
              <li
                v-for="(msg, idx) in nodeValidationErrors"
                :key="idx"
                class="inspector-err-fab__item"
              >
                <span class="inspector-err-fab__ico" aria-hidden="true">!</span>
                <span>{{ msg }}</span>
              </li>
            </ul>
          </div>
        </div>
        <span class="node-config-header__label">节点名称：</span>
        <input
          v-model="nodeName"
          class="node-config-header__name-input"
          type="text"
          maxlength="128"
          autocomplete="off"
          placeholder="请输入节点名称"
        />
      </div>
    </div>
    <div class="inspector__body">
      <slot />
    </div>
  </section>
</template>

<style scoped src="../../../styles/flow-designer.css"></style>
