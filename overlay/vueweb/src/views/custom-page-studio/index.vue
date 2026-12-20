<script setup lang="ts">
import CustomPageStudio from '@/views/custom-page/studio/index.vue';

/**
 * 自定义页面的设计工作台（顶层路由 /custom-page-studio，全屏，不进菜单）。
 *   /custom-page-studio?systemAppId=4&columnId=231&nodeId=…&nodeName=…
 * 从「栏目配置」里自定义页面栏目的「设计页面」进来。界面都在 views/custom-page/studio 下，
 * 这个文件只是让路由认得到（路由骨架按 src/views 下的目录自动生成，顶层路由名不能带下划线）。
 */
defineOptions({ name: 'CustomPageStudioRoute' });
</script>

<template>
  <CustomPageStudio />
</template>
