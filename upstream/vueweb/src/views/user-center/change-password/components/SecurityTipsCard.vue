<script setup lang="ts">
import { CircleCheckFilled, InfoFilled, Lock, User } from '@element-plus/icons-vue';

defineOptions({ name: 'SecurityTipsCard' });

const tips = [
  {
    icon: User,
    text: '不要使用生日、手机号等与账号相关的信息作为密码',
  },
  {
    icon: Lock,
    text: '必须同时包含字母和数字，不能用 123456、abc123、password 这类简单密码', // jdy2-f2: tips
  },
  {
    icon: CircleCheckFilled,
    text: '建议定期更换密码，提升账号安全性',
  },
];
</script>

<template>
  <section class="security-tips-card">
    <header class="security-tips-card__header">
      <ElIcon class="security-tips-card__header-icon"><InfoFilled /></ElIcon>
      <span class="security-tips-card__header-title">密码安全提示</span>
    </header>

    <div class="security-tips-card__grid">
      <article v-for="(item, index) in tips" :key="index" class="security-tips-card__item">
        <span class="security-tips-card__icon-wrap">
          <ElIcon class="security-tips-card__icon"><component :is="item.icon" /></ElIcon>
        </span>
        <p class="security-tips-card__text">{{ item.text }}</p>
      </article>
    </div>
  </section>
</template>

<style scoped lang="scss">
.security-tips-card {
  flex-shrink: 0;
  width: 100%;
  padding: 12px 24px;
  background: #f0f7ff;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 8px;
}

.security-tips-card__header {
  display: flex;
  gap: 6px;
  align-items: center;
  margin-bottom: 8px;
}

.security-tips-card__header-icon {
  font-size: 16px;
  color: #2f6bff;
}

.security-tips-card__header-title {
  font-size: 14px;
  font-weight: 600;
  line-height: 1.4;
  color: var(--el-text-color-primary);
}

.security-tips-card__grid {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: 0;
}

.security-tips-card__item {
  display: flex;
  gap: 2%;
  align-items: center;
  min-width: 0;
  padding: 0 2.08%;
}

.security-tips-card__item:not(:last-child) {
  border-right: 1px solid #dbeafe;
}

.security-tips-card__icon-wrap {
  display: flex;
  flex-shrink: 0;
  align-items: center;
  justify-content: center;
  width: 26px;
  height: 26px;
  color: #2f6bff;
  background: rgb(255 255 255 / 80%);
  border-radius: 6px;
}

.security-tips-card__icon {
  font-size: 16px;
}

.security-tips-card__text {
  margin: 0;
  font-size: 12px;
  line-height: 1.4;
  color: #595959;
}

@media (max-width: 960px) {
  .security-tips-card__grid {
    grid-template-columns: 1fr;
    gap: 12px;
  }

  .security-tips-card__item {
    padding: 0;
  }

  .security-tips-card__item:not(:last-child) {
    padding-bottom: 12px;
    border-right: none;
    border-bottom: 1px solid #dbeafe;
  }
}
</style>
