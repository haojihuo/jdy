<script setup lang="ts">
/** 上报隐患对话框。 */
import { reactive, ref, computed } from 'vue';
import { ElMessage, type FormInstance, type FormRules } from 'element-plus';
import { api, useHsStore, type PlatformUser } from '@/hs';
import { LEVELS, type Hazard } from './types';

const visible = defineModel<boolean>({ default: false });
const emit = defineEmits<{ (e: 'created', h: Hazard): void }>();

const store = useHsStore();
const formRef = ref<FormInstance>();
const saving = ref(false);
const form = reactive({
  title: '',
  description: '',
  location: '',
  level: 'medium' as Hazard['level'],
  dept_id: null as number | null,
  rectifier_id: null as number | null,
  rectifier_name: '' as string,
  rectify_deadline: '' as string,
});
const rules: FormRules = {
  title: [{ required: true, message: '请填写隐患标题', trigger: 'blur' }, { max: 120, message: '最多 120 字', trigger: 'blur' }],
  level: [{ required: true, message: '请选择等级', trigger: 'change' }],
};
const canPickDept = computed(() => store.isAdmin);

function reset(): void {
  Object.assign(form, { title: '', description: '', location: '', level: 'medium', dept_id: null, rectifier_id: null, rectifier_name: '', rectify_deadline: '' });
}

async function submit(): Promise<void> {
  if (!(await formRef.value?.validate().catch(() => false))) return;
  saving.value = true;
  try {
    const h = await api.post<Hazard>('api/hazards', { ...form, rectify_deadline: form.rectify_deadline || null, dept_id: form.dept_id ?? undefined });
    ElMessage.success(`已上报：${h.no}`);
    emit('created', h);
    visible.value = false;
    reset();
  } finally {
    saving.value = false;
  }
}
</script>

<template>
  <el-dialog v-model="visible" title="上报隐患" width="620px" destroy-on-close @closed="reset">
    <el-form ref="formRef" :model="form" :rules="rules" label-width="96px">
      <el-form-item label="隐患标题" prop="title"><el-input v-model="form.title" maxlength="120" placeholder="一句话说清楚哪里有什么隐患" /></el-form-item>
      <el-form-item label="等级" prop="level">
        <el-radio-group v-model="form.level">
          <el-radio-button v-for="l in LEVELS" :key="l.value" :value="l.value">{{ l.label }}</el-radio-button>
        </el-radio-group>
      </el-form-item>
      <el-form-item label="位置"><el-input v-model="form.location" maxlength="120" placeholder="车间 / 区域 / 设备" /></el-form-item>
      <el-form-item label="详细描述"><el-input v-model="form.description" type="textarea" :rows="3" maxlength="2000" show-word-limit /></el-form-item>
      <el-form-item v-if="canPickDept" label="所属部门"><DeptPicker v-model="form.dept_id" placeholder="默认为上报人主部门" /></el-form-item>
      <el-form-item label="整改责任人">
        <UserPicker v-model="form.rectifier_id" placeholder="搜索姓名（可稍后指派）" @change="(us: PlatformUser[]) => (form.rectifier_name = us[0]?.display_name ?? '')" />
      </el-form-item>
      <el-form-item label="整改期限"><el-date-picker v-model="form.rectify_deadline" type="date" value-format="YYYY-MM-DD" placeholder="选择日期" style="width: 100%" /></el-form-item>
    </el-form>
    <template #footer>
      <el-button @click="visible = false">取消</el-button>
      <el-button type="primary" :loading="saving" @click="submit">提交上报</el-button>
    </template>
  </el-dialog>
</template>
