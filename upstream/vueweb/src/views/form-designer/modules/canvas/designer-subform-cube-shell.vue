<script setup lang="ts">
defineOptions({ name: 'DesignerSubformCubeShell' });

defineProps<{ enabled: boolean }>();
</script>

<template>
  <template v-if="!enabled">
    <slot />
    <slot name="footer" />
  </template>
  <div v-else class="cube-subform-column-preview cube-subform-layout-runtime">
    <div class="cube-subform-surface cube-subform-surface--flex">
      <div class="cube-subform-scroll">
        <slot />
      </div>
      <div v-if="$slots.footer" class="cube-subform-toolbar">
        <slot name="footer" />
      </div>
    </div>
  </div>
</template>
