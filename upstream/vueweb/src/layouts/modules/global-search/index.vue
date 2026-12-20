<script lang="ts" setup>
import { useBoolean } from '@sa/hooks';
import { $t } from '@/locales';
import SearchModal from './components/search-modal.vue';

defineOptions({ name: 'GlobalSearch' });

const { bool: show, toggle } = useBoolean();
</script>

<template>
  <ButtonIcon local-icon="common-search" :tooltip-content="$t('common.search')" @click="toggle" />
  <SearchModal v-model:show="show" />
</template>
