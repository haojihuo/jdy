<script setup lang="ts">
/** 壳（ai-locked）：顶部页签导航（来自 hardsys.json menus，按权限过滤）+ 路由出口；错误态 / 无权限态。 */
import { computed } from 'vue';
import { useHsStore } from './hs';

const store = useHsStore();
const menus = computed(() => store.menus);
</script>

<template>
  <div class="hs-shell">
    <template v-if="store.me">
      <nav v-if="menus.length > 1" class="hs-shell__nav">
        <router-link v-for="m in menus" :key="m.key" :to="m.path">
          <component :is="`Icon${m.icon}`" v-if="m.icon" style="width: 1em; height: 1em" />
          {{ m.title }}
        </router-link>
        <span class="hs-shell__spacer" />
        <span class="hs-shell__user">{{ store.user?.name }}</span>
      </nav>
      <main class="hs-shell__main">
        <router-view v-slot="{ Component }">
          <keep-alive :max="6">
            <component :is="Component" />
          </keep-alive>
        </router-view>
      </main>
    </template>
    <el-result v-else-if="store.error" icon="warning" title="打不开这个系统" :sub-title="store.error">
      <template #extra>
        <el-button type="primary" @click="store.load()">重试</el-button>
      </template>
    </el-result>
    <div v-else v-loading="true" style="height: 60vh" />
  </div>
</template>
