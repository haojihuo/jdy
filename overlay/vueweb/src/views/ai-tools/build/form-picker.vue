<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { ElButton, ElOption, ElSelect } from 'element-plus';
import { type FormDesignerDataSourceItem, getFormDesignerDataSources } from '@/service/api/form-designer';
import { type SystemAppDto, extractSystemAppErrorMessage, fetchDesignableSystemApps } from '@/service/api/system-app';
import type { ExtTarget } from '@/service/api/ext-build';
import { loadTarget } from './target';

/** 选一张自己有权改的表单：先选系统，再选表 */
defineOptions({ name: 'ExtFormPicker' });

defineProps<{ disabled?: boolean }>();
const emit = defineEmits<{ (e: 'pick', target: ExtTarget | null): void }>();

const systems = ref<SystemAppDto[]>([]);
const forms = ref<FormDesignerDataSourceItem[]>([]);
const systemId = ref<number | undefined>();
const columnId = ref<number | undefined>();
const loading = ref<'systems' | 'forms' | 'fields' | null>('systems');
const errorText = ref('');

const noSystem = computed(() => !loading.value && !errorText.value && !systems.value.length);
const noForm = computed(() => Boolean(systemId.value) && !loading.value && !errorText.value && !forms.value.length);

/** 只认最后一次选的，前一次回来晚了不管 */
let seq = 0;

async function guard(kind: 'systems' | 'forms' | 'fields', job: (fresh: () => boolean) => Promise<void>) {
  seq += 1;
  const mine = seq;
  loading.value = kind;
  errorText.value = '';
  try {
    await job(() => mine === seq);
  } catch (error) {
    if (mine === seq) errorText.value = extractSystemAppErrorMessage(error) || '没加载出来，请重试';
  } finally {
    if (mine === seq) loading.value = null;
  }
}

function loadSystems() {
  return guard('systems', async (fresh) => {
    const list = await fetchDesignableSystemApps();
    if (fresh()) systems.value = list;
    if (fresh() && list.length === 1) {
      systemId.value = list[0].id;
      await loadForms();
    }
  });
}

function loadForms() {
  columnId.value = undefined;
  forms.value = [];
  emit('pick', null);
  const id = systemId.value;
  if (!id) return Promise.resolve();
  return guard('forms', async (fresh) => {
    const res = await getFormDesignerDataSources({ system_id: id });
    if (fresh()) forms.value = res.items ?? [];
  });
}

function pickForm() {
  const form = forms.value.find((f) => f.column_id === columnId.value);
  emit('pick', null);
  if (!form || !systemId.value) return;
  guard('fields', async (fresh) => {
    const target = await loadTarget(form.system_id || (systemId.value as number), form.column_id, form.name);
    if (fresh()) emit('pick', target);
  });
}

function retry() {
  if (!systems.value.length) loadSystems();
  else if (columnId.value) pickForm();
  else loadForms();
}

onMounted(loadSystems);
</script>

<template>
  <div class="fp">
    <div class="fp-row">
      <ElSelect v-model="systemId" :loading="loading === 'systems'" :disabled="disabled || noSystem" filterable placeholder="选系统" aria-label="选系统" class="fp-select" @change="loadForms">
        <ElOption v-for="s in systems" :key="s.id" :label="s.name" :value="s.id" />
      </ElSelect>
      <ElSelect v-model="columnId" :loading="loading === 'forms'" :disabled="disabled || !systemId || noForm" filterable placeholder="选表单" aria-label="选表单" class="fp-select" @change="pickForm">
        <ElOption v-for="f in forms" :key="f.column_id" :label="f.has_definition ? f.name : `${f.name}（还没设计）`" :value="f.column_id" :disabled="!f.has_definition" />
      </ElSelect>
    </div>
    <p v-if="errorText" class="fp-tip is-error" role="alert">
      {{ errorText }}
      <ElButton link type="primary" @click="retry">重试</ElButton>
    </p>
    <p v-else-if="loading === 'fields'" class="fp-tip">正在看这张表有哪几项…</p>
    <p v-else-if="noSystem" class="fp-tip">您没有可以改的系统。可以先不挂，发布以后请管理员来挂。</p>
    <p v-else-if="noForm" class="fp-tip">这个系统里还没有表单，请换一个系统。</p>
  </div>
</template>

<style scoped lang="scss">
.fp-row {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
}

.fp-select {
  flex: 1 1 140px;
  min-width: 0;
}

.fp-tip {
  margin: 6px 0 0;
  font-size: 12px;
  color: var(--at-muted, #566072);

  &.is-error {
    color: #b42318;
  }
}
</style>
