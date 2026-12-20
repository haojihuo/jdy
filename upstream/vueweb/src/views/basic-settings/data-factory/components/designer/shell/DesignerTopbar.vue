<script setup lang="ts">
import { nextTick, useTemplateRef, watch } from 'vue';

const props = defineProps<{
  flowName: string;
  titleEditing: boolean;
  titleRemoteHint: string;
  flowPublishStatus: number;
  flowPublishVersion: number;
  flowPublishedAtIso: string | null;
  saveLoading: boolean;
  publishLoading: boolean;
  flowDetailLoading: boolean;
  persistDisabled?: boolean;
}>();

const titleDraft = defineModel<string>('titleDraft', { required: true });

defineEmits<{
  back: [];
  autoLayout: [];
  validate: [];
  save: [];
  publish: [];
  startEditTitle: [];
  titleBlur: [];
  titleKeydown: [ev: KeyboardEvent];
}>();

const flowTitleInput = useTemplateRef<HTMLInputElement>('flowTitleInput');

watch(
  () => props.titleEditing,
  (editing) => {
    if (!editing) return;
    nextTick(() => {
      flowTitleInput.value?.focus();
      flowTitleInput.value?.select();
    });
  },
);
</script>

<template>
  <header class="designer__topbar">
    <div class="designer__topbar-start">
      <button
        type="button"
        class="designer__back"
        aria-label="返回工作流列表"
        title="返回列表"
        @click="$emit('back')"
      >
        <svg class="designer__back-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false">
          <path fill="currentColor" d="M15.41 7.41 14 6l-6 6 6 6 1.41-1.41L10.83 12z" />
        </svg>
      </button>
      <div class="designer__title-block">
        <p class="designer__meta">数据工厂 · 编排画布</p>
        <div class="designer__trail" role="group" aria-label="数据流标题">
          <h1 class="designer__trail-heading">
            <span class="designer__trail-root">数据准备</span>
            <span class="designer__trail-sep" aria-hidden="true">›</span>
            <template v-if="!titleEditing">
              <span
                class="designer__trail-current"
                title="点击修改标题"
                @click="$emit('startEditTitle')"
              >
                {{ flowName }}
              </span>
              <span
                v-if="flowPublishStatus === 1"
                class="designer__publish-badge"
                :title="flowPublishedAtIso ? `最近发布：${flowPublishedAtIso}` : '已发布'"
              >
                已发布 v{{ flowPublishVersion }}
              </span>
              <button
                type="button"
                class="designer__trail-pencil"
                title="编辑标题"
                aria-label="编辑数据流标题"
                @click.stop="$emit('startEditTitle')"
              >
                <svg
                  class="designer__trail-pencil-icon"
                  viewBox="0 0 24 24"
                  aria-hidden="true"
                  focusable="false"
                >
                  <path
                    fill="currentColor"
                    d="M3 17.25V21h3.75L17.81 9.94l-3.75-3.75L3 17.25zM20.71 7.04a1.003 1.003 0 0 0 0-1.41l-2.34-2.34a1.003 1.003 0 0 0-1.41 0l-1.83 1.83 3.75 3.75 1.83-1.83z"
                  />
                </svg>
              </button>
            </template>
            <input
              v-else
              id="flow-title-input"
              ref="flowTitleInput"
              v-model="titleDraft"
              class="designer__trail-input"
              type="text"
              maxlength="128"
              autocomplete="off"
              aria-label="编辑数据流标题，失焦后保存"
              @blur="$emit('titleBlur')"
              @keydown="$emit('titleKeydown', $event)"
            />
          </h1>
          <p v-if="titleRemoteHint" class="designer__trail-hint">{{ titleRemoteHint }}</p>
        </div>
      </div>
    </div>
    <div class="designer__toolbar">
      <button type="button" class="btn btn--ghost btn--sm" @click="$emit('autoLayout')">
        自动排版
      </button>
      <button type="button" class="btn btn--ghost btn--sm" @click="$emit('validate')">
        流程校验
      </button>
      <button
        type="button"
        class="btn btn--secondary btn--sm"
        :disabled="saveLoading || persistDisabled"
        @click="$emit('save')"
      >
        {{ saveLoading ? '保存中…' : '保存' }}
      </button>
      <button
        type="button"
        class="btn btn--primary btn--sm"
        :disabled="publishLoading || saveLoading || flowDetailLoading || persistDisabled"
        @click="$emit('publish')"
      >
        {{ publishLoading ? '发布中…' : '发布' }}
      </button>
    </div>
  </header>
</template>

<style scoped src="../../../styles/flow-designer.css"></style>
