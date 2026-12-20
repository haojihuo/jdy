<script setup lang="ts">
import { createTextVNode, defineComponent } from 'vue';
import { ElMessage, ElMessageBox, ElNotification } from 'element-plus';
import { DepartmentPicker } from '@/features/department-picker';
import { MemberPicker } from '@/features/member-picker';

defineOptions({ name: 'AppProvider' });

const ContextHolder = defineComponent({
  name: 'ContextHolder',
  setup() {
    function register() {
      window.$notification = ElNotification;
      window.$messageBox = ElMessageBox;
      window.$message = ElMessage;
    }

    register();

    return () => createTextVNode();
  },
});
</script>

<template>
  <div class="h-full">
    <ContextHolder />
    <MemberPicker />
    <DepartmentPicker />
    <slot></slot>
  </div>
</template>

<style scoped></style>
