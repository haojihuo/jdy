<script setup lang="ts">
import type { Component } from 'vue';
import { CircleCheckFilled, Edit } from '@element-plus/icons-vue';
import Jdy2EditName from './jdy2-edit-name.vue'; // jdy2-f2: edit name import

defineOptions({ name: 'ProfileHeader' });

interface ProfileMetaItem {
  icon: Component;
  label: string;
  value: string;
}

defineProps<{
  avatar: string;
  name: string;
  role: string;
  meta: ProfileMetaItem[];
}>();

const emit = defineEmits<{
  'edit-avatar': [];
}>();
</script>

<template>
  <header class="profile-hero card-wrapper">
    <div class="profile-hero__inner">
      <div class="profile-hero__main">
        <div class="profile-hero__avatar-wrap">
          <button
            type="button"
            class="profile-hero__avatar-trigger"
            aria-label="修改头像"
            @click="emit('edit-avatar')"
          >
            <div class="profile-hero__avatar">
              <img :src="avatar" alt="个人头像" class="profile-hero__avatar-img" />
              <div class="profile-hero__avatar-mask">
                <ElIcon class="profile-hero__avatar-mask-icon" :size="18"><Edit /></ElIcon>
                <span class="profile-hero__avatar-mask-text">修改头像</span>
              </div>
            </div>
          </button>

          <div class="profile-hero__avatar-bubble" aria-hidden="true">点击修改头像</div>
        </div>

        <div class="profile-hero__summary">
          <div class="profile-hero__name-row">
            <h1 class="profile-hero__name">{{ name }}</h1>
            <span class="profile-hero__tag">{{ role }}</span>
            <Jdy2EditName :name="name" data-jdy2="jdy2-f2: edit name button" />
          </div>

          <ul class="profile-hero__meta">
            <li v-for="item in meta" :key="item.label" class="profile-hero__meta-item">
              <ElIcon class="profile-hero__meta-icon"><component :is="item.icon" /></ElIcon>
              <span>{{ item.label }}：{{ item.value }}</span>
            </li>
          </ul>
        </div>
      </div>

      <div class="profile-hero__decoration" aria-hidden="true">
        <div class="profile-hero__scene">
          <div class="profile-hero__scene-glow" />
          <div class="profile-hero__scene-card">
            <div class="profile-hero__scene-chip" />
            <div class="profile-hero__scene-line profile-hero__scene-line--lg" />
            <div class="profile-hero__scene-line profile-hero__scene-line--md" />
          </div>
          <div class="profile-hero__scene-shield">
            <ElIcon :size="22"><CircleCheckFilled /></ElIcon>
          </div>
          <div class="profile-hero__scene-base" />
        </div>
      </div>
    </div>
  </header>
</template>

