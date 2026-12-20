<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { ElButton, ElDescriptions, ElDescriptionsItem } from 'element-plus';
import { View } from '@element-plus/icons-vue';
import PrintPreviewDialog from '@/views/form-print/editor/components/print-preview-dialog.vue';
import { normalizePrintTemplate } from '../definition-normalize';

/**
 * 只读打印模板预览：复用上游 PrintPreviewDialog（编辑器里的「模板预览」），空数据 + emptyAsPlaceholder（字段显示 {{标签}}），
 * 不传 instanceData（不取任何真实单据）、不给 previewDataSource（不出「近期单据 / 演示数据」切换）、templateId=null。
 * 弹窗挂 .cc-readonly-print：头部「浏览器打印 / 导出 PDF」按钮用样式隐藏，只留全屏和关闭。没有任何编辑 / 保存入口。
 */
defineOptions({ name: 'CustomerCenterReadonlyPrintView' });

const props = defineProps<{ payload: unknown; name: string }>();

const tpl = computed(() => normalizePrintTemplate(props.payload));
const visible = ref(false);

onMounted(() => {
  visible.value = true;
});
</script>

<template>
  <div data-readonly-viewer="print">
    <ElDescriptions :column="3" border size="small" class="mb-12px">
      <ElDescriptionsItem label="模板">{{ name }}</ElDescriptionsItem>
      <ElDescriptionsItem label="纸张">{{ tpl.data.paper.type }} · {{ tpl.data.paper.orientation === 'landscape' ? '横向' : '纵向' }}</ElDescriptionsItem>
      <ElDescriptionsItem label="网格">{{ tpl.data.cells.length }} 行 × {{ tpl.data.colWidths.length }} 列</ElDescriptionsItem>
    </ElDescriptions>
    <ElButton type="primary" :icon="View" @click="visible = true">打开打印预览（空数据）</ElButton>
    <PrintPreviewDialog
      v-model="visible"
      class="cc-readonly-print"
      dialog-title="打印模板预览（只读，空数据）"
      :template-data="tpl.data"
      :template-name="name"
      :template-id="null"
      :fields="tpl.fields"
      :instance-data="null"
      :empty-as-placeholder="true"
    />
  </div>
</template>
