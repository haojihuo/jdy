<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { ElAlert } from 'element-plus';
import type { PreviewResult } from '@/service/api/website';

/**
 * 企业官网 S3：编辑器 / 风格 / 版本预览共用的预览框。
 *  - 服务端给 url（S1：/site-preview/<token>/…，响应头 CSP: sandbox allow-scripts）：iframe src，
 *    iframe 再加 sandbox="allow-scripts"（不同源 = 拿不到平台 cookie / localStorage；不能弹窗、不能顶层跳转）；
 *    区块的轮播等脚本能跑，站内链接在预览里能点（相对地址，仍在预览令牌路径下）。
 *  - 只给 html（mock 兜底）：iframe srcdoc + sandbox=""（一律不跑脚本），再注入样式让链接 / 表单不可点。
 *  - 电脑：按 1280 宽渲染再整体缩放到容器宽；手机：390 宽，外面一圈手机壳。
 */
defineOptions({ name: 'WebsitePreviewFrame' });

const props = withDefaults(
  defineProps<{ result: PreviewResult | null; device?: 'pc' | 'mobile'; loading?: boolean; error?: string }>(),
  { device: 'pc', loading: false, error: '' },
);

const PC_WIDTH = 1280;
const MOBILE_WIDTH = 390;
const MOBILE_HEIGHT = 780;

const box = ref<HTMLElement | null>(null);
const boxWidth = ref(0);
const boxHeight = ref(0);
let ro: ResizeObserver | null = null;

onMounted(() => {
  if (!box.value) return;
  const measure = () => {
    boxWidth.value = box.value?.clientWidth ?? 0;
    boxHeight.value = box.value?.clientHeight ?? 0;
  };
  measure();
  ro = new ResizeObserver(measure);
  ro.observe(box.value);
});
onBeforeUnmount(() => ro?.disconnect());

const NO_CLICK = '<style data-jdy2-preview>a,button,input,select,textarea,form,label{pointer-events:none!important}</style>';

const srcdoc = computed(() => {
  const html = props.result?.html;
  if (!html || props.result?.url) return undefined;
  if (/<head[^>]*>/i.test(html)) return html.replace(/<head([^>]*)>/i, `<head$1>${NO_CLICK}`);
  return NO_CLICK + html;
});

const src = computed(() => props.result?.url || undefined);

const scale = computed(() => {
  if (props.device !== 'pc' || boxWidth.value <= 0) return 1;
  return Math.min(1, (boxWidth.value - 32) / PC_WIDTH);
});

const frameStyle = computed(() => {
  if (props.device === 'mobile') {
    return { width: `${MOBILE_WIDTH}px`, height: `${MOBILE_HEIGHT}px` };
  }
  const h = Math.max(400, (boxHeight.value - 32) / scale.value);
  return {
    width: `${PC_WIDTH}px`,
    height: `${h}px`,
    transform: `scale(${scale.value})`,
    transformOrigin: 'top left',
  };
});

const wrapStyle = computed(() => {
  if (props.device === 'mobile') return {};
  const h = Math.max(400, boxHeight.value - 32);
  return { width: `${PC_WIDTH * scale.value}px`, height: `${h}px` };
});
</script>

<template>
  <div ref="box" class="pv-box">
    <ElAlert v-if="props.error" class="pv-error" type="error" :title="props.error" :closable="false" show-icon />
    <div v-if="props.loading" class="pv-loading">预览生成中…</div>
    <div v-if="props.device === 'mobile'" class="pv-phone">
      <iframe
        v-if="src || srcdoc"
        class="pv-frame"
        title="官网预览（手机）"
        :sandbox="src ? 'allow-scripts' : ''"
        referrerpolicy="no-referrer"
        :src="src"
        :srcdoc="srcdoc"
        :style="frameStyle"
      />
    </div>
    <div v-else class="pv-pc" :style="wrapStyle">
      <iframe
        v-if="src || srcdoc"
        class="pv-frame"
        title="官网预览（电脑）"
        :sandbox="src ? 'allow-scripts' : ''"
        referrerpolicy="no-referrer"
        :src="src"
        :srcdoc="srcdoc"
        :style="frameStyle"
      />
    </div>
    <div v-if="!props.loading && !src && !srcdoc && !props.error" class="pv-empty">暂无预览</div>
  </div>
</template>

<style scoped lang="scss">
.pv-box {
  position: relative;
  flex: 1;
  min-height: 0;
  overflow: auto;
  padding: 16px;
  background: #eceef2;
  display: flex;
  justify-content: center;
  align-items: flex-start;
}
.pv-pc {
  position: relative;
  overflow: hidden;
  background: #fff;
  box-shadow: 0 2px 14px rgba(0, 0, 0, 0.12);
  flex-shrink: 0;
}
.pv-phone {
  flex-shrink: 0;
  padding: 14px 10px;
  border-radius: 36px;
  background: #1f2329;
  box-shadow: 0 6px 24px rgba(0, 0, 0, 0.2);
  .pv-frame {
    border-radius: 22px;
  }
}
.pv-frame {
  display: block;
  border: 0;
  background: #fff;
}
.pv-loading {
  position: absolute;
  top: 24px;
  left: 50%;
  transform: translateX(-50%);
  z-index: 2;
  padding: 4px 14px;
  border-radius: 14px;
  font-size: 12px;
  color: #fff;
  background: rgba(31, 35, 41, 0.7);
}
.pv-empty {
  margin-top: 80px;
  color: var(--el-text-color-secondary);
}
.pv-error {
  position: absolute;
  top: 12px;
  left: 16px;
  right: 16px;
  z-index: 3;
  width: auto;
}
</style>