<style scoped lang="scss">
.profile-hero {
  flex-shrink: 0;
  overflow: visible;
  background: linear-gradient(135deg, #edf5ff 0%, #f7fbff 48%, #eef6ff 100%);
  border: 1px solid #dbeafe;
}

.profile-hero__inner {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 24px;
  padding: 28px 32px;
}

.profile-hero__main {
  display: flex;
  gap: 24px;
  align-items: flex-start;
  min-width: 0;
  flex: 1;
}

.profile-hero__avatar-wrap {
  position: relative;
  flex-shrink: 0;
  width: 96px;
  padding-bottom: 30px;
}

.profile-hero__avatar-bubble {
  position: absolute;
  bottom: 0;
  left: 50%;
  z-index: 2;
  padding: 5px 10px;
  font-size: 12px;
  line-height: 1.4;
  color: #606266;
  white-space: nowrap;
  pointer-events: none;
  background: #fff;
  border: 1px solid #e4e7ed;
  border-radius: 6px;
  box-shadow: 0 4px 12px rgb(15 23 42 / 10%);
  transform: translateX(-50%);

  &::before {
    position: absolute;
    top: -5px;
    left: 50%;
    border-color: transparent transparent #e4e7ed;
    border-style: solid;
    border-width: 0 5px 5px;
    content: '';
    transform: translateX(-50%);
  }

  &::after {
    position: absolute;
    top: -4px;
    left: 50%;
    border-color: transparent transparent #fff;
    border-style: solid;
    border-width: 0 4px 4px;
    content: '';
    transform: translateX(-50%);
  }
}

.profile-hero__avatar-trigger {
  display: block;
  padding: 0;
  cursor: pointer;
  background: none;
  border: none;
  border-radius: 50%;
}

.profile-hero__avatar {
  position: relative;
  width: 96px;
  height: 96px;
  overflow: hidden;
  border: 4px solid #fff;
  border-radius: 50%;
  background: #fff;
  box-shadow: 0 8px 24px rgb(64 158 255 / 14%);
  transition:
    box-shadow 0.25s ease,
    transform 0.25s ease;
}

.profile-hero__avatar-wrap:hover .profile-hero__avatar,
.profile-hero__avatar-trigger:focus-visible .profile-hero__avatar {
  box-shadow:
    0 0 0 3px rgb(47 107 255 / 28%),
    0 8px 28px rgb(47 107 255 / 22%);
  transform: translateY(-1px);
}

.profile-hero__avatar-img {
  width: 100%;
  height: 100%;
  object-fit: cover;
  transition: transform 0.25s ease;
}

.profile-hero__avatar-wrap:hover .profile-hero__avatar-img {
  transform: scale(1.03);
}

.profile-hero__avatar-mask {
  position: absolute;
  inset: 0;
  display: flex;
  flex-direction: column;
  gap: 4px;
  align-items: center;
  justify-content: center;
  color: #fff;
  background: linear-gradient(180deg, rgb(0 0 0 / 24%) 0%, rgb(0 0 0 / 36%) 100%);
  opacity: 0;
  backdrop-filter: blur(2px);
  transition: opacity 0.25s ease;
}

.profile-hero__avatar-wrap:hover .profile-hero__avatar-mask,
.profile-hero__avatar-trigger:focus-visible .profile-hero__avatar-mask {
  opacity: 1;
}

.profile-hero__avatar-mask-icon {
  font-size: 18px;
}

.profile-hero__avatar-mask-text {
  font-size: 12px;
  font-weight: 500;
  line-height: 1.2;
}

.profile-hero__summary {
  min-width: 0;
  padding-top: 4px;
}

.profile-hero__name-row {
  display: flex;
  flex-wrap: wrap;
  gap: 12px;
  align-items: center;
}

.profile-hero__name {
  margin: 0;
  font-size: 28px;
  font-weight: 600;
  line-height: 1.2;
  color: var(--el-text-color-primary);
}

.profile-hero__tag {
  display: inline-flex;
  align-items: center;
  height: 24px;
  padding: 0 10px;
  font-size: 12px;
  font-weight: 500;
  color: var(--el-color-primary);
  background: rgb(64 158 255 / 10%);
  border: 1px solid rgb(64 158 255 / 16%);
  border-radius: 999px;
}

.profile-hero__meta {
  display: flex;
  flex-direction: column;
  gap: 10px;
  padding: 0;
  margin: 16px 0 0;
  list-style: none;
}

.profile-hero__meta-item {
  display: flex;
  gap: 8px;
  align-items: center;
  font-size: 14px;
  line-height: 1.5;
  color: var(--el-text-color-regular);
}

.profile-hero__meta-icon {
  flex-shrink: 0;
  font-size: 16px;
  color: var(--el-text-color-secondary);
}

.profile-hero__decoration {
  flex-shrink: 0;
  width: 220px;
  height: 160px;
}

.profile-hero__scene {
  position: relative;
  width: 100%;
  height: 100%;
}

.profile-hero__scene-glow {
  position: absolute;
  top: 10px;
  left: 50%;
  width: 130px;
  height: 130px;
  background: radial-gradient(circle, rgb(64 158 255 / 16%) 0%, rgb(64 158 255 / 0%) 70%);
  border-radius: 50%;
  transform: translateX(-50%);
}

.profile-hero__scene-card {
  position: absolute;
  top: 20px;
  left: 42%;
  z-index: 1;
  width: 110px;
  height: 72px;
  padding: 12px;
  background: linear-gradient(145deg, #ffffff 0%, #edf5ff 100%);
  border: 1px solid rgb(255 255 255 / 80%);
  border-radius: 12px;
  box-shadow: 0 14px 28px rgb(64 158 255 / 16%);
  transform: translateX(-50%) rotate(-8deg);
}

.profile-hero__scene-chip {
  width: 22px;
  height: 14px;
  margin-bottom: 10px;
  background: linear-gradient(135deg, #ffd666 0%, #f5a623 100%);
  border-radius: 3px;
}

.profile-hero__scene-line {
  height: 6px;
  margin-bottom: 6px;
  background: rgb(64 158 255 / 12%);
  border-radius: 999px;

  &--lg {
    width: 72%;
  }

  &--md {
    width: 52%;
    margin-bottom: 0;
  }
}

.profile-hero__scene-shield {
  position: absolute;
  top: 36px;
  right: 18px;
  z-index: 2;
  display: flex;
  align-items: center;
  justify-content: center;
  width: 44px;
  height: 44px;
  color: #fff;
  background: linear-gradient(145deg, #60a5fa 0%, #3b82f6 100%);
  border-radius: 12px;
  box-shadow: 0 10px 20px rgb(59 130 246 / 28%);
  transform: rotate(8deg);
}

.profile-hero__scene-base {
  position: absolute;
  bottom: 6px;
  left: 50%;
  width: 96px;
  height: 16px;
  background: linear-gradient(180deg, #dbeafe 0%, #bfdbfe 100%);
  border-radius: 50%;
  box-shadow: 0 6px 16px rgb(64 158 255 / 14%);
  transform: translateX(-50%);
}

@media (max-width: 960px) {
  .profile-hero__inner {
    padding: 24px 20px;
  }

  .profile-hero__decoration {
    display: none;
  }
}

@media (max-width: 640px) {
  .profile-hero__main {
    flex-direction: column;
    align-items: center;
    text-align: center;
  }

  .profile-hero__meta-item {
    justify-content: center;
  }
}
</style>
