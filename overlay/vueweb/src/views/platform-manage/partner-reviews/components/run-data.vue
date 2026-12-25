<script setup lang="ts">
import { computed } from 'vue';
import { ElDescriptions, ElDescriptionsItem, ElIcon, ElTag } from 'element-plus';
import { CircleCheckFilled, CircleCloseFilled } from '@element-plus/icons-vue';
import { displayValue, fieldsFromServer, formatCents } from '@/service/api/partner-flow';
import FileList from '@/views/partner-join/components/file-list.vue';

/**
 * 审核页里「某个节点运行提交的数据」只读展示：表单按字段、上传按槽位、自查按清单、缴费 / 考试给结论。
 * 配置（字段名、槽位名）取自该次运行冻结的节点配置 run.config；拿不到配置时退化为 key: value 列表。
 */
defineOptions({ name: 'PartnerRunData' });

const props = defineProps<{ run: Api.PartnerFlow.RunDetail }>();

const raw = computed<Record<string, any>>(() => (props.run.data ?? {}) as Record<string, any>);
/** 引擎落库格式：表单 {values}、上传 {slots}、自查 {checked, notes, agreement_accepted}；其他节点原样 */
const data = computed<Record<string, any>>(() => {
  const r = raw.value;
  if (props.run.node_type === 'form' && r.values && typeof r.values === 'object') return r.values;
  if (props.run.node_type === 'upload' && r.slots && typeof r.slots === 'object') return r.slots;
  return r;
});
const cfg = computed<Record<string, any>>(() => props.run.config ?? {});

const formRows = computed(() => {
  const fields = fieldsFromServer(cfg.value.fields);
  if (!fields.length) return Object.entries(data.value).map(([k, v]) => ({ key: k, label: k, value: v, files: isFiles(v) }));
  return fields
    .filter((f) => f.type !== 'divider')
    .map((f) => {
      const v = data.value[f.field];
      const opt = (val: unknown) => f.options?.find((o) => o.value === val)?.label ?? val;
      const shown = Array.isArray(v) && !isFiles(v) ? v.map(opt) : opt(v);
      return { key: f.field, label: f.label, value: shown, files: f.type === 'attachment' || f.type === 'image' };
    });
});

function isFiles(v: unknown): v is Api.PartnerFlow.FileRef[] {
  return Array.isArray(v) && v.length > 0 && typeof v[0] === 'object' && v[0] !== null && ('id' in (v[0] as object) || 'file_id' in (v[0] as object));
}

const slots = computed(() => {
  const list = (cfg.value.slots ?? []) as Api.PartnerFlow.UploadSlot[];
  if (list.length) return list.map((s) => ({ key: s.key, name: s.name, files: (data.value[s.key] ?? []) as Api.PartnerFlow.FileRef[] }));
  return Object.entries(data.value).map(([k, v]) => ({ key: k, name: k, files: (isFiles(v) ? v : []) as Api.PartnerFlow.FileRef[] }));
});

const checks = computed(() => {
  const items = (cfg.value.items ?? []) as Api.PartnerFlow.CheckItem[];
  const checked = (Array.isArray(data.value.checked) ? data.value.checked : []).map(String);
  const notes = (data.value.notes ?? {}) as Record<string, string>;
  return items.map((i) => ({ text: i.text, ok: checked.includes(String(i.key)), note: notes[i.key] }));
});
</script>

<template>
  <div class="prd">
    <ElDescriptions v-if="run.node_type === 'form' || run.node_type === 'review'" :column="1" border size="small">
      <ElDescriptionsItem v-for="r in formRows" :key="r.key" :label="r.label" label-class-name="prd-label">
        <FileList v-if="r.files" :files="(Array.isArray(data[r.key]) ? data[r.key] : []) as Api.PartnerFlow.FileRef[]" />
        <span v-else class="prd-value">{{ displayValue(r.value) }}</span>
      </ElDescriptionsItem>
    </ElDescriptions>

    <template v-else-if="run.node_type === 'upload'">
      <div v-for="s in slots" :key="s.key" class="prd-slot">
        <span class="prd-slot__name">{{ s.name }}</span>
        <FileList :files="s.files" />
      </div>
    </template>

    <template v-else-if="run.node_type === 'self_check'">
      <div v-for="(c, i) in checks" :key="i" class="prd-check">
        <ElIcon :class="c.ok ? 'is-ok' : 'is-bad'">
          <CircleCheckFilled v-if="c.ok" />
          <CircleCloseFilled v-else />
        </ElIcon>
        <span>{{ c.text }}</span>
        <span v-if="c.note" class="prd-muted">（{{ c.note }}）</span>
      </div>
      <div v-if="cfg.agreement" class="prd-muted">协议《{{ cfg.agreement.title }}》：{{ data.agreement_accepted ? '已阅读并同意' : '未同意' }}</div>
      <div v-if="data.agreement_record?.needs_reconfirm" class="prd-warn">提交时平台还没有上传这份协议的正文，正文补上后需要企业重新确认。</div>
    </template>

    <template v-else-if="run.node_type === 'payment'">
      <span>{{ data.fee_name ?? '费用' }}：{{ formatCents(data.amount_cents) }}，已付 {{ formatCents(data.paid_cents ?? 0) }}</span>
      <ElTag size="small" class="ml-6px">{{ data.status ?? run.result ?? '-' }}</ElTag>
      <span v-if="data.order_no" class="prd-muted ml-6px">订单 {{ data.order_no }}</span>
    </template>

    <template v-else-if="run.node_type === 'exam'">
      <span v-if="data.score !== undefined">成绩 {{ data.score }} 分</span>
      <ElTag v-if="data.passed !== undefined" size="small" :type="data.passed ? 'success' : 'danger'" class="ml-6px">{{ data.passed ? '通过' : '未通过' }}</ElTag>
      <span v-if="data.confirmed" class="ml-6px">培训已确认结业</span>
    </template>

    <span v-else-if="run.result" class="prd-muted">结果：{{ run.result }}</span>
    <div v-if="run.comment" class="prd-comment">意见：{{ run.comment }}</div>
  </div>
</template>

<style scoped>
.prd :deep(.prd-label) {
  width: 140px;
}

.prd-value {
  white-space: pre-wrap;
}

.prd-slot {
  display: flex;
  gap: 10px;
  padding: 4px 0;
}

.prd-slot__name {
  flex: none;
  width: 140px;
  font-size: 13px;
  color: var(--el-text-color-regular);
}

.prd-check {
  display: flex;
  gap: 6px;
  align-items: center;
  padding: 2px 0;
  font-size: 13px;
}

.is-ok {
  color: var(--el-color-success);
}

.is-bad {
  color: var(--el-color-danger);
}

.prd-muted {
  font-size: 12px;
  color: var(--el-text-color-secondary);
}

.prd-warn {
  font-size: 12px;
  color: var(--el-color-warning-dark-2);
}

.prd-comment {
  margin-top: 6px;
  padding: 6px 10px;
  font-size: 13px;
  border-radius: 4px;
  background: var(--el-fill-color-light);
}
</style>
