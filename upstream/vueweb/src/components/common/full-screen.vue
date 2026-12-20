<script setup lang="ts">
import { $t } from '@/locales';

defineOptions({ name: 'FullScreen' });

interface Props {
  full?: boolean;
}

defineProps<Props>();
</script>

<template>
  <ButtonIcon
    :key="String(full)"
    :local-icon="full ? 'common-fullscreen-exit' : 'common-fullscreen'"
    :tooltip-content="full ? $t('icon.fullscreenExit') : $t('icon.fullscreen')"
  />
</template>
