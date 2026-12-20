<script setup lang="ts">
import { computed } from 'vue';
import { ElInput, ElOption, ElSelect } from 'element-plus';
import type { PageTreeNode } from '../website-view';

/**
 * 企业官网 S3：链接参数（format = uri | url、x-widget = link）。
 * 两种：本站页面（存 page:<key>）或外部地址（只允许 http(s)，服务端 H7 再校验）。
 */
defineOptions({ name: 'WebsiteLinkInput' });

const model = defineModel<string>({ default: '' });
const props = defineProps<{ pages: PageTreeNode[]; placeholder?: string }>();

const mode = computed<'page' | 'url'>({
  get: () => (model.value && !model.value.startsWith('page:') ? 'url' : 'page'),
  set: (v) => {
    model.value = v === 'page' ? '' : 'https://';
  },
});

const pageKey = computed<string>({
  get: () => (model.value.startsWith('page:') ? model.value.slice(5) : ''),
  set: (v) => {
    model.value = v ? `page:${v}` : '';
  },
});
</script>

<template>
  <div class="wlink">
    <ElSelect v-model="mode" class="wlink__mode" size="default">
      <ElOption value="page" label="本站页面" />
      <ElOption value="url" label="外部链接" />
    </ElSelect>
    <ElSelect v-if="mode === 'page'" v-model="pageKey" class="flex-1" clearable placeholder="选择页面">
      <ElOption v-for="p in props.pages" :key="p.key" :value="p.key" :label="`${p.depth ? '　' : ''}${p.title}`" />
    </ElSelect>
    <ElInput v-else v-model="model" class="flex-1" :placeholder="props.placeholder || 'https://'" maxlength="500" />
  </div>
</template>

<style scoped lang="scss">
.wlink {
  display: flex;
  gap: 6px;
  width: 100%;
}
.wlink__mode {
  width: 104px;
  flex-shrink: 0;
}
</style>
