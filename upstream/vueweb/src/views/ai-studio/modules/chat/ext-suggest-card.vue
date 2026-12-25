<script setup lang="ts">
import { computed } from 'vue';
import { useRouter } from 'vue-router';
import { ElButton } from 'element-plus';
import type { AiStudioExtSuggest, AiStudioExtSuggestItem } from '@/service/api/ai-studio';
import CardShell from './card-shell.vue';

/**
 * 搭完系统后「可以加的扩展」（契约 product/76 第 6 节，样子见 73 设计图右侧第 2 个画面）。
 *
 * 只问，不替人加：点「加上」才加，点「不用」这套系统不再提。
 */
defineOptions({ name: 'AiStudioExtSuggestCard' });

const props = defineProps<{ suggest: AiStudioExtSuggest; busy: boolean }>();
const emit = defineEmits<{ accept: [item: AiStudioExtSuggestItem]; dismiss: [item: AiStudioExtSuggestItem] }>();

const router = useRouter();
const needConsent = computed(() => props.suggest.items.some((i) => !i.consent_ok));

function detail(item: AiStudioExtSuggestItem): string {
  const names = item.fills.slice(0, 3).map((t) => `「${t}」`).join('');
  const what = item.fills.length > 3 ? `拍照自动填 ${item.fills.length} 项，有${names}等` : `拍照自动填${names}`;
  const photo = item.new_photo ? '；表里会多一个照片项' : '';
  const price = item.price.points === null ? '按用量扣点' : `填表的人用一次约 ${item.price.points} 点`;
  return `${what}${photo}。${price}，识别结果要核对后才写进去。`;
}

function openConsent() {
  window.open(router.resolve({ name: 'ai-tools' as never }).href, '_blank', 'noopener');
}
</script>

<template>
  <CardShell title="配上扩展会更省事" meta="要不要加由您定，不点就不加">
    <article v-for="item in suggest.items" :key="item.key" class="ext-item">
      <div class="ext-item__text">
        <strong>{{ item.form_name }}：{{ item.name }}</strong>
        <p>{{ detail(item) }}</p>
        <p v-if="!item.tool_id" class="ext-item__hint">第一次用，要先拿一张照片试一次，试好了再加。</p>
      </div>
      <div class="ext-item__acts">
        <ElButton size="small" :disabled="busy" :aria-label="`${item.form_name}不用${item.name}`" @click="emit('dismiss', item)">不用</ElButton>
        <ElButton size="small" type="primary" :disabled="busy" :aria-label="`给${item.form_name}加上${item.name}`" @click="emit('accept', item)">加上</ElButton>
      </div>
    </article>
    <p v-if="needConsent" class="ext-item__consent">
      要先由企业超级管理员同意把照片发给识别服务。
      <ElButton v-if="router.hasRoute('ai-tools')" size="small" text type="primary" @click="openConsent">去看授权</ElButton>
    </p>
    <p v-if="suggest.total > suggest.items.length" class="ext-item__hint">处理完这几条，还有 {{ suggest.total - suggest.items.length }} 条。</p>
  </CardShell>
</template>

<style scoped lang="scss">
.ext-item {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px 12px;
  padding: 10px 12px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 8px;

  & + & {
    margin-top: 8px;
  }

  strong {
    font-weight: 600;
    color: var(--el-text-color-primary);
  }

  p {
    margin: 2px 0 0;
    font-size: 12px;
    color: var(--el-text-color-secondary);
  }
}

.ext-item__text {
  flex: 1 1 200px;
  min-width: 0;
  overflow-wrap: anywhere;
}

.ext-item__acts {
  display: flex;
  gap: 8px;
  margin-left: auto;

  :deep(.el-button + .el-button) {
    margin-left: 0;
  }
}

.ext-item__hint,
.ext-item__consent {
  margin: 8px 0 0;
  font-size: 12px;
  color: var(--el-text-color-secondary);
}

.ext-item__consent {
  color: var(--el-color-warning-dark-2);
}
</style>
