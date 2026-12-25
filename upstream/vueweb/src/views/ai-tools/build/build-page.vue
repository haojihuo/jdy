<script setup lang="ts">
import { computed, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { ElButton } from 'element-plus';
import { ArrowLeft } from '@element-plus/icons-vue';
import { extName } from '@/utils/ext-name';
import Workbench from './workbench.vue';
import { useBuildSession } from './use-build-session';
import '../shared/ui.scss';

/**
 * 说话生成扩展（整页）。就在 /ai-tools 上带 ?build=：new 是新的，数字是接着做那个对话。
 * 所以刷新、收藏、关掉再打开都回到同一个对话。
 */
defineOptions({ name: 'ExtBuildPage' });

const emit = defineEmits<{ (e: 'back'): void; (e: 'edit', toolId: number): void }>();
const route = useRoute();
const router = useRouter();

const flow = useBuildSession({
  onCreated: (s) => {
    router.replace({ path: route.path, query: { build: String(s.id) } });
  },
});

const buildId = computed(() => String(route.query.build ?? ''));
const query = (key: string) => (typeof route.query[key] === 'string' ? (route.query[key] as string) : '');

watch(
  buildId,
  (id) => {
    if (id === 'new') flow.reset();
    else if (Number(id) > 0 && flow.session.value?.id !== Number(id)) flow.open(Number(id));
  },
  { immediate: true },
);

defineExpose({ refresh: flow.refresh });
</script>

<template>
  <div class="ai-tools bp">
    <header class="bp-head">
      <ElButton text :icon="ArrowLeft" class="bp-back" aria-label="回到列表" @click="emit('back')" />
      <h1>{{ flow.session.value?.title || `新建${extName.item}` }}</h1>
      <span>用对话做，不用懂技术</span>
    </header>
    <Workbench
      :key="buildId === 'new' ? 'new' : 'one'"
      :flow="flow"
      origin="center"
      :template-key="query('template') || null"
      :initial-text="query('text')"
      @back="emit('back')"
      @reload="flow.open(Number(buildId))"
      @edit="(id) => emit('edit', id)"
    />
  </div>
</template>

<style scoped lang="scss">
.bp {
  display: flex;
  flex-direction: column;
  gap: 12px;
  min-height: 100%;
  padding: 16px 24px 24px;
}

.bp-head {
  display: flex;
  flex-wrap: wrap;
  gap: 4px 12px;
  align-items: baseline;

  h1 {
    margin: 0;
    font-size: 20px;
    font-weight: 600;
    color: var(--at-ink);
  }

  span {
    font-size: 13px;
    color: var(--at-muted);
  }
}

.bp-back.el-button {
  align-self: center;
  width: 32px;
  padding: 0;
}

@media (max-width: 600px) {
  .bp {
    padding: 12px;
  }
}
</style>
