<template>
  <el-dialog
    :model-value="modelValue"
    :title="cfg?.title || '操作'"
    width="560px"
    destroy-on-close
    @update:model-value="emit('update:modelValue', $event)"
  >
    <el-form ref="formRef" :model="form" :rules="rules" label-width="120px">
      <el-form-item v-for="f in fields" :key="f.key" :label="f.label" :prop="f.key">
        <el-radio-group v-if="f.type === 'radio'" v-model="form[f.key]">
          <el-radio v-for="o in f.options" :key="o.value" :value="o.value">{{ o.label }}</el-radio>
        </el-radio-group>
        <DeptPicker v-else-if="f.type === 'dept'" v-model="form[f.key]" />
        <UserPicker v-else-if="f.type === 'user'" v-model="form[f.key]" />
        <el-date-picker
          v-else-if="f.type === 'date'"
          v-model="form[f.key]"
          type="date"
          value-format="YYYY-MM-DD"
          style="width: 100%"
        />
        <el-input-number v-else-if="f.type === 'number'" v-model="form[f.key]" :min="1" :max="90" style="width: 100%" />
        <el-input v-else-if="f.type === 'textarea'" v-model="form[f.key]" type="textarea" :rows="3" />
        <el-input v-else v-model="form[f.key]" />
        <div v-if="f.tip" class="f-tip">{{ f.tip }}</div>
      </el-form-item>
    </el-form>
    <template #footer>
      <el-button @click="emit('update:modelValue', false)">取消</el-button>
      <el-button type="primary" @click="submit">确定</el-button>
    </template>
  </el-dialog>
</template>

<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue'
import type { FormInstance, FormRules } from 'element-plus'

type Rec = Record<string, any>
interface F {
  key: string
  label: string
  type: 'input' | 'textarea' | 'radio' | 'date' | 'number' | 'user' | 'dept'
  required?: boolean
  options?: { value: string; label: string }[]
  tip?: string
}
const props = defineProps<{ modelValue: boolean; action: string; hazard: Rec }>()
const emit = defineEmits<{ (e: 'update:modelValue', v: boolean): void; (e: 'confirm', data: Rec): void }>()

const CFGS: Record<string, { title: string; fields: F[] }> = {
  accept: {
    title: '受理定级指派',
    fields: [
      {
        key: 'level', label: '隐患定级', type: 'radio', required: true,
        options: [
          { value: 'general', label: '一般隐患（限期≤15天）' },
          { value: 'major', label: '重大隐患（限期≤60天）' }
        ]
      },
      { key: 'resp_dept', label: '责任部门', type: 'dept', required: true },
      { key: 'resp_user', label: '整改责任人', type: 'user', required: true },
      { key: 'deadline', label: '整改期限', type: 'date', required: true, tip: '已按规则预填（一般15天/重大60天），可覆盖' }
    ]
  },
  void: {
    title: '作废隐患（FL-05）',
    fields: [{ key: 'reason', label: '作废原因', type: 'textarea', required: true, tip: '作废仅留痕停用，不物理删除记录' }]
  },
  rectify: {
    title: '整改提交',
    fields: [
      { key: 'note', label: '整改说明', type: 'textarea', required: true },
      { key: 'photo', label: '整改后照片', type: 'input', tip: '模拟上传：填写整改后照片文件名' }
    ]
  },
  review_pass: { title: '复查通过', fields: [{ key: 'comment', label: '复查意见', type: 'textarea' }] },
  review_reject: {
    title: '复查退回',
    fields: [{ key: 'comment', label: '退回原因', type: 'textarea', required: true, tip: '退回后隐患回到整改中，进入下一轮整改' }]
  },
  delay_apply: {
    title: '延期申请',
    fields: [
      { key: 'days', label: '申请延期(天)', type: 'number', required: true },
      { key: 'reason', label: '延期原因', type: 'textarea', required: true }
    ]
  },
  delay_approve: {
    title: '延期审批',
    fields: [
      {
        key: 'result', label: '审批结果', type: 'radio', required: true,
        options: [{ value: 'approve', label: '同意延期' }, { value: 'reject', label: '驳回申请' }]
      },
      { key: 'comment', label: '审批意见', type: 'textarea' }
    ]
  },
  plan_approve: { title: '重大隐患治理方案审批', fields: [{ key: 'comment', label: '审批意见', type: 'textarea' }] },
  supervise: { title: '挂牌督办', fields: [{ key: 'comment', label: '督办要求', type: 'textarea', required: true }] }
}

const cfg = computed(() => CFGS[props.action])
const fields = computed(() => cfg.value?.fields ?? [])

const form = reactive<Rec>({})
const formRef = ref<FormInstance>()

function addDays(n: number) {
  return new Date(Date.now() + n * 864e5).toISOString().slice(0, 10)
}
function initForm() {
  Object.keys(form).forEach((k) => delete form[k])
  const h = props.hazard
  if (props.action === 'accept') {
    form.level = h.level === 'major' ? 'major' : 'general'
    form.resp_dept = h.resp_dept || ''
    form.resp_user = ''
    form.deadline = addDays(form.level === 'major' ? 60 : 15)
  } else if (props.action === 'delay_apply') {
    form.days = 7
    form.reason = ''
  } else if (props.action === 'delay_approve') {
    form.result = 'approve'
    form.comment = ''
  } else if (props.action === 'rectify') {
    form.note = ''
    form.photo = ''
  } else {
    form.comment = ''
  }
}
watch(
  () => [props.modelValue, props.action],
  ([v]) => {
    if (v) initForm()
  }
)
watch(
  () => form.level,
  (lv) => {
    if (props.action === 'accept' && lv) form.deadline = addDays(lv === 'major' ? 60 : 15)
  }
)

const rules = computed<FormRules>(() => {
  const r: Rec = {}
  fields.value.forEach((f) => {
    if (f.required) r[f.key] = { required: true, message: `请填写${f.label}`, trigger: 'blur' }
  })
  return r
})

function submit() {
  formRef.value?.validate((ok) => {
    if (ok) emit('confirm', { ...form })
  })
}
</script>

<style scoped>
.f-tip {
  font-size: 12px;
  color: var(--el-text-color-secondary);
  line-height: 1.5;
  margin-top: 2px;
}
</style>
