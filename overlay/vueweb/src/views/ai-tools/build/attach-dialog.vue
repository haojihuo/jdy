<script setup lang="ts">
import { computed, ref, shallowRef, watch } from 'vue';
import { ElButton, ElDialog, ElMessage, ElOption, ElRadio, ElRadioGroup, ElSelect, ElSkeleton } from 'element-plus';
import axios from 'axios';
import { type AiTool, fetchAiTool, toolErrorMessage } from '@/service/api/ai-tools';
import { saveFormDefinition } from '@/service/api/form-designer';
import type { ExtCardOutput, ExtTarget } from '@/service/api/ext-build';
import { extName } from '@/utils/ext-name';
import { extractDesignerApiErrorMessage } from '@/views/form-designer/services/designer-api';
import FormPicker from './form-picker.vue';
import { type AttachPlan, NEW, SKIP, applyPlan, boundField, hostRow, makePlan, outputRows, planProblem } from './attach-plan';
import { type LoadedForm, loadForm } from './target';
import '../shared/ui.scss';

/**
 * 把发布好的扩展挂到表单上。先说清楚会多哪几项、哪几项会自动填，点确认才改。
 * 保存走设计器的保存接口：改之前再读一遍最新的，别人刚改过就重新算、请人再看一遍，不会盖掉别人的修改。
 */
defineOptions({ name: 'ExtAttachDialog' });

const props = defineProps<{
  visible: boolean;
  toolId: number | null;
  target: Pick<ExtTarget, 'system_id' | 'column_id' | 'form_name'> | null;
  /** 说明卡里写好的「填到哪一项」 */
  hints: ExtCardOutput[];
}>();
const emit = defineEmits<{
  (e: 'update:visible', v: boolean): void;
  (e: 'attached', v: { system_id: number; column_id: number; field_id: string; form_name: string }): void;
}>();

type Target = Pick<ExtTarget, 'system_id' | 'column_id' | 'form_name'>;
const chosen = shallowRef<Target | null>(null);
const tool = shallowRef<AiTool | null>(null);
const form = shallowRef<LoadedForm | null>(null);
const plan = ref<AttachPlan | null>(null);
const loading = ref(false);
const saving = ref(false);
const errorText = ref('');
const notice = ref('');

const already = computed(() => (form.value && props.toolId ? boundField(form.value.schema, props.toolId) : null));
const problem = computed(() => (plan.value ? planProblem(plan.value) : ''));
/** 输出由表单决定的（动态出参），要在设计器里勾 */
const inDesigner = computed(() => tool.value?.dynamic_outputs === true);
const isUpload = computed(() => {
  const type = plan.value ? hostRow(plan.value.inputs)?.type : undefined;
  return Boolean(type && ['image', 'images', 'file', 'files'].includes(type));
});

const preview = computed(() => {
  if (!plan.value || !form.value || !tool.value || problem.value) return null;
  return applyPlan(form.value.schema, tool.value, plan.value);
});

async function load() {
  const t = chosen.value;
  if (!t || !props.toolId) return;
  loading.value = true;
  errorText.value = '';
  plan.value = null;
  form.value = null;
  try {
    if (tool.value?.id !== props.toolId) tool.value = await fetchAiTool(props.toolId);
    form.value = await loadForm(t.system_id, t.column_id);
    if (!already.value && !inDesigner.value) plan.value = makePlan(form.value.schema, tool.value, props.hints);
  } catch (error) {
    errorText.value = axios.isAxiosError(error) && !error.response ? '网络断了，没读到这张表，请重试。' : extractDesignerApiErrorMessage(error);
  } finally {
    loading.value = false;
  }
}

watch(
  () => props.visible,
  (v) => {
    if (!v) return;
    chosen.value = props.target;
    notice.value = '';
    errorText.value = '';
    form.value = null;
    plan.value = null;
    load();
  },
  { immediate: true },
);

function onPick(t: ExtTarget | null) {
  chosen.value = t;
  form.value = null;
  plan.value = null;
  if (t) load();
}

