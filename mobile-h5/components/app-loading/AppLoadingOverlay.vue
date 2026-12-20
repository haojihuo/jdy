<template>
	<AppLoadingView
		v-if="appLoadingState.visible"
		:title="appLoadingState.title"
		:subtitle="appLoadingState.subtitle"
		fullscreen
	/>
</template>

<script setup>
import { appLoadingState } from '@/utils/ui/app-loading.js'
import AppLoadingView from '@/components/app-loading/AppLoadingView.vue'
</script>
