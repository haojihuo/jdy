<script setup lang="ts">
import { useAppStore } from '@/store/modules/app';
import { $t } from '@/locales';

defineOptions({ name: 'ThemeButton' });

const appStore = useAppStore();
</script>

<template>
  <ButtonIcon
    local-icon="theme-config"
    :tooltip-content="$t('icon.themeConfig')"
    @click="appStore.openThemeDrawer"
  />
</template>
