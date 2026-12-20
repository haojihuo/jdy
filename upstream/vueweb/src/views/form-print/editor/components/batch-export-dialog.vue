<script setup lang="ts">
import { computed, ref } from 'vue';
import { ElMessage } from 'element-plus';
import { Document, Download } from '@element-plus/icons-vue';
import StandardDialog from '@/components/common/standard-dialog.vue';
import { exportBatchPdf } from '@/views/form-print/service/print-template';

defineOptions({ name: 'BatchExportDialog' });

const props = defineProps<{
  templateId: number | null;
  templateName: string;
  systemId?: number;
}>();

const visible = defineModel<boolean>({ required: true });
const exporting = ref(false);
const jsonText = ref('');

const isValid = computed(() => {
  if (!jsonText.value.trim()) return false;
  try {
    const arr = JSON.parse(jsonText.value);
    return Array.isArray(arr) && arr.length > 0 && arr.length <= 50;
  } catch {
    return false;
  }
});

const instanceCount = computed(() => {
  try {
    const arr = JSON.parse(jsonText.value);
    return Array.isArray(arr) ? arr.length : 0;
  } catch {
    return 0;
  }
});

function setSampleData(): void {
  const sample = [
    {
      root_values: {
        order_no: 'PO-2024-001',
        supplier: '示例供应商A',
        order_date: '2024-01-15',
        total_amount: 12500,
      },
      subform_values: {
        items: [
          { item_name: '商品A', qty: 10, unit_price: 500, amount: 5000 },
          { item_name: '商品B', qty: 5, unit_price: 800, amount: 4000 },
        ],
      },
    },
    {
      root_values: {
        order_no: 'PO-2024-002',
        supplier: '示例供应商B',
        order_date: '2024-02-20',
        total_amount: 8800,
      },
      subform_values: {
        items: [
          { item_name: '商品C', qty: 20, unit_price: 200, amount: 4000 },
          { item_name: '商品D', qty: 8, unit_price: 600, amount: 4800 },
        ],
      },
    },
  ];
  jsonText.value = JSON.stringify(sample, null, 2);
}

async function onExport(): Promise<void> {
  if (!props.templateId) {
    ElMessage.warning('请先保存模板');
    return;
  }
  if (!isValid.value) {
    ElMessage.warning('请输入有效的 JSON 数组（1-50 条）');
    return;
  }

  exporting.value = true;
  try {
    const instances = JSON.parse(jsonText.value);
    const blob = await exportBatchPdf(props.templateId, { instances }, props.systemId);
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = `${props.templateName || '批量导出'}_batch.pdf`;
    a.click();
    URL.revokeObjectURL(url);
    ElMessage.success(`已导出 ${instances.length} 条`);
  } catch (e: any) {
    console.error('Batch export failed:', e);
    ElMessage.error(`批量导出失败：${e?.message || '未知错误'}`);
  } finally {
    exporting.value = false;
  }
}
</script>

<template>
  <StandardDialog v-model="visible" title="批量导出 PDF" width="720px" :show-fullscreen="false">
    <div class="batch-export-body">
      <div class="batch-export-hint">
        <p>
          请输入 instance_data JSON 数组（最多 50 条）。每条记录包含
          <code>root_values</code>
          和
          <code>subform_values</code>
          。
        </p>
        <ElButton size="small" :icon="Document" @click="setSampleData">填入示例数据</ElButton>
      </div>

      <ElInput
        v-model="jsonText"
        type="textarea"
        :rows="16"
        placeholder='[{ "root_values": {...}, "subform_values": {...} }, ...]'
        class="batch-json-input"
      />

      <div class="batch-export-footer">
        <span class="batch-count" :class="{ 'batch-count--invalid': instanceCount > 50 }">
          {{ instanceCount }} 条记录
        </span>
        <ElButton @click="visible = false">取消</ElButton>
        <ElButton
          type="primary"
          :icon="Download"
          :loading="exporting"
          :disabled="!isValid"
          @click="onExport"
        >
          导出 PDF
        </ElButton>
      </div>
    </div>
  </StandardDialog>
</template>

<style scoped lang="scss">
.batch-export-body {
  display: flex;
  flex-direction: column;
  gap: 12px;
}
.batch-export-hint {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  font-size: 13px;
  color: #666;
  code {
    background: #f5f5f5;
    padding: 1px 4px;
    border-radius: 3px;
    font-family: monospace;
  }
}
.batch-json-input {
  font-family: 'Courier New', monospace;
  font-size: 12px;
}
.batch-export-footer {
  display: flex;
  align-items: center;
  justify-content: flex-end;
  gap: 12px;
  margin-top: 4px;
}
.batch-count {
  font-size: 13px;
  color: #666;
  margin-right: auto;
}
.batch-count--invalid {
  color: #f56c6c;
  font-weight: bold;
}
</style>