/** 照片换了地方，结果能填的地方也跟着变 */
function onInput(key: string, value: string) {
  if (!plan.value || !form.value || !tool.value) return;
  const row = plan.value.inputs.find((i) => i.key === key);
  if (!row) return;
  row.choice = value;
  if (hostRow(plan.value.inputs)?.key === key) plan.value.outputs = outputRows(form.value.schema, tool.value.outputs, value === NEW ? '' : value, props.hints);
}

async function save() {
  const t = chosen.value;
  if (saving.value || !t || !form.value || !tool.value || !plan.value || problem.value) return;
  saving.value = true;
  errorText.value = '';
  notice.value = '';
  try {
    const fresh = await loadForm(t.system_id, t.column_id);
    if (fresh.definitionId !== form.value.definitionId || JSON.stringify(fresh.schema) !== JSON.stringify(form.value.schema)) {
      form.value = fresh;
      if (!already.value) plan.value = makePlan(fresh.schema, tool.value, props.hints);
      notice.value = '这张表刚刚有人改过，已经换成最新的，请再看一遍。';
      return;
    }
    const result = applyPlan(fresh.schema, tool.value, plan.value);
    const body = { schema: result.schema, form_key: fresh.formKey, system_id: t.system_id, column_id: t.column_id, base_definition_id: fresh.definitionId };
    await saveFormDefinition(body);
    ElMessage.success(`已挂到「${t.form_name}」`);
    emit('attached', { system_id: t.system_id, column_id: t.column_id, field_id: result.hostId, form_name: t.form_name });
    emit('update:visible', false);
  } catch (error) {
    if (axios.isAxiosError(error) && error.response?.status === 409) {
      await load();
      notice.value = '这张表刚刚有人改过，这次没有保存。已经换成最新的，请再看一遍。';
    } else if (axios.isAxiosError(error) && !error.response) {
      // 不知道存上没有：重新读一遍就清楚了，存上了会显示「已经挂过」
      await load();
      if (!already.value) errorText.value = `没收到结果，${extName.item}还没挂上，请再试一次。`;
    } else if (axios.isAxiosError(error) && error.response?.status === 403) {
      errorText.value = '您没有改这张表单的权限，请联系企业管理员。';
    } else {
      errorText.value = extractDesignerApiErrorMessage(error) || toolErrorMessage(error, '没挂上，请再试一次');
    }
  } finally {
    saving.value = false;
  }
}

function useExisting() {
  const t = chosen.value;
  if (t && already.value) emit('attached', { system_id: t.system_id, column_id: t.column_id, field_id: already.value.id, form_name: t.form_name });
  emit('update:visible', false);
}
</script>

