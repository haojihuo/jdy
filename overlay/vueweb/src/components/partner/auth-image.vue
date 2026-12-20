<script setup lang="ts">
import { ref, watch } from 'vue';
import { ElImage } from 'element-plus';
import { authFileUrl } from './auth-file';

/**
 * 需要登录才能读的图片（伙伴 Logo、资质证书、案例图、会话图片）：带 token 取成 blob 再显示（F3 修复 E08 P1-2）。
 * 普通 https / 站内公开地址原样显示。preview=true 时用 ElImage 支持点开大图（预览列表同样先换成 blob）。
 */
defineOptions({ name: 'PartnerAuthImage' });

const props = withDefaults(
  defineProps<{ src?: string | null; alt?: string; preview?: boolean; previewList?: (string | null | undefined)[]; fit?: 'fill' | 'contain' | 'cover' | 'none' | 'scale-down' }>(),
  { src: '', alt: '', preview: false, previewList: () => [], fit: 'cover' },
);

const url = ref('');
const list = ref<string[]>([]);
const failed = ref(false);

watch(
  () => [props.src, props.preview ? props.previewList.join('\n') : ''] as const,
  async ([src]) => {
    failed.value = false;
    const u = await authFileUrl(src || '');
    if (src !== props.src) return;
    url.value = u;
    failed.value = !u && Boolean(src);
    if (props.preview) {
      const all = await Promise.all((props.previewList.length ? props.previewList : [src]).map((x) => authFileUrl(x || '')));
      list.value = all.filter(Boolean);
    }
  },
  { immediate: true },
);
</script>

<template>
  <ElImage v-if="preview && url" :src="url" :preview-src-list="list" :initial-index="Math.max(0, list.indexOf(url))" :fit="fit" :alt="alt" preview-teleported v-bind="$attrs" />
  <img v-else-if="url" :src="url" :alt="alt" v-bind="$attrs" />
  <span v-else-if="failed" class="pai-broken" v-bind="$attrs" title="图片无法查看（可能没有权限或已删除）">无法查看</span>
</template>

<style scoped>
.pai-broken {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  font-size: 12px;
  color: var(--el-text-color-placeholder);
  background: var(--el-fill-color-light);
}
</style>
