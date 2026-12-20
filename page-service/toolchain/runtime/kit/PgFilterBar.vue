<template>
  <div class="pg-filter">
    <div class="pg-filter__items"><slot /></div>
    <div v-if="$slots.actions" class="pg-filter__actions"><slot name="actions" /></div>
  </div>
</template>

<script setup>
// 只有两个插槽：缺省的放筛选项，actions 放右边的按钮
</script>
