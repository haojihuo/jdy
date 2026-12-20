<script setup lang="ts">
import { computed, inject } from 'vue';
import { ElCheckbox, ElDivider, ElForm, ElFormItem, ElInputNumber, ElOption, ElRadioButton, ElRadioGroup, ElSelect, ElSwitch } from 'element-plus';
import { DESIGNER_KEY, ancestorsOf, findNode } from '../model';
import FieldsEditor from './fields-editor.vue';

/**
 * 「平台审核」节点配置（P2 §3.3 review、§4.3、§4.5、§4.8）：
 * 岗位或指定人、或签 / 会签 / 依次、可见范围、审核人填写字段、按钮开关与退回范围、意见必填、SLA 与超时动作。
 */
defineOptions({ name: 'PartnerConfigReview' });

const props = defineProps<{ node: Api.PartnerFlow.GraphNode }>();
const ctx = inject(DESIGNER_KEY)!;
const ro = computed(() => ctx.readonly.value);
const c = computed(() => props.node.config);

if (!c.value.buttons) c.value.buttons = { approve: true, reject: true, return: true, transfer: true, addsign: false };
if (!Array.isArray(c.value.fields)) c.value.fields = [];

/** 可见范围候选：前序节点里有数据的（企业办理类 + 审核） */
const priorNodes = computed(() =>
  ancestorsOf(ctx.graph, props.node.id)
    .map((id) => findNode(ctx.graph, id)!)
    .filter((n) => ['form', 'upload', 'self_check', 'payment', 'exam', 'review'].includes(n.type)),
);
</script>

<template>
  <ElForm label-position="top" size="small" :disabled="ro">
    <ElFormItem label="审核岗位">
      <ElSelect v-model="c.post_code" clearable filterable placeholder="选择岗位（岗位成员先认领后办理）">
        <ElOption v-for="p in ctx.options.posts" :key="p.id" :value="p.id" :label="p.name" />
      </ElSelect>
    </ElFormItem>
    <ElFormItem label="或指定审核人（可多选，优先于岗位）">
      <ElSelect v-model="c.user_ids" multiple filterable clearable placeholder="平台人员">
        <ElOption v-for="u in ctx.options.reviewers" :key="u.id" :value="u.id" :label="u.name" />
      </ElSelect>
    </ElFormItem>
    <ElFormItem label="多人时">
      <ElRadioGroup v-model="c.mode">
        <ElRadioButton value="any">或签（一人通过即过）</ElRadioButton>
        <ElRadioButton value="all">会签（全部通过）</ElRadioButton>
        <ElRadioButton value="order">依次</ElRadioButton>
      </ElRadioGroup>
      <ElCheckbox v-if="c.mode === 'any'" v-model="c.or_reject_all" class="mt-4px">或签时驳回需全部驳回（默认一人驳回即驳回）</ElCheckbox>
    </ElFormItem>
    <ElFormItem v-if="c.mode !== 'any' && c.post_code" label="会签 / 依次人数（不超过岗位成员数）">
      <ElInputNumber v-model="c.sign_count" :min="1" :max="20" controls-position="right" />
    </ElFormItem>
    <ElFormItem label="审核人能看到哪些前序节点的数据（不选 = 全部）">
      <ElSelect v-model="c.visible_nodes" multiple clearable placeholder="全部">
        <ElOption v-for="n in priorNodes" :key="n.id" :value="n.id" :label="n.name" />
      </ElSelect>
    </ElFormItem>

    <ElDivider content-position="left">审核人填写</ElDivider>
    <FieldsEditor :fields="c.fields" :readonly="ro" title="审核字段（如核定档位、核定金额、备注）" />

    <ElDivider content-position="left">按钮与退回</ElDivider>
    <div class="pcr-btns">
      <ElCheckbox v-model="c.buttons.approve" disabled>通过</ElCheckbox>
      <ElCheckbox v-model="c.buttons.reject">驳回</ElCheckbox>
      <ElCheckbox v-model="c.buttons.return">退回</ElCheckbox>
      <ElCheckbox v-model="c.buttons.transfer">转办</ElCheckbox>
      <ElCheckbox v-model="c.buttons.addsign">加签</ElCheckbox>
    </div>
    <ElFormItem v-if="c.buttons.return" label="退回范围">
      <ElRadioGroup v-model="c.return_scope">
        <ElRadioButton value="prev">上一步</ElRadioButton>
        <ElRadioButton value="any">任意前序</ElRadioButton>
        <ElRadioButton value="enterprise">仅企业办理节点</ElRadioButton>
      </ElRadioGroup>
      <ElCheckbox v-model="c.allow_resume_current" class="mt-4px">允许审核人选择「企业改完直接回到本节点」（默认后续节点重走）</ElCheckbox>
    </ElFormItem>
    <ElFormItem label="意见必填（驳回、退回始终必填）">
      <ElCheckbox v-model="c.opinion_required">「通过」也必须填写意见</ElCheckbox>
    </ElFormItem>
    <p class="pcr-muted">「驳回」「退回」出口可以不连线：驳回默认走驳回结束，退回由审核人选目标节点。</p>

    <ElDivider content-position="left">时限</ElDivider>
    <div class="pcr-grid">
      <ElFormItem label="审核时限（小时）">
        <ElInputNumber v-model="c.sla_hours" :min="0" controls-position="right" />
      </ElFormItem>
      <ElFormItem label="认领后未办自动释放（小时）">
        <ElInputNumber v-model="c.claim_release_hours" :min="0" :max="72" controls-position="right" />
      </ElFormItem>
    </div>
    <ElFormItem label="超时后">
      <ElSelect v-model="c.timeout_action">
        <ElOption value="remind" label="仅提醒" />
        <ElOption value="escalate" label="提醒并升级给岗位主管（推荐）" />
        <ElOption value="auto_pass" label="自动通过（入驻类不建议）" />
        <ElOption value="auto_reject" label="自动驳回" />
        <ElOption value="timeout_port" label="走「超时」出口" />
      </ElSelect>
    </ElFormItem>
    <ElFormItem v-if="c.timeout_action === 'auto_pass'" label=" ">
      <span class="pcr-warn">自动通过会让申请在无人审核的情况下通过，发布时会给出警告。</span>
    </ElFormItem>
    <ElFormItem label="审核期间允许企业撤回">
      <ElSwitch v-model="c.allow_withdraw" />
    </ElFormItem>
  </ElForm>
</template>

<style scoped>
.pcr-btns {
  display: flex;
  flex-wrap: wrap;
  gap: 4px 0;
  margin-bottom: 8px;
}

.pcr-grid {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 8px;
}

.pcr-muted {
  margin: 0 0 6px;
  font-size: 12px;
  color: var(--el-text-color-secondary);
}

.pcr-warn {
  font-size: 12px;
  color: var(--el-color-warning);
}
</style>
