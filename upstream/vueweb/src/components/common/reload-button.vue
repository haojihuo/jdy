<script setup lang="ts">
import { $t } from '@/locales';

defineOptions({ name: 'ReloadButton' });

interface Props {
  loading?: boolean;
}

defineProps<Props>();
</script>

<template>
  <ButtonIcon :tooltip-content="$t('icon.reload')">
    <SvgIcon local-icon="common-reload" :class="{ 'animate-spin animate-duration-750': loading }" />
  </ButtonIcon>
</template>
