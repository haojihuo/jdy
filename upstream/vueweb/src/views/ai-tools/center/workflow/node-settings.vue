<script setup lang="ts">
import { computed } from 'vue';
import { ElIcon, ElInput, ElOption, ElSelect, ElSwitch } from 'element-plus';
import { Delete, WarningFilled } from '@element-plus/icons-vue';
import type { AiExpert } from '@/service/api/ai-expert';
import type { AiParamSpec, AiToolDefinition, AiToolRunStep, AiToolsMeta, AiWfNode } from '@/service/api/ai-tools';
import { PARAM_TYPE_META_MAP } from '../param-types';
import VarSelect from './var-select.vue';
import SettingsLlm from './settings-llm.vue';
import SettingsCondition from './settings-condition.vue';
import SettingsTransform from './settings-transform.vue';
import SettingsEnd from './settings-end.vue';
import RunSteps from './run-steps.vue';
import { WF_DEFAULT_LIMITS, WF_NODE_METAS, type WfContext, type WfProblem, nodeVars, varGroups } from './model';
import { extName } from '@/utils/ext-name';

/**
 * 画布右侧的节点设置：顶部是名称和这个节点还差什么，下面按节点种类给不同的设置；
 * 最下面是上一次测试里这一步的输入输出，方便对着改。
 */

defineOptions({ name: 'WfNodeSettings' });

const props = defineProps<{
  node: AiWfNode;
  ctx: WfContext;
  definition: AiToolDefinition;
  meta: AiToolsMeta | null;
  problems: WfProblem[];
  experts: AiExpert[];
  expertsLoading: boolean;
  lastStep?: AiToolRunStep;
}>();

const emit = defineEmits<{
  (e: 'remove'): void;
  (e: 'goto-params'): void;
}>();

/** 父组件持有的 reactive 对象；这里就是要改它们 */
const n = computed(() => props.node);
const def = computed(() => props.definition);
const typeMeta = computed(() => WF_NODE_METAS[props.node.type]);
const fixed = computed(() => props.node.type === 'start' || props.node.type === 'end');
const limits = computed(() => props.meta?.workflow?.limits ?? WF_DEFAULT_LIMITS);
const groups = computed(() => varGroups(props.ctx, props.node.id));
const vars = computed(() => nodeVars(props.ctx, props.node));

function typeLabel(spec: AiParamSpec): string {
  return PARAM_TYPE_META_MAP[spec.type]?.label ?? spec.type;
}

// ---- 开始 ----
const personalData = computed({
  get: () => def.value.personal_data === true,
  set: (v: boolean) => {
    def.value.personal_data = v;
  },
});

// ---- 证照识别 ----
const ocrTemplates = computed(() => props.meta?.ocr_templates ?? []);

function setOcr(key: 'ocr_template' | 'image', v: string) {
  n.value.config = { ...(n.value.config ?? {}), [key]: v };
}

function isImage(spec: AiParamSpec): boolean {
  return spec.type === 'image' || spec.type === 'images';
}

// ---- 知识检索 ----
const knowledgeRefs = computed({
  get: () => n.value.config?.knowledge_refs ?? [],
  set: (v: number[]) => {
    n.value.config = { ...(n.value.config ?? {}), knowledge_refs: v.slice(0, 5) };
  },
});

function labelOf(nodeId: string, key: string): string {
  return nodeId === props.node.id ? (vars.value.find((v) => v.key === key)?.label ?? key) : key;
}
</script>

