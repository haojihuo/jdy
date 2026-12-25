<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { ElMessage } from 'element-plus';
import type { AiToolDefinition, AiToolRunStep, AiToolsMeta } from '@/service/api/ai-tools';
import LogicEditor from './logic-editor.vue';
import WorkflowEditor from './workflow/workflow-editor.vue';
import { ocrToWorkflow, promptToWorkflow } from './workflow/model';
import { extName } from '@/utils/ext-name';

/**
 * 「处理方式」页签：顶上选「单步处理」还是「工作流」。
 *   单步处理 = 原来的一次模型调用 / 一次证照识别（logic-editor）；
 *   工作流   = 把处理拆成几步，中间可以按规则分支、计算（workflow-editor）。
 * 两种方式的内容在这个页面里各留一份，来回切不丢；保存时只存当前选中的那一种。
 */

defineOptions({ name: 'LogicTab' });

const props = defineProps<{
  definition: AiToolDefinition;
  meta: AiToolsMeta | null;
  /** 页签是否正在显示：画布要在看得见的时候才初始化，否则量不到尺寸 */
  active: boolean;
  lastSteps: AiToolRunStep[] | null;
}>();

const emit = defineEmits<{
  (e: 'goto-params'): void;
}>();

/** 父组件持有的 reactive 定义；这里就是要改它 */
const def = computed(() => props.definition);
const isWorkflow = computed(() => def.value.logic.mode === 'workflow');
/** 隐患识别：调专用的识别服务，没有提示词、也拆不成工作流，这一页只有说明 */
const isHazard = computed(() => def.value.logic.mode === 'hazard');
const hazardPoints = computed(() => props.meta?.hazard_points ?? null);

/** 切到工作流之前是哪种单步方式，切回来时还原 */
const singleMode = ref<'prompt' | 'ocr'>('prompt');

watch(
  () => def.value.logic.mode,
  (mode) => {
    if (mode === 'prompt' || mode === 'ocr') singleMode.value = mode;
  },
  { immediate: true },
);

function toWorkflow() {
  if (isWorkflow.value || isHazard.value) return;
  if (def.value.dynamic_outputs) {
    ElMessage.warning(`这个${extName.tool}开了「动态出参」，工作流要在结束节点里给每个输出指定来源。先到进阶设置里关掉动态出参，再切换。`);
    return;
  }
  const { logic } = def.value;
  // 之前在这个页面里搭过的流程还在，就接着用；没有就按现在的单步设置生成一条最简单的
  if (!logic.workflow?.nodes.length) logic.workflow = logic.mode === 'ocr' ? ocrToWorkflow(def.value) : promptToWorkflow(def.value);
  logic.mode = 'workflow';
}

function toSingle() {
  if (!isWorkflow.value) return;
  def.value.logic.mode = singleMode.value === 'ocr' && def.value.logic.ocr_template ? 'ocr' : 'prompt';
}

// 画布第一次要显示的时候才创建，之后切走页签只是藏起来
const canvasReady = ref(false);

watch(
  () => props.active && isWorkflow.value,
  (v) => {
    if (v) canvasReady.value = true;
  },
  { immediate: true },
);

const editor = ref<InstanceType<typeof WorkflowEditor> | null>(null);

/** 从测试页点「在画布上查看这个节点」过来 */
function focusNode(nodeId: string) {
  editor.value?.select(nodeId);
}

defineExpose({ focusNode });
</script>

<template>
  <div v-if="isHazard" class="lt">
    <section class="atx-panel lt-fixed">
      <h2 class="atx-h2">隐患识别</h2>
      <p class="atx-sub">这个{{ extName.tool }}不写提示词：现场照片和说明交给专门的隐患识别服务，由它识别隐患、到法规标准库里查依据，再把结果按「输入与输出」里的字段交回来。</p>
      <ul class="lt-fixed__list">
        <li>一张照片可以识别出多条隐患，一条一行，放在「隐患明细」里；一次最多看 4 张照片，照片和现场说明至少给一样。</li>
        <li>给了行业、地区，依据会更贴合，并带上当地的规定。</li>
        <li>法律法规和强制性标准带条文摘录；推荐性标准只给条号和名称，不带原文。</li>
        <li>隐患等级和依据是 AI 给的，填表时要过对照卡，由人核对后才写入。</li>
        <li>
          一次识别一般要等半分钟左右，识别成功记
          <template v-if="hazardPoints !== null">{{ hazardPoints }} 点</template>
          <template v-else>固定点数</template>
          ，没识别成不记。
        </li>
      </ul>
      <p v-if="meta && meta.hazard_available === false" class="lt-fixed__warn" role="status">当前环境还没有配置隐患识别服务，这个{{ extName.tool }}暂时跑不了，请联系平台管理员。</p>
    </section>
  </div>

  <div v-else class="lt">
    <div class="lt-bar">
      <div class="atx-seg" role="group" aria-label="处理方式">
        <button type="button" class="atx-seg__item" :class="{ 'is-active': !isWorkflow }" :aria-pressed="!isWorkflow" @click="toSingle">单步处理</button>
        <button type="button" class="atx-seg__item" :class="{ 'is-active': isWorkflow }" :aria-pressed="isWorkflow" @click="toWorkflow">工作流</button>
      </div>
      <p class="atx-hint lt-bar__hint">
        <template v-if="!isWorkflow">一次模型调用（或一次证照识别）直接给出全部结果。大多数识别、提取、分类用这个就够。</template>
        <template v-else>把处理拆成几步：先识别、再按规则分情况、再算日期或补充内容。两种方式的内容在这里各留一份，保存时只存当前这一种。</template>
      </p>
    </div>

    <div v-show="!isWorkflow" class="lt-pane">
      <LogicEditor :definition="definition" :meta="meta" />
    </div>
    <div v-if="canvasReady" v-show="isWorkflow" class="lt-pane">
      <WorkflowEditor ref="editor" :definition="definition" :meta="meta" :last-steps="lastSteps" @goto-params="emit('goto-params')" />
    </div>
  </div>
</template>

<style scoped lang="scss">
.lt {
  display: flex;
  flex-direction: column;
  gap: 12px;
  height: 100%;
  min-height: 0;
}

.lt-bar {
  display: flex;
  flex: 0 0 auto;
  gap: 16px;
  align-items: center;
}

.lt-bar__hint {
  min-width: 0;
  margin: 0;
  font-size: 13px;
}

.lt-pane {
  flex: 1;
  min-height: 0;
}

.lt-fixed {
  max-width: 760px;
  padding: 20px 24px;
}

.lt-fixed__list {
  padding-left: 18px;
  margin: 12px 0 0;
  font-size: 13px;
  line-height: 1.9;
  color: var(--at-text);
  list-style: disc;
}

.lt-fixed__warn {
  padding: 8px 12px;
  margin: 14px 0 0;
  font-size: 13px;
  color: var(--at-amber);
  background: var(--at-amber-soft);
  border-radius: var(--at-radius-sm);
}
</style>
