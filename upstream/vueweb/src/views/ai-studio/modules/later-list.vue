<script setup lang="ts">
import { computed, ref } from 'vue';
import { ElIcon } from 'element-plus';
import { ArrowRight, Check, Plus } from '@element-plus/icons-vue';
import type { AiLaterModule } from '@/service/api/ai-studio';
import { laterCount } from './outline-extra';

/**
 * 「还有 55 项可以继续加」。平时只占一行，点开才看清单；
 * 点某一项只是把话接到输入框里，发不发、加几项由用户自己定。
 */
defineOptions({ name: 'AiStudioLaterList' });

const props = defineProps<{ later?: AiLaterModule[] | null }>();
const emit = defineEmits<{ add: [name: string] }>();

const count = computed(() => laterCount(props.later));
const open = ref(false);
/** 刚点过的打个勾，免得同一项接进去两遍；收起再打开就重新算 */
const picked = ref(new Set<string>());

function toggle() {
  open.value = !open.value;
  picked.value = new Set();
}

function add(name: string) {
  if (picked.value.has(name)) return;
  picked.value = new Set([...picked.value, name]);
  emit('add', name);
}
</script>

<template>
  <div v-if="count" class="later">
    <button type="button" class="later__head" :aria-expanded="open" @click="toggle">
      还有 {{ count }} 项可以继续加
      <ElIcon :size="12" class="later__more" :class="{ 'is-open': open }"><ArrowRight /></ElIcon>
    </button>
    <div v-if="open" class="later__body">
      <p class="later__tip">点一下会写到输入框里，发送后才会加。</p>
      <section v-for="group in later" :key="group.module">
        <div class="later__module">{{ group.name }}</div>
        <button
          v-for="form in group.forms"
          :key="form.name"
          type="button"
          class="later__item"
          :class="{ 'is-picked': picked.has(form.name) }"
          :title="form.purpose"
          @click="add(form.name)"
        >
          <ElIcon :size="12"><component :is="picked.has(form.name) ? Check : Plus" /></ElIcon>
          {{ form.name }}
        </button>
      </section>
    </div>
  </div>
</template>

<style scoped lang="scss">
.later {
  font-size: 13px;
  line-height: 1.6;
}

.later__head {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  padding: 0;
  border: 0;
  background: none;
  color: var(--el-color-primary);
  font: inherit;
  cursor: pointer;
}

.later__more {
  transition: transform 0.15s;

  &.is-open {
    transform: rotate(90deg);
  }
}

.later__body {
  overflow-y: auto;
  max-height: 260px;
  margin-top: 6px;
  scrollbar-width: thin;
}

.later__tip {
  margin: 0;
  font-size: 12px;
  color: var(--el-text-color-secondary);
}

.later__module {
  margin: 8px 0 4px;
  font-size: 12px;
  color: var(--el-text-color-secondary);
}

.later__item {
  display: inline-flex;
  max-width: 100%;
  align-items: center;
  gap: 4px;
  margin: 0 6px 6px 0;
  padding: 2px 8px;
  border: 1px solid var(--el-border-color);
  border-radius: 6px;
  background: var(--el-bg-color);
  color: var(--el-text-color-regular);
  font-size: 12px;
  line-height: 1.6;
  text-align: left;
  cursor: pointer;

  &:hover {
    border-color: var(--el-color-primary-light-5);
    color: var(--el-color-primary);
  }

  &.is-picked {
    border-color: transparent;
    background: var(--el-fill-color-light);
    color: var(--el-text-color-secondary);
    cursor: default;
  }
}
</style>