<template>
  <div class="ns">
    <header class="ns-head">
      <span class="ns-head__icon" aria-hidden="true">
        <ElIcon><component :is="typeMeta.icon" /></ElIcon>
      </span>
      <div class="ns-head__main">
        <ElInput v-if="!fixed" v-model="n.name" maxlength="40" :placeholder="typeMeta.label" aria-label="节点名称" class="ns-head__name" />
        <span v-else class="ns-head__fixed">{{ typeMeta.label }}</span>
        <span class="atx-hint">{{ fixed ? typeMeta.hint : `${typeMeta.label} · ${typeMeta.hint}` }}</span>
      </div>
      <button v-if="!fixed" type="button" class="atx-icon-btn is-danger" aria-label="删除这个节点" title="删除这个节点" @click="emit('remove')">
        <ElIcon><Delete /></ElIcon>
      </button>
    </header>

    <div class="ns-body">
      <ul v-if="problems.length" class="ns-problems" role="status">
        <li v-for="(p, i) in problems" :key="i">
          <ElIcon><WarningFilled /></ElIcon>
          {{ p.text }}
        </li>
      </ul>

      <!-- 开始 -->
      <div v-if="node.type === 'start'" class="ns-sections">
        <section class="ns-sec">
          <h4 class="ns-sec__title">
            {{ extName.tool }}的输入
            <button type="button" class="atx-link ns-sec__link" @click="emit('goto-params')">去修改</button>
          </h4>
          <ul v-if="ctx.inputs.length" class="ns-vars">
            <li v-for="p in ctx.inputs" :key="p.key">
              <span>{{ p.label || p.key }}</span>
              <span class="atx-hint">{{ typeLabel(p) }}{{ p.required ? ' · 必填' : '' }}</span>
            </li>
          </ul>
          <p v-else class="atx-hint ns-p">还没有输入字段，到「输入与输出」里添加。</p>
          <p class="atx-hint ns-p">后面的每个节点都可以用这些输入。</p>
        </section>
        <section class="ns-sec">
          <div class="ns-switch">
            <div>
              <span class="ns-switch__label">涉及个人信息</span>
              <span class="atx-hint">姓名、证件号、电话等。开启后，企业要在「外部 AI 授权」里同意「个人信息处理」才能运行。</span>
            </div>
            <ElSwitch v-model="personalData" aria-label="涉及个人信息" />
          </div>
        </section>
      </div>

      <!-- 证照识别 -->
      <div v-else-if="node.type === 'ocr'" class="ns-sections">
        <section class="ns-sec">
          <h4 class="ns-sec__title">证照类型</h4>
          <ElSelect :model-value="node.config?.ocr_template ?? ''" placeholder="选择证照类型" aria-label="证照类型" class="ns-full" @update:model-value="(v: string) => setOcr('ocr_template', v)">
            <ElOption v-for="t in ocrTemplates" :key="t.key" :value="t.key" :label="t.label" />
          </ElSelect>
          <p v-if="meta && !meta.ocr_available" class="ns-warn">当前环境还没有配置证照识别，这个节点暂时跑不了。</p>
          <p v-else class="atx-hint ns-p">走专用识别接口，每次 {{ meta?.ocr_points ?? 0.5 }} 点，字段固定。</p>
        </section>
        <section class="ns-sec">
          <h4 class="ns-sec__title">识别哪张图片</h4>
          <VarSelect :model-value="node.config?.image ?? ''" :groups="groups" :accept="isImage" placeholder="选择一个图片输入" @update:model-value="(v: string) => setOcr('image', v)" />
        </section>
        <section v-if="vars.length" class="ns-sec">
          <h4 class="ns-sec__title">
            识别出的字段
            <span class="atx-hint">后面的节点可以用</span>
          </h4>
          <ul class="ns-vars">
            <li v-for="v in vars" :key="v.key">
              <span>{{ v.label }}</span>
              <span class="atx-hint">{{ typeLabel(v) }}</span>
            </li>
          </ul>
        </section>
      </div>

      <!-- 知识检索 -->
      <div v-else-if="node.type === 'knowledge'" class="ns-sections">
        <section class="ns-sec">
          <h4 class="ns-sec__title">取哪些专家库的资料</h4>
          <ElSelect v-model="knowledgeRefs" multiple filterable :multiple-limit="5" :loading="expertsLoading" placeholder="选择专家（最多 5 个）" aria-label="专家库" class="ns-full">
            <ElOption v-for="e in experts" :key="e.id" :value="e.id" :label="`${e.name}${e.knowledge_count ? ` · ${e.knowledge_count} 份知识` : ''}`" :disabled="!e.knowledge_count" />
          </ElSelect>
          <p class="atx-hint ns-p">专家库在「AI 生成系统 → 专家」里维护。这一步只取资料、不花额度。</p>
          <p class="atx-hint ns-p">取到的资料不会自动生效：到后面的大模型节点里，在「参考上游检索到的资料」勾上这个节点。</p>
        </section>
      </div>

      <SettingsLlm v-else-if="node.type === 'llm'" :node="node" :ctx="ctx" :meta="meta" />
      <SettingsCondition v-else-if="node.type === 'condition'" :node="node" :ctx="ctx" :max-branches="limits.branches" />
      <SettingsTransform v-else-if="node.type === 'transform'" :node="node" :ctx="ctx" :max-assigns="limits.assigns" :max-sources="limits.sources" :max-cases="limits.branches" />
      <SettingsEnd v-else-if="node.type === 'end'" :node="node" :ctx="ctx" :max-sources="limits.sources" @goto-params="emit('goto-params')" />

      <section v-if="lastStep" class="ns-last">
        <h4 class="ns-sec__title">
          上次测试里的这一步
          <span class="atx-hint">到「测试」页可以只重跑这一步</span>
        </h4>
        <RunSteps :steps="[lastStep]" :label-of="labelOf" />
      </section>
    </div>
  </div>
