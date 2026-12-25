<script setup lang="ts">
/** 照现在的套餐建不出来的几样，生成之前先说清楚；不拦着往下做 */
defineOptions({ name: 'AiStudioPlanNotes' });
defineProps<{ notes?: string[] }>();
</script>

<template>
  <div v-if="notes?.length" class="plan-notes">
    <p>照现在的套餐，下面这些可能建不出来，其余照常；升级后能再补上：</p>
    <ul>
      <li v-for="note in notes" :key="note">{{ note.replace(/^- /, '') }}</li>
    </ul>
  </div>
</template>

<style scoped lang="scss">
.plan-notes {
  margin-top: 8px;
  font-size: 12px;
  line-height: 1.6;
  color: var(--el-text-color-regular);

  p,
  ul {
    margin: 0;
  }

  ul {
    padding-left: 16px;
  }
}
</style>
