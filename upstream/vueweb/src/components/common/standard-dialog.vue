<script setup lang="ts">
import { computed, useAttrs } from 'vue';
import { Close, CopyDocument, FullScreen } from '@element-plus/icons-vue';

defineOptions({
  name: 'StandardDialog',
  inheritAttrs: false,
});

type FooterAlign = 'left' | 'center' | 'right' | 'space-between';

const props = withDefaults(
  defineProps<{
    title?: string;
    width?: string | number;
    showFullscreen?: boolean;
    showClose?: boolean;
    appendToBody?: boolean;
    destroyOnClose?: boolean;
    resetFullscreenOnClose?: boolean;
    footerAlign?: FooterAlign;
  }>(),
  {
    title: '',
    width: '560px',
    showFullscreen: true,
    showClose: true,
    appendToBody: true,
    destroyOnClose: true,
    resetFullscreenOnClose: true,
    footerAlign: 'right',
  },
);

const visible = defineModel<boolean>({ required: true });
const fullscreen = defineModel<boolean>('fullscreen', { default: false });
const attrs = useAttrs();

const footerJustifyContent = computed(() => {
  const alignMap: Record<FooterAlign, string> = {
    left: 'flex-start',
    center: 'center',
    right: 'flex-end',
    'space-between': 'space-between',
  };

  return alignMap[props.footerAlign];
});

function closeDialog() {
  visible.value = false;
}

function toggleFullscreen() {
  fullscreen.value = !fullscreen.value;
}

function handleClosed() {
  if (props.resetFullscreenOnClose) {
    fullscreen.value = false;
  }
}
</script>

<template>
  <ElDialog
    v-model="visible"
    v-bind="attrs"
    :width="width"
    :fullscreen="fullscreen"
    :show-close="false"
    :append-to-body="appendToBody"
    :destroy-on-close="destroyOnClose"
    class="standard-dialog"
    :class="[attrs.class]"
    :style="{ '--standard-dialog-footer-justify': footerJustifyContent }"
    @closed="handleClosed"
  >
    <template #header>
      <div class="standard-dialog__header">
        <span class="standard-dialog__title">
          <slot
            name="title"
            :close="closeDialog"
            :fullscreen="fullscreen"
            :toggle-fullscreen="toggleFullscreen"
          >
            {{ title }}
          </slot>
        </span>
        <div class="standard-dialog__actions">
          <slot
            name="header-extra"
            :close="closeDialog"
            :fullscreen="fullscreen"
            :toggle-fullscreen="toggleFullscreen"
          />
          <ElButton
            v-if="showFullscreen"
            class="standard-dialog__icon-btn"
            :icon="fullscreen ? CopyDocument : FullScreen"
            :aria-label="fullscreen ? '还原' : '全屏'"
            @click="toggleFullscreen"
          />
          <ElButton
            v-if="showClose"
            class="standard-dialog__icon-btn standard-dialog__icon-btn--close"
            :icon="Close"
            aria-label="关闭"
            @click="closeDialog"
          />
        </div>
      </div>
    </template>

    <slot :close="closeDialog" :fullscreen="fullscreen" :toggle-fullscreen="toggleFullscreen" />

    <template v-if="$slots.footer" #footer>
      <div class="standard-dialog__footer">
        <slot
          name="footer"
          :close="closeDialog"
          :fullscreen="fullscreen"
          :toggle-fullscreen="toggleFullscreen"
        />
      </div>
    </template>
  </ElDialog>
</template>

<style scoped lang="scss">
.standard-dialog__header {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 16px;
  min-height: 32px;
}

.standard-dialog__title {
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  font-size: 16px;
  font-weight: 600;
  color: #1f2937;
}

.standard-dialog__actions {
  display: inline-flex;
  flex-shrink: 0;
  align-items: center;
  gap: 4px;
}

.standard-dialog__icon-btn {
  width: 30px;
  height: 30px;
  padding: 0;
  border: 1px solid transparent;
  border-radius: 8px;
  background: transparent;
  color: #64748b;
  box-shadow: none;
  transition:
    color 0.16s ease,
    background-color 0.16s ease,
    border-color 0.16s ease,
    box-shadow 0.16s ease;
}

.standard-dialog__icon-btn:hover,
.standard-dialog__icon-btn:focus {
  border-color: #bfdbfe;
  background: #eff6ff;
  color: var(--el-color-primary);
  box-shadow: 0 4px 12px rgb(37 99 235 / 12%);
}

.standard-dialog__icon-btn:active {
  background: #dbeafe;
  box-shadow: inset 0 1px 2px rgb(15 23 42 / 10%);
}

.standard-dialog__icon-btn--close:hover,
.standard-dialog__icon-btn--close:focus {
  border-color: #fecaca;
  background: #fef2f2;
  color: #dc2626;
  box-shadow: 0 4px 12px rgb(220 38 38 / 12%);
}

:deep(.standard-dialog__icon-btn .el-icon) {
  font-size: 16px;
}

.standard-dialog__footer {
  display: flex;
  justify-content: var(--standard-dialog-footer-justify, flex-end);
  gap: 8px;
}

:deep(.standard-dialog.el-dialog) {
  border-radius: 14px;
  overflow: hidden;
  box-shadow: 0 20px 52px rgb(15 23 42 / 16%);
}

:deep(.standard-dialog.el-dialog .el-dialog__header) {
  margin-right: 0;
  padding: 16px 20px;
  border-bottom: 1px solid #e6eaf0;
}

:deep(.standard-dialog.el-dialog .el-dialog__body) {
  padding: 20px;
}

:deep(.standard-dialog.el-dialog .el-dialog__footer) {
  padding: 12px 20px;
  border-top: 1px solid #e6eaf0;
}

:deep(.standard-dialog.el-dialog.is-fullscreen) {
  display: flex;
  flex-direction: column;
  height: 100vh !important;
  max-height: none;
  margin: 0 !important;
  overflow: hidden;
  border-radius: 0;
}

:deep(.standard-dialog.el-dialog.is-fullscreen .el-dialog__header) {
  flex: 0 0 auto;
}

:deep(.standard-dialog.el-dialog.is-fullscreen .el-dialog__body) {
  display: flex;
  flex: 1 1 auto;
  flex-direction: column;
  min-height: 0;
  overflow: hidden;
}

:deep(.standard-dialog.el-dialog.is-fullscreen .el-dialog__footer) {
  flex: 0 0 auto;
}
</style>
