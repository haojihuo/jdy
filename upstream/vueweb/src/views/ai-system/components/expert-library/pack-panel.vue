<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { ElMessage } from 'element-plus';
import type { AiExpertPackVersion, AiKnowledgePack } from '@/service/api/ai-expert';
import StandardDialog from '@/components/common/standard-dialog.vue';

defineOptions({ name: 'AiWorkflowPackPanel' });

const props = defineProps<{
  pack: AiKnowledgePack;
  versions: AiExpertPackVersion[];
  editable: boolean;
  busy?: boolean;
}>();

const emit = defineEmits<{
  save: [pack: AiKnowledgePack];
  activate: [version: number];
}>();

const PRIORITY_META = {
  core: { label: '必出', type: 'danger' as const, hint: '缺了这个模块系统就不成立' },
  recommended: { label: '默认', type: 'warning' as const, hint: '大多数企业都要，默认生成' },
  optional: { label: '可选', type: 'info' as const, hint: '客户答了相关问题才生成' },
};

const expanded = ref<string[]>([]);
const editorVisible = ref(false);
const draft = ref('');

const stats = computed(() => {
  let forms = 0;
  let fields = 0;
  let flowForms = 0;

  props.pack.modules.forEach((module) => {
    module.forms.forEach((form) => {
      forms += 1;
      fields += form.fields.length;
      if (form.node_type === 'flow_form') flowForms += 1;
    });
  });

  return { modules: props.pack.modules.length, forms, fields, flowForms };
});

/** 只有 core / recommended 的模块会默认生成，这个数字才是「一句话能建多大」 */
const defaultModules = computed(
  () => props.pack.modules.filter((m) => m.priority !== 'optional').length,
);

const currentVersion = computed(() => props.versions.find((v) => v.is_current)?.version ?? null);

watch(
  () => editorVisible.value,
  (open) => {
    if (open) draft.value = JSON.stringify(props.pack, null, 2);
  },
);

function toggle(key: string) {
  const index = expanded.value.indexOf(key);
  if (index >= 0) {
    expanded.value.splice(index, 1);
  } else {
    expanded.value.push(key);
  }
}

/**
 * 整包 JSON 直接编辑。
 *
 * 做成表单会是一个字段编辑器套着表单编辑器套着模块编辑器 —— 那是一整个页面的
 * 工作量，而这里真正的需求是「AI 提炼错了，我来改一下」，改的人看得懂这份结构。
 * 所以给 JSON 加一层严格校验就够，不必替他画一遍界面。
 */
function submitDraft() {
  let parsed: unknown;
  try {
    parsed = JSON.parse(draft.value);
  } catch (error) {
    ElMessage.error(`JSON 格式有误：${(error as Error).message}`);
    return;
  }

  if (
    typeof parsed !== 'object' ||
    parsed === null ||
    !Array.isArray((parsed as AiKnowledgePack).modules)
  ) {
    ElMessage.error('知识包必须是一个对象，且带有 modules 数组');
    return;
  }

  emit('save', parsed as AiKnowledgePack);
  editorVisible.value = false;
}
</script>

