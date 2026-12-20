<script setup lang="ts">
defineOptions({ name: 'DesignerEmptyState' });

withDefaults(
  defineProps<{
    title?: string;
    description?: string;
    icon?: 'pointer' | 'canvas' | 'search' | 'chat' | 'tabs' | 'subform';
    compact?: boolean;
    bordered?: boolean;
  }>(),
  {
    title: '',
    description: '',
    icon: 'pointer',
    compact: false,
    bordered: false,
  },
);
</script>

<template>
  <div
    class="fd-empty-state"
    :class="{
      'fd-empty-state--compact': compact,
      'fd-empty-state--bordered': bordered,
    }"
  >
    <div class="fd-empty-state__icon" :class="`fd-empty-state__icon--${icon}`" aria-hidden="true">
      <template v-if="icon === 'pointer'">
        <span class="fd-empty-state__square" />
        <span class="fd-empty-state__pointer" />
      </template>
      <template v-else-if="icon === 'canvas'">
        <span class="fd-empty-state__canvas-grid" />
      </template>
      <template v-else-if="icon === 'search'">
        <span class="fd-empty-state__search-ring" />
        <span class="fd-empty-state__search-handle" />
      </template>
      <template v-else-if="icon === 'chat'">
        <span class="fd-empty-state__chat-bubble" />
      </template>
      <template v-else-if="icon === 'tabs'">
        <span class="fd-empty-state__tabs-bar" />
        <span class="fd-empty-state__tabs-body" />
      </template>
      <template v-else-if="icon === 'subform'">
        <span class="fd-empty-state__subform-row" />
        <span class="fd-empty-state__subform-row fd-empty-state__subform-row--dim" />
      </template>
    </div>
    <h4 v-if="title" class="fd-empty-state__title">{{ title }}</h4>
    <p v-if="description" class="fd-empty-state__desc">{{ description }}</p>
    <div v-if="$slots.default" class="fd-empty-state__content">
      <slot />
    </div>
    <div v-if="$slots.actions" class="fd-empty-state__actions">
      <slot name="actions" />
    </div>
  </div>
</template>

<style scoped lang="scss">
.fd-empty-state {
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: 10px;
  text-align: center;
  padding: 24px 20px;
}

.fd-empty-state--compact {
  padding: 16px 12px;
  gap: 8px;
}

.fd-empty-state--bordered {
  border: 1px dashed var(--fd-border-dashed, #cbd5e1);
  border-radius: var(--fd-radius-lg, 12px);
  background: rgb(255 255 255 / 72%);
}

.fd-empty-state__icon {
  width: 56px;
  height: 56px;
  border-radius: 50%;
  background: var(--fd-bg-muted, #f1f5f9);
  display: flex;
  align-items: center;
  justify-content: center;
  position: relative;
  flex-shrink: 0;
}

.fd-empty-state--compact .fd-empty-state__icon {
  width: 44px;
  height: 44px;
}

.fd-empty-state__title {
  margin: 0;
  font-size: var(--fd-font-lg, 14px);
  font-weight: 600;
  color: var(--fd-text-title, #1e293b);
  line-height: 1.4;
}

.fd-empty-state--compact .fd-empty-state__title {
  font-size: var(--fd-font-md, 13px);
}

.fd-empty-state__desc {
  margin: 0;
  max-width: 280px;
  font-size: var(--fd-font-md, 13px);
  line-height: 1.6;
  color: var(--fd-text-muted, #64748b);
}

.fd-empty-state--compact .fd-empty-state__desc {
  font-size: var(--fd-font-sm, 12px);
}

.fd-empty-state__content {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 6px;
}

.fd-empty-state__actions {
  display: flex;
  flex-wrap: wrap;
  justify-content: center;
  gap: 8px;
  margin-top: 2px;
}

/* pointer */
.fd-empty-state__square {
  width: 18px;
  height: 18px;
  border: 2px solid var(--fd-text-hint, #94a3b8);
  border-radius: 4px;
}

.fd-empty-state__pointer {
  position: absolute;
  right: 13px;
  bottom: 13px;
  width: 0;
  height: 0;
  border-left: 5px solid transparent;
  border-right: 5px solid transparent;
  border-top: 8px solid var(--fd-primary, #93c5fd);
  transform: rotate(-28deg);
}

/* canvas */
.fd-empty-state__canvas-grid {
  width: 22px;
  height: 18px;
  border: 2px solid #94a3b8;
  border-radius: 4px;
  background:
    linear-gradient(90deg, rgb(148 163 184 / 28%) 1px, transparent 1px) 0 0 / 8px 100%,
    linear-gradient(rgb(148 163 184 / 28%) 1px, transparent 1px) 0 0 / 100% 7px;
}

/* search */
.fd-empty-state__search-ring {
  width: 14px;
  height: 14px;
  border: 2px solid #94a3b8;
  border-radius: 50%;
}

.fd-empty-state__search-handle {
  position: absolute;
  right: 15px;
  bottom: 14px;
  width: 8px;
  height: 2px;
  border-radius: 2px;
  background: #94a3b8;
  transform: rotate(45deg);
}

/* chat */
.fd-empty-state__chat-bubble {
  width: 20px;
  height: 14px;
  border: 2px solid #94a3b8;
  border-radius: 8px 8px 8px 2px;
}

/* tabs */
.fd-empty-state__tabs-bar {
  position: absolute;
  top: 16px;
  left: 14px;
  width: 28px;
  height: 8px;
  border-radius: 4px 4px 0 0;
  border: 2px solid #94a3b8;
  border-bottom: none;
  background: #fff;
}

.fd-empty-state__tabs-body {
  width: 24px;
  height: 16px;
  margin-top: 8px;
  border: 2px solid #94a3b8;
  border-radius: 0 4px 4px;
}

/* subform */
.fd-empty-state__subform-row {
  width: 24px;
  height: 4px;
  border-radius: 2px;
  background: #94a3b8;
}

.fd-empty-state__subform-row--dim {
  width: 18px;
  opacity: 0.45;
  margin-top: 4px;
}
</style>
