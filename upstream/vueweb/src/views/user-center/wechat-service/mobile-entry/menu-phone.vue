<script setup lang="ts">
import type { BindMenuItem } from '@/service/api/weixin-bind';

/** 公众号底部菜单的样子（示意） */
defineOptions({ name: 'BindMenuPhone' });

defineProps<{ title: string; items: BindMenuItem[]; muted?: boolean }>();
</script>

<template>
  <div class="wxb-phone" :class="{ 'is-muted': muted }">
    <p class="wxb-phone__title">{{ title }}</p>
    <div class="wxb-phone__screen">
      <div class="wxb-phone__head">公众号聊天页</div>
      <div class="wxb-phone__chat"></div>
      <div class="wxb-phone__menus">
        <div v-for="(item, index) in items" :key="index" class="wxb-phone__col">
          <div v-if="item.children.length" class="wxb-phone__sub">
            <span v-for="(sub, subIndex) in item.children" :key="subIndex" :title="sub.name">
              {{ sub.name }}
            </span>
          </div>
          <div class="wxb-phone__btn" :title="item.name">{{ item.name }}</div>
        </div>
      </div>
    </div>
  </div>
</template>
