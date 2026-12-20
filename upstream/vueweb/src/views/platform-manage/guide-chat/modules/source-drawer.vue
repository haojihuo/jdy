<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import { ElAlert, ElDrawer } from 'element-plus';
import { type GuideEntryDetail, type GuideRef, fetchGuideEntry } from '@/service/api/ai-guide';
import { jdy2ErrorMessage } from '@/utils/jdy2-error-message';
import { LIBRARY_PATH } from '../../sys-guide/modules/guide-view';
import EntryView from '../../sys-guide/modules/entry-view.vue';

/** 点来源时在旁边看整条资料，不离开对话 */
const props = defineProps<{ source: GuideRef | null }>();
const emit = defineEmits<{ close: [] }>();

const router = useRouter();
const detail = ref<GuideEntryDetail | null>(null);
const error = ref('');
const loading = ref(false);
const libraryHref = computed(
  () => router.resolve({ path: LIBRARY_PATH, query: { key: props.source?.id ?? '' } }).href,
);

watch(
  () => props.source,
  async (source) => {
    if (!source) return;
    detail.value = null;
    error.value = '';
    loading.value = true;
    try {
      const d = await fetchGuideEntry(source.entry_id);
      if (props.source === source) detail.value = d;
    } catch (e) {
      if (props.source === source) error.value = jdy2ErrorMessage(e, '资料没有打开');
    } finally {
      if (props.source === source) loading.value = false;
    }
  },
);
</script>

<template>
  <ElDrawer
    :model-value="!!source"
    :title="source?.title"
    size="560px"
    append-to-body
    @close="emit('close')"
  >
    <div v-loading="loading" class="min-h-120px">
      <ElAlert v-if="error" type="error" :title="error" :closable="false" />
      <EntryView v-else-if="detail" :detail="detail" />
    </div>
    <template #footer>
      <a :href="libraryHref" target="_blank" rel="noopener" class="text-primary">
        在教程资料库中打开
      </a>
    </template>
  </ElDrawer>
</template>