</template>

<style scoped lang="scss">
.ns {
  display: flex;
  flex-direction: column;
  height: 100%;
  min-height: 0;
}

.ns-head {
  display: flex;
  flex: 0 0 auto;
  gap: 10px;
  align-items: flex-start;
  padding: 16px 16px 12px;
  border-bottom: 1px solid var(--at-line-soft);
}

.ns-head__icon {
  display: inline-flex;
  flex: 0 0 auto;
  align-items: center;
  justify-content: center;
  width: 36px;
  height: 36px;
  font-size: 18px;
  color: var(--at-text);
  background: var(--at-fill);
  border-radius: 8px;
}

.ns-head__main {
  display: flex;
  flex: 1;
  flex-direction: column;
  gap: 4px;
  min-width: 0;
}

.ns-head__name :deep(.el-input__inner) {
  font-size: 15px;
  font-weight: 600;
  color: var(--at-ink);
}

.ns-head__fixed {
  font-size: 16px;
  font-weight: 600;
  line-height: 36px;
  color: var(--at-ink);
}

.ns-body {
  flex: 1;
  min-height: 0;
  padding: 14px 16px 20px;
  overflow: auto;
}

.ns-problems {
  padding: 10px 12px;
  margin: 0 0 14px;
  font-size: 13px;
  line-height: 1.6;
  color: var(--at-amber);
  list-style: none;
  background: var(--at-amber-soft);
  border-radius: var(--at-radius-sm);

  li {
    display: flex;
    gap: 6px;
    align-items: baseline;
  }

  .el-icon {
    flex: 0 0 auto;
    transform: translateY(2px);
  }
}

.ns-vars {
  padding: 0;
  margin: 0;
  list-style: none;

  li {
    display: flex;
    gap: 12px;
    align-items: baseline;
    justify-content: space-between;
    padding: 6px 0;
    font-size: 13px;
    color: var(--at-ink);

    & + li {
      border-top: 1px solid var(--at-line-soft);
    }
  }
}

.ns-full {
  width: 100%;
}

.ns-warn {
  margin: 8px 0 0;
  font-size: 13px;
  color: var(--at-amber);
}

.ns-switch {
  display: flex;
  gap: 16px;
  align-items: center;
  justify-content: space-between;

  > div {
    display: flex;
    flex-direction: column;
    gap: 2px;
    min-width: 0;
  }
}

.ns-switch__label {
  font-size: 14px;
  font-weight: 500;
  color: var(--at-ink);
}

.ns-last {
  padding-top: 16px;
  margin-top: 20px;
  border-top: 1px solid var(--at-line-soft);
}
</style>
