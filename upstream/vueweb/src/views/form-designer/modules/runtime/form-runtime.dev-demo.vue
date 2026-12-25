<script setup lang="ts">
/**
 * 阶段 3-C-1 本地验证组件（不接入业务页面）。
 * 可在开发时临时挂载到任意页面做 smoke test。
 */
import { ref } from 'vue';
import FormRuntime from './form-runtime.vue';
import { createDemoBasicFieldsModel, demoBasicFieldsSchema, demoFieldIds } from './dev-fixture';
import type { FormRuntimeMode } from './types';

defineOptions({ name: 'FormRuntimeDevDemo' });

const mode = ref<FormRuntimeMode>('create');
const model = ref(
  createDemoBasicFieldsModel({
    name: '张三',
    remark: '备注内容',
    amount: 10,
    eventTime: '2026-07-16 14:00:00',
    eventRange: ['2026-07-01', '2026-07-16'],
    status: 'option_1',
    category: 'option_2',
    tags: ['option_1', 'option_2'],
    skills: ['option_1', 'option_3'],
    content: '<p>内容</p>',
    file: [
      {
        name: 'demo.pdf',
        size: 1024,
        type: 'application/pdf',
        uid: 'u_demo_pdf',
      },
    ],
    image: [
      {
        name: 'a.png',
        size: 1024,
        type: 'image/png',
        uid: 'u_demo_png',
        url: '/xxx/a.png',
      },
    ],
    department: {
      id: '001',
      name: '研发部',
      path: '公司/研发部',
    },
    departments: [
      {
        id: '002',
        name: '测试部',
      },
    ],
    owner: {
      id: '001',
      name: '张三',
    },
    users: [
      {
        id: '002',
        name: '李四',
      },
    ],
    deptMember: null,
    serialNo: 'NO-202607001',
  }),
);
</script>

<template>
  <div class="form-runtime-dev-demo">
    <div class="form-runtime-dev-demo__toolbar">
      <span>模式：</span>
      <ElRadioGroup v-model="mode" size="small">
        <ElRadioButton value="create">create</ElRadioButton>
        <ElRadioButton value="edit">edit</ElRadioButton>
        <ElRadioButton value="view">view</ElRadioButton>
        <ElRadioButton value="preview">preview</ElRadioButton>
      </ElRadioGroup>
    </div>
    <FormRuntime v-model="model" :schema="demoBasicFieldsSchema" :mode="mode" />
    <pre class="form-runtime-dev-demo__model">{{ JSON.stringify(model, null, 2) }}</pre>
    <p class="form-runtime-dev-demo__hint">
      模型键为 field.id，共 {{ Object.keys(demoFieldIds).length }} 个字段。
    </p>
  </div>
</template>

<style scoped lang="scss">
.form-runtime-dev-demo {
  display: flex;
  flex-direction: column;
  gap: 12px;
  max-width: 640px;
  padding: 16px;
}

.form-runtime-dev-demo__toolbar {
  display: flex;
  gap: 8px;
  align-items: center;
}

.form-runtime-dev-demo__model {
  margin: 0;
  padding: 12px;
  font-size: 12px;
  background: var(--el-fill-color-light);
  border-radius: 6px;
}

.form-runtime-dev-demo__hint {
  margin: 0;
  font-size: 12px;
  color: var(--el-text-color-secondary);
}
</style>
