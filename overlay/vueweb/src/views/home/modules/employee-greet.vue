<script setup lang="ts">
import { computed } from 'vue';
import { useRouter } from 'vue-router';
import { ElButton } from 'element-plus';
import { useAuthStore } from '@/store/modules/auth';

/**
 * 员工首页顶部问候条（替代 AI 横幅：普通成员没有搭建权限，不放「一句话生成系统」）。
 * 一句话告诉他今天有几条待办，右侧两个快捷按钮：去处理待办 / 去填报（滚到「我的系统」）。
 */
defineOptions({ name: 'HomeEmployeeGreet' });

const props = defineProps<{ todoCount?: number | null }>();

const router = useRouter();
const authStore = useAuthStore();

const greeting = computed(() => {
  const h = new Date().getHours();
  if (h < 6) return '夜深了';
  if (h < 9) return '早上好';
  if (h < 12) return '上午好';
  if (h < 14) return '中午好';
  if (h < 18) return '下午好';
  return '晚上好';
});
const userName = computed(() => authStore.userInfo.displayName?.trim() || authStore.userInfo.userName || '');
const companyName = computed(() => authStore.userInfo.companyName || '');

const summary = computed(() => {
  const n = props.todoCount;
  if (n === null || n === undefined) return '正在查看你的待办…';
  if (n === 0) return '你的待办都处理完了，辛苦了。';
  return `你有 ${n} 条待办等你处理。`;
});

function goTodo() {
  router.push('/approval-app/todo');
}

function goSystems() {
  document.getElementById('home-systems')?.scrollIntoView({ behavior: 'smooth', block: 'start' });
}
</script>

<template>
  <section class="greet">
    <div class="greet__text">
      <h1 class="greet__hello">{{ greeting }}{{ userName ? `，${userName}` : '' }}</h1>
      <p class="greet__sub">
        <template v-if="companyName">{{ companyName }} · </template>
        <span>{{ summary }}</span>
      </p>
    </div>
    <div class="greet__actions">
      <ElButton type="primary" @click="goTodo">去处理待办</ElButton>
      <ElButton @click="goSystems">去填报</ElButton>
    </div>
  </section>
</template>

<style scoped lang="scss">
.greet {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 20px;
  flex-wrap: wrap;
  padding: 22px 28px;
  border-radius: 12px;
  border: 1px solid #e2e8f6;
  background: linear-gradient(115deg, #f3f6ff 0%, #eaefff 52%, #e4e9ff 100%);
  box-shadow: 0 2px 10px rgba(30, 41, 59, 0.04);

  &__hello {
    margin: 0;
    font-size: 20px;
    font-weight: 700;
    color: #1e1b4b;
  }

  &__sub {
    margin: 6px 0 0;
    font-size: 13px;
    color: #475569;
  }

  &__actions {
    display: flex;
    gap: 8px;
  }
}
</style>
