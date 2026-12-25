<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { ElButton, ElCheckbox, ElDialog } from 'element-plus';
import type { LibrarySetDto } from '@/service/api/website';
import LibraryPanel from './library-panel.vue';
import { type SetOptions, setHint } from './library-view';

/** 「选一套轮播」：先点中一套，看清会怎么换，再确定。 */
defineOptions({ name: 'WebsiteLibrarySetDialog' });

const visible = defineModel<boolean>({ default: false });
const props = defineProps<{ slides: number; single: boolean }>();
const emit = defineEmits<{ apply: [set: LibrarySetDto, opt: SetOptions] }>();

const picked = ref<LibrarySetDto | null>(null);
const fill = ref(true);
const align = ref(true);
watch(visible, (v) => {
  if (v) picked.value = null;
});
const hint = computed(() => (picked.value ? setHint(props.slides, picked.value.items.length, fill.value) : '点一套看看会怎么换。标题、副标题、按钮都不会动。'));
</script>

<template>
  <ElDialog v-model="visible" title="选一套轮播" width="960px" append-to-body>
    <LibraryPanel v-if="visible" mode="set" :selected="picked?.id" @pick-set="picked = $event" />
    <template #footer>
      <div class="wset">
        <div class="wset__info">
          <p><template v-if="picked">已选「{{ picked.name }}」。</template>{{ hint }}<template v-if="picked && props.single"> 样式会从「单图」改为「轮播」。</template></p>
          <div v-if="picked">
            <ElCheckbox v-if="props.slides < picked.items.length" v-model="fill" size="small">张数不够时补成一整套</ElCheckbox>
            <ElCheckbox v-model="align" size="small">文字位置按这套图的建议（{{ picked.items[0]?.align === 'center' ? '居中' : '居左' }}）</ElCheckbox>
          </div>
        </div>
        <ElButton @click="visible = false">取消</ElButton>
        <ElButton type="primary" :disabled="!picked" @click="picked && emit('apply', picked, { fill, align })">换上这一套</ElButton>
      </div>
    </template>
  </ElDialog>
</template>

<style scoped lang="scss">
.wset {
  display: flex;
  align-items: center;
  gap: 10px;
}
.wset__info {
  flex: 1;
  text-align: left;
  font-size: 13px;
  color: var(--el-text-color-regular);
  p {
    margin: 0;
  }
}
</style>
