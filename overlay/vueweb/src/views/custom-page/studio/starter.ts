import type { CustomPageManifest } from '@/service/api/custom-page';

/**
 * 页面一版都没有时，「自己写」从这里起步：一份空的数据清单 + 一个只有标题的页面。
 * 这一份要过得了服务端的自检和编译（没有取数、没有外部地址）。
 */
export const STARTER_MANIFEST: CustomPageManifest = { sources: [] };

export function starterSource(title: string): string {
  const safe = (title || '未命名页面').replace(/[<>{}`\\]/g, '').slice(0, 40) || '未命名页面';
  return `<template>
  <PgPage title="${safe}">
    <PgCard title="从这里开始">
      <p class="hint">这是一个空白页面。先在「清单」里登记要读的表单或数据流，再回到这里用 useQuery 取数。</p>
    </PgCard>
  </PgPage>
</template>

<script setup>
// import { sdk, useQuery } from 'page-sdk';
// const { items, total, loading, error } = useQuery('数据源的名字', () => ({ page: 1 }));
</script>

<style scoped>
.hint {
  margin: 0;
  color: #566072;
  font-size: 14px;
  line-height: 1.7;
}
</style>
`;
}