<template>
  <ElDialog
    :model-value="visible"
    :title="chosen ? `挂到「${chosen.form_name}」` : `把${extName.item}挂到表单上`"
    width="640px"
    append-to-body
    class="ext-dialog"
    :close-on-click-modal="!saving"
    :show-close="!saving"
    @update:model-value="(v: boolean) => !saving && emit('update:visible', v)"
  >
    <div class="ai-tools ad">
      <FormPicker v-if="!target" :disabled="saving" @pick="onPick" />
      <p v-if="notice" class="ad-note" role="status">{{ notice }}</p>
      <p v-if="errorText" class="ad-note is-error" role="alert">
        {{ errorText }}
        <button v-if="!form" type="button" class="atx-link" @click="load">重试</button>
      </p>
      <ElSkeleton v-if="loading" :rows="5" animated />
      <p v-else-if="already" class="ad-note">已经挂过了：就挂在「{{ already.label }}」上，不用再挂。要改挂法，请到表单设计里改。</p>
      <p v-else-if="form && inDesigner" class="ad-note">这个{{ extName.item }}填哪几项要由表单来定，请打开表单设计，在照片那一项的「{{ extName.full }}」里挂。</p>
      <template v-else-if="plan">
        <h3>从哪里取</h3>
        <label v-for="row in plan.inputs" :key="row.key" class="ad-row">
          <span>{{ row.label }}</span>
          <ElSelect :model-value="row.choice" :disabled="saving" @update:model-value="(v: string) => onInput(row.key, v)">
            <ElOption v-for="o in row.options" :key="o.value" :value="o.value" :label="o.label" />
          </ElSelect>
        </label>

        <h3>认出来的填到哪里</h3>
        <label v-for="row in plan.outputs" :key="row.key" class="ad-row">
          <span>{{ row.label }}<small v-if="row.judgement">要人确认</small></span>
          <span class="ad-pick">
            <ElSelect v-model="row.choice" :disabled="saving">
              <ElOption v-for="o in row.options" :key="o.value" :value="o.value" :label="o.note ? `${o.label}（${o.note}）` : o.label" />
            </ElSelect>
            <small v-if="row.note && row.choice === SKIP" class="is-warn">{{ row.note }}</small>
          </span>
        </label>

        <template v-if="isUpload">
          <h3>什么时候认</h3>
          <ElRadioGroup v-model="plan.trigger" :disabled="saving" class="ad-radio">
            <ElRadio value="button">照片下面多一个「{{ extName.run }}」按钮，填表的人自己点</ElRadio>
            <ElRadio value="auto_on_upload">传完照片自动认（每传一次扣一次点）</ElRadio>
          </ElRadioGroup>
        </template>

        <div class="ad-sum" aria-live="polite">
          <p v-if="problem" class="is-warn">{{ problem }}</p>
          <template v-else-if="preview">
            <p><b>会多 {{ preview.added.length }} 项</b>{{ preview.added.length ? `：${preview.added.join('、')}。放在表单最后面，可以到表单设计里拖到想要的位置` : '' }}</p>
            <p><b>会自动填 {{ preview.filled.length }} 项</b>：{{ preview.filled.join('、') }}。只填空着的，已经写了的不改</p>
            <p>表单原来的设置都不动。填表的人先看结果，点了才写进去。</p>
          </template>
        </div>
      </template>
    </div>
    <template #footer>
      <template v-if="already">
        <ElButton type="primary" @click="useExisting">知道了</ElButton>
      </template>
      <template v-else>
        <ElButton :disabled="saving" @click="emit('update:visible', false)">先不挂</ElButton>
        <ElButton v-if="!inDesigner" type="primary" :loading="saving" :disabled="!preview || loading" @click="save">确认，挂上</ElButton>
      </template>
    </template>
  </ElDialog>
</template>

<style scoped lang="scss">
.ad {
  h3 {
    margin: 16px 0 8px;
    font-size: 14px;
    font-weight: 600;
    color: var(--at-ink);

    &:first-child {
      margin-top: 0;
    }
  }

  small {
    margin-left: 6px;
    font-size: 12px;
    color: var(--at-faint);
  }

  .is-warn {
    color: var(--at-amber);
  }
}

.ad-row {
  display: grid;
  grid-template-columns: minmax(0, 2fr) minmax(0, 3fr);
  gap: 4px 12px;
  align-items: center;
  margin-bottom: 8px;
}

.ad-pick small {
  display: block;
  margin: 2px 0 0;
}

.ad-radio {
  flex-direction: column;
  align-items: flex-start;

  :deep(.el-radio) {
    height: auto;
    min-height: 32px;
    margin-right: 0;
    white-space: normal;
  }
}

.ad-sum {
  padding: 12px;
  margin-top: 16px;
  background: var(--at-fill);
  border-radius: 8px;

  p {
    margin: 0;
  }

  p + p {
    margin-top: 4px;
  }
}

.ad-note {
  padding: 8px 12px;
  margin: 12px 0;
  color: var(--at-amber);
  background: var(--at-amber-soft);
  border-radius: 8px;

  &.is-error {
    color: #b42318;
    background: #fef0ee;
  }
}

@media (max-width: 480px) {
  .ad-row {
    grid-template-columns: minmax(0, 1fr);
  }
}
</style>