<template>
  <div class="pack">
    <div class="pack__toolbar">
      <div class="pack__stats">
        <span class="pack__stat">
          <b>{{ stats.modules }}</b>
          模块
        </span>
        <span class="pack__stat">
          <b>{{ stats.forms }}</b>
          表单
        </span>
        <span class="pack__stat">
          <b>{{ stats.fields }}</b>
          基线字段
        </span>
        <span class="pack__stat">
          <b>{{ stats.flowForms }}</b>
          带审批
        </span>
        <span class="pack__stat">
          <b>{{ pack.questions.length }}</b>
          追问
        </span>
        <span class="pack__stat">
          <b>{{ pack.completeness_rules.length }}</b>
          完整度规则
        </span>
      </div>
      <div class="pack__actions">
        <ElSelect
          v-if="versions.length > 1"
          :model-value="currentVersion"
          size="small"
          class="pack__version"
          :disabled="!editable || busy"
          @change="emit('activate', $event)"
        >
          <ElOption
            v-for="version in versions"
            :key="version.version"
            :value="version.version"
            :label="`v${version.version}（${version.stats.modules} 模块 / ${version.stats.forms} 表单）`"
          />
        </ElSelect>
        <ElButton v-if="editable" size="small" @click="editorVisible = true">编辑知识包</ElButton>
      </div>
    </div>

    <div v-if="stats.modules" class="pack__hint">
      一句话生成时会展开
      <b>{{ defaultModules }}</b>
      个模块；标「可选」的要等客户答完追问才出。
    </div>

    <ElEmpty v-if="!stats.modules" description="这位专家还没有知识包" />

    <div v-else class="pack__tree">
      <div v-for="module in pack.modules" :key="module.key" class="pack__module">
        <div class="pack__module-head" @click="toggle(module.key)">
          <SvgIcon
            :icon="expanded.includes(module.key) ? 'mdi:chevron-down' : 'mdi:chevron-right'"
          />
          <span class="pack__module-name">{{ module.name }}</span>
          <ElTag :type="PRIORITY_META[module.priority].type" size="small" effect="plain">
            {{ PRIORITY_META[module.priority].label }}
          </ElTag>
          <span class="pack__module-count">{{ module.forms.length }} 张表单</span>
          <span v-if="module.regulation_refs.length" class="pack__refs">
            {{ module.regulation_refs.join('、') }}
          </span>
        </div>

        <div v-show="expanded.includes(module.key)" class="pack__forms">
          <p v-if="module.purpose" class="pack__purpose">{{ module.purpose }}</p>
          <div v-for="form in module.forms" :key="form.key" class="pack__form">
            <div class="pack__form-head">
              <span class="pack__form-name">{{ form.name }}</span>
              <ElTag
                v-if="form.node_type === 'flow_form'"
                size="small"
                type="warning"
                effect="plain"
              >
                审批
              </ElTag>
              <span class="pack__form-count">{{ form.fields.length }} 个基线字段</span>
            </div>
            <p v-if="form.purpose" class="pack__form-purpose">{{ form.purpose }}</p>
            <div class="pack__fields">
              <ElTag
                v-for="field in form.fields"
                :key="field.code"
                size="small"
                :type="field.required ? 'primary' : 'info'"
                effect="plain"
              >
                {{ field.label }}
              </ElTag>
            </div>
            <div v-if="form.reports.length || form.alerts.length" class="pack__suggestions">
              <span v-if="form.reports.length">报表：{{ form.reports.join('；') }}</span>
              <span v-if="form.alerts.length">预警：{{ form.alerts.join('；') }}</span>
            </div>
          </div>
        </div>
      </div>
    </div>

    <StandardDialog v-model="editorVisible" title="编辑知识包" width="960px">
      <div class="pack__editor-hint">保存后会生成一个新版本，旧版本仍然保留，可以随时切回去。</div>
      <ElInput v-model="draft" type="textarea" :rows="24" spellcheck="false" class="pack__editor" />
      <template #footer>
        <ElButton @click="editorVisible = false">取消</ElButton>
        <ElButton type="primary" :loading="busy" @click="submitDraft">保存为新版本</ElButton>
      </template>
    </StandardDialog>
  </div>
</template>

<style scoped lang="scss">
.pack__toolbar {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 16px;
  margin-bottom: 8px;
}

.pack__stats {
  display: flex;
  flex-wrap: wrap;
  gap: 16px;
  font-size: 13px;
  color: #64748b;
}

.pack__stat b {
  margin-right: 2px;
  font-size: 15px;
  color: #1f2937;
}

.pack__actions {
  display: flex;
  flex-shrink: 0;
  align-items: center;
  gap: 8px;
}

.pack__version {
  width: 240px;
}

.pack__hint {
  margin-bottom: 14px;
  font-size: 12px;
  color: #94a3b8;
}

.pack__tree {
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.pack__module {
  border: 1px solid #e6eaf0;
  border-radius: 10px;
  background: #fff;
  overflow: hidden;
}

.pack__module-head {
  display: flex;
  align-items: center;
  gap: 8px;
  padding: 10px 12px;
  cursor: pointer;
  user-select: none;
}

.pack__module-head:hover {
  background: #f8fafc;
}

.pack__module-name {
  font-size: 14px;
  font-weight: 600;
  color: #1f2937;
}

.pack__module-count {
  font-size: 12px;
  color: #94a3b8;
}

.pack__refs {
  overflow: hidden;
  font-size: 12px;
  color: #cbd5e1;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.pack__forms {
  padding: 4px 12px 12px 32px;
  border-top: 1px solid #f1f5f9;
}

.pack__purpose {
  margin: 8px 0;
  font-size: 12px;
  color: #64748b;
}

.pack__form {
  padding: 8px 0;
  border-bottom: 1px dashed #f1f5f9;
}

.pack__form:last-child {
  border-bottom: none;
}

.pack__form-head {
  display: flex;
  align-items: center;
  gap: 8px;
}

.pack__form-name {
  font-size: 13px;
  font-weight: 600;
  color: #334155;
}

.pack__form-count {
  font-size: 12px;
  color: #94a3b8;
}

.pack__form-purpose {
  margin: 4px 0 6px;
  font-size: 12px;
  color: #94a3b8;
}

.pack__fields {
  display: flex;
  flex-wrap: wrap;
  gap: 4px;
}

.pack__suggestions {
  display: flex;
  flex-direction: column;
  gap: 2px;
  margin-top: 6px;
  font-size: 12px;
  color: #94a3b8;
}

.pack__editor-hint {
  margin-bottom: 10px;
  font-size: 12px;
  color: #94a3b8;
}

.pack__editor :deep(textarea) {
  font-family: ui-monospace, 'SFMono-Regular', Consolas, monospace;
  font-size: 12px;
  line-height: 1.6;
}
</style>
