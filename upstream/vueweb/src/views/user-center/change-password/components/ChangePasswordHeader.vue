<script setup lang="ts">
import passwordSecurityIcon from '@/assets/imgs/password-security.png';

defineOptions({ name: 'ChangePasswordHeader' });
</script>

<template>
  <header class="change-password-hero">
    <div class="change-password-hero__text">
      <h1 class="change-password-hero__title">修改密码</h1>
      <p class="change-password-hero__subtitle">用于账号安全验证与密码更新</p>
    </div>

    <img
      :src="passwordSecurityIcon"
      alt=""
      class="change-password-hero__art"
      aria-hidden="true"
      decoding="sync"
      draggable="false"
    />
  </header>
</template>

<style scoped lang="scss">
.change-password-hero {
  display: flex;
  gap: 24px;
  align-items: center;
  justify-content: space-between;
  min-height: 96px;
  padding-bottom: 15px;
  margin-bottom: 44px;
  border-bottom: 1px solid #ebeef5;
}

.change-password-hero__text {
  min-width: 0;
}

.change-password-hero__title {
  margin: 0;
  font-size: 20px;
  font-weight: 600;
  line-height: 1.35;
  color: var(--el-text-color-primary);
}

.change-password-hero__subtitle {
  margin: 8px 0 0;
  font-size: 14px;
  line-height: 1.5;
  color: #8c8c8c;
}

.change-password-hero__art {
  display: block;
  flex-shrink: 0;
  width: 168px;
  height: auto;
  max-height: 120px;
  object-fit: contain;
  pointer-events: none;
  user-select: none;
  -webkit-user-drag: none;
  filter: none;
  opacity: 1;
  transform: none;
  backface-visibility: visible;
  image-rendering: auto;
}

@media (max-width: 768px) {
  .change-password-hero__art {
    display: none;
  }
}
</style>
