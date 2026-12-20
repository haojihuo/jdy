<script setup lang="ts">
import { computed, inject } from 'vue';
import {
  ElAlert,
  ElButton,
  ElDatePicker,
  ElForm,
  ElFormItem,
  ElInput,
  ElInputNumber,
  ElOption,
  ElRadioButton,
  ElRadioGroup,
  ElSelect,
} from 'element-plus';
import { Bottom, Delete, Plus, Top } from '@element-plus/icons-vue';
import RuleTreeEditor from '@/views/platform-manage/partner-conditions/components/rule-tree-editor.vue';
import { DESIGNER_KEY, NODE_META, ancestorsOf, findNode, uid, variablesFor } from '../model';

/**
 * 控制类节点配置：条件判断 / 等待 / 退回跳转 / 子流程（P2 §3.3）。
 * 条件分支按优先级从上到下判断，都不满足走「默认」；左值可选门槛指标（可勾重算）或前序节点产生的变量。
 */
defineOptions({ name: 'PartnerConfigControl' });

const props = defineProps<{ node: Api.PartnerFlow.GraphNode }>();
const ctx = inject(DESIGNER_KEY)!;
const ro = computed(() => ctx.readonly.value);
const c = computed(() => props.node.config);

const variables = computed(() => variablesFor(ctx.graph, props.node.id));
const priorNodes = computed(() =>
  ancestorsOf(ctx.graph, props.node.id)
    .map((id) => findNode(ctx.graph, id)!)
    .filter((n) => n.type !== 'start'),
);

function addBranch() {
  const n = (c.value.branches ?? []).length + 1;
  c.value.branches = [...(c.value.branches ?? []), { id: uid('b'), name: `条件 ${n}`, when: { logic: 'AND', items: [] } }];
}

function removeBranch(i: number) {
  const [b] = c.value.branches.splice(i, 1);
  // 分支删了，挂在这个出口上的线也一起删
  const idx = ctx.graph.edges.findIndex((e) => e.source === props.node.id && e.port === b.id);
  if (idx >= 0) ctx.graph.edges.splice(idx, 1);
}

function moveBranch(i: number, d: -1 | 1) {
  const j = i + d;
  const list = c.value.branches;
  if (j < 0 || j >= list.length) return;
  const [x] = list.splice(i, 1);
  list.splice(j, 0, x);
}

const dateVars = computed(() => variables.value.filter((v) => v.value_type === 'date'));
const fragments = computed(() => ctx.options.flows.filter((f) => f.purpose === 'fragment'));
</script>

<template>
  <ElForm label-position="top" size="small" :disabled="ro">
    <!-- 条件判断 -->
    <template v-if="node.type === 'condition'">
      <p class="pcc-muted">分支按顺序判断，命中第一个就走它的出口；都不命中走「默认」出口（必须连线）。</p>
      <div v-for="(b, i) in c.branches" :key="b.id" class="pcc-branch">
        <div class="pcc-branch__head">
          <span class="pcc-no">{{ i + 1 }}</span>
          <ElInput v-model="b.name" placeholder="分支名称（显示在出口上）" />
          <template v-if="!ro">
            <ElButton link :icon="Top" :disabled="i === 0" @click="moveBranch(i, -1)" />
            <ElButton link :icon="Bottom" :disabled="i === c.branches.length - 1" @click="moveBranch(i, 1)" />
            <ElButton link type="danger" :icon="Delete" @click="removeBranch(i)" />
          </template>
        </div>
        <RuleTreeEditor :tree="b.when" :metrics="ctx.options.metrics" :variables="variables" allow-refresh :readonly="ro" />
      </div>
      <ElButton v-if="!ro" :icon="Plus" class="w-full" @click="addBranch">添加分支</ElButton>
    </template>

    <!-- 等待 -->
    <template v-else-if="node.type === 'wait'">
      <ElFormItem label="等什么">
        <ElRadioGroup v-model="c.mode">
          <ElRadioButton value="delay">固定时长</ElRadioButton>
          <ElRadioButton value="until">到某日期</ElRadioButton>
          <ElRadioButton value="manual">平台手动放行</ElRadioButton>
          <ElRadioButton value="event" disabled>外部事件（即将开通）</ElRadioButton>
        </ElRadioGroup>
      </ElFormItem>
      <ElFormItem v-if="c.mode === 'delay'" label="等待（小时）">
        <ElInputNumber v-model="c.hours" :min="1" :max="8760" controls-position="right" />
      </ElFormItem>
      <template v-else-if="c.mode === 'until'">
        <ElFormItem label="固定日期">
          <ElDatePicker v-model="c.until" type="date" value-format="YYYY-MM-DD" clearable />
        </ElFormItem>
        <ElFormItem label="或取变量（优先）">
          <ElSelect v-model="c.until_var" clearable filterable placeholder="前序表单里的日期字段">
            <ElOption v-for="v in dateVars" :key="v.key" :value="v.key" :label="`${v.group ?? ''} ${v.name}`" />
          </ElSelect>
        </ElFormItem>
      </template>
      <ElFormItem v-else-if="c.mode === 'event'" label="事件 key">
        <ElInput v-model="c.event_key" placeholder="如 esign.done" />
      </ElFormItem>
      <ElFormItem label="企业端提示文字">
        <ElInput v-model="c.wait_text" placeholder="如：等待首个委托交付通过" />
      </ElFormItem>
      <ElFormItem label="超时（小时，空 = 不超时；超时走「超时」出口）">
        <ElInputNumber v-model="c.timeout_hours" :min="0" controls-position="right" />
      </ElFormItem>
    </template>

    <!-- 退回 / 跳转 -->
    <template v-else-if="node.type === 'goto'">
      <ElFormItem label="跳到哪个节点（只能是前序节点）" required>
        <ElSelect v-model="c.target" filterable placeholder="选择前序节点">
          <ElOption v-for="n in priorNodes" :key="n.id" :value="n.id" :label="`${n.name}（${NODE_META[n.type].label}）`" />
        </ElSelect>
      </ElFormItem>
      <ElFormItem label="给企业的提示（显示在目标页面顶部黄条）">
        <ElInput v-model="c.notice" type="textarea" :rows="2" placeholder="空 = 「请重新办理」" />
      </ElFormItem>
    </template>

    <!-- 子流程（预留） -->
    <template v-else-if="node.type === 'subflow'">
      <ElAlert type="warning" :closable="false" show-icon title="子流程一期未开通，发布时会报错。" class="mb-8px" />
      <ElFormItem label="引用片段流程">
        <ElSelect v-model="c.flow_code" disabled>
          <ElOption v-for="f in fragments" :key="f.flow_code" :value="f.flow_code" :label="f.name" />
        </ElSelect>
      </ElFormItem>
    </template>
  </ElForm>
</template>

<style scoped>
.pcc-muted {
  margin: 0 0 8px;
  font-size: 12px;
  color: var(--el-text-color-secondary);
}

.pcc-branch {
  padding: 8px;
  margin-bottom: 10px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 8px;
}

.pcc-branch__head {
  display: flex;
  gap: 4px;
  align-items: center;
  margin-bottom: 8px;
}

.pcc-no {
  display: inline-flex;
  flex: none;
  align-items: center;
  justify-content: center;
  width: 20px;
  height: 20px;
  font-size: 12px;
  color: #fff;
  border-radius: 50%;
  background: var(--el-color-primary);
}
</style>
