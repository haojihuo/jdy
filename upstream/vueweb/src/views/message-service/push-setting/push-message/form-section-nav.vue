<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref, watch } from 'vue';

defineOptions({ name: 'PushMessageFormSectionNav' });

export interface FormSectionNavItem {
  id: string;
  label: string;
  step?: number;
}

const props = defineProps<{
  sections: FormSectionNavItem[];
  scrollRoot: HTMLElement | null;
}>();

const activeSectionId = ref('');

let observer: IntersectionObserver | null = null;

function scrollToSection(sectionId: string) {
  const root = props.scrollRoot;
  if (!root) return;

  const target = root.querySelector<HTMLElement>(`#${sectionId}`);
  if (!target) return;

  const rootRect = root.getBoundingClientRect();
  const targetRect = target.getBoundingClientRect();
  const offset = targetRect.top - rootRect.top + root.scrollTop - 12;
  root.scrollTo({ top: Math.max(0, offset), behavior: 'smooth' });
  activeSectionId.value = sectionId;
}

function setupObserver() {
  observer?.disconnect();
  observer = null;

  const root = props.scrollRoot;
  if (!root || !props.sections.length) return;

  observer = new IntersectionObserver(
    (entries) => {
      const visible = entries
        .filter((entry) => entry.isIntersecting)
        .sort((a, b) => b.intersectionRatio - a.intersectionRatio);
      if (visible[0]?.target?.id) {
        activeSectionId.value = visible[0].target.id;
      }
    },
    {
      root,
      rootMargin: '-8% 0px -68% 0px',
      threshold: [0, 0.2, 0.45, 0.7],
    },
  );

  props.sections.forEach((section) => {
    const element = root.querySelector(`#${section.id}`);
    if (element) observer?.observe(element);
  });

  activeSectionId.value = props.sections[0]?.id ?? '';
}

onMounted(setupObserver);

watch(
  () => [props.scrollRoot, props.sections] as const,
  () => setupObserver(),
);

onBeforeUnmount(() => {
  observer?.disconnect();
});
</script>

<template>
  <aside class="message-push-section-nav" aria-label="表单分区导航">
    <nav class="message-push-section-nav__list">
      <button
        v-for="(section, index) in sections"
        :key="section.id"
        type="button"
        class="message-push-section-nav__item"
        :class="{ 'is-active': activeSectionId === section.id }"
        @click="scrollToSection(section.id)"
      >
        <span class="message-push-section-nav__rail" aria-hidden="true">
          <span class="message-push-section-nav__dot">{{ section.step ?? index + 1 }}</span>
          <span v-if="index < sections.length - 1" class="message-push-section-nav__line" />
        </span>
        <span class="message-push-section-nav__label">{{ section.label }}</span>
      </button>
    </nav>
  </aside>
</template>

<style scoped lang="scss">
.message-push-section-nav {
  flex-shrink: 0;
  width: 118px;
  padding: 14px 8px 14px 10px;
  border-right: 1px solid #eef0f4;
  background: #fff;
}

.message-push-section-nav__list {
  display: flex;
  flex-direction: column;
  gap: 2px;
}

.message-push-section-nav__item {
  display: flex;
  align-items: flex-start;
  gap: 8px;
  width: 100%;
  padding: 6px 4px;
  border: none;
  border-radius: 6px;
  color: #667085;
  font-size: 12px;
  line-height: 18px;
  text-align: left;
  background: transparent;
  cursor: pointer;
  transition:
    color 0.15s ease,
    background 0.15s ease;

  &:hover {
    color: #3370ff;
    background: #f8fbff;
  }

  &.is-active {
    color: #1687ff;
    font-weight: 600;
    background: #f5f9ff;

    .message-push-section-nav__dot {
      color: #fff;
      background: #1687ff;
      box-shadow: 0 0 0 3px rgb(22 135 255 / 12%);
    }

    .message-push-section-nav__line {
      background: #c6e0ff;
    }
  }
}

.message-push-section-nav__rail {
  display: flex;
  flex-shrink: 0;
  flex-direction: column;
  align-items: center;
  width: 22px;
}

.message-push-section-nav__dot {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 22px;
  height: 22px;
  border-radius: 50%;
  color: #909399;
  font-size: 11px;
  font-weight: 600;
  line-height: 1;
  background: #eef0f4;
  transition:
    color 0.15s ease,
    background 0.15s ease,
    box-shadow 0.15s ease;
}

.message-push-section-nav__line {
  width: 2px;
  height: 14px;
  margin: 3px 0;
  border-radius: 1px;
  background: #e4e7ed;
}

.message-push-section-nav__label {
  flex: 1;
  padding-top: 2px;
  white-space: nowrap;
}
</style>
