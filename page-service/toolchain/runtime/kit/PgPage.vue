<template>
  <div class="pg-page">
    <div v-if="title || $slots.actions" class="pg-page__head">
      <div class="pg-page__titles">
        <h1 v-if="title" class="pg-page__title">{{ title }}</h1>
        <p v-if="subtitle" class="pg-page__sub">{{ subtitle }}</p>
      </div>
      <div v-if="$slots.actions" class="pg-page__actions"><slot name="actions" /></div>
    </div>
    <div class="pg-page__body"><slot /></div>
  </div>
</template>

<script setup>
defineProps({
  title: { type: String, default: '' },
  subtitle: { type: String, default: '' },
});
</script>
