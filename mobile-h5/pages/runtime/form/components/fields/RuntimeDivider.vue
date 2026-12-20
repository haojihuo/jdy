<template>
	<view
		class="designer-divider"
		:class="[
			`designer-divider--${settings.styleType}`,
			`designer-divider--align-${settings.align}`
		]"
		:style="settings.cssVars"
	>
		<view
			v-if="settings.styleType === 'jd-center-decor-11'"
			class="designer-divider__decor designer-divider__decor--left"
		>
			<<<<
		</view>
		<view class="designer-divider__title">{{ settings.label }}</view>
		<view
			v-if="settings.styleType === 'jd-center-decor-11'"
			class="designer-divider__decor designer-divider__decor--right"
		>
			>>>>
		</view>
	</view>
</template>

<script setup>
import { computed } from 'vue'
import { getDividerSpecialSettings } from '@/utils/field/divider-field.js'

const props = defineProps({
	field: {
		type: Object,
		required: true
	}
})

const settings = computed(() => getDividerSpecialSettings(props.field))
</script>

<style scoped lang="scss">
/* 对齐 PC designer-divider.vue */
.designer-divider {
	--fd-divider-line: #2080f0;
	--fd-divider-soft: rgba(32, 128, 240, 0.2);
	--fd-divider-medium: rgba(32, 128, 240, 0.55);
	--fd-divider-strong: #2080f0;
	--fd-divider-text: #5b7cf2;
	--fd-divider-fade-70: rgba(32, 128, 240, 0.7);
	--fd-divider-fade-35: rgba(32, 128, 240, 0.35);
	--fd-divider-fade-10: rgba(32, 128, 240, 0.1);
	--fd-divider-fade-05: rgba(32, 128, 240, 0.05);
	--fd-divider-fade-40: rgba(32, 128, 240, 0.4);
	--fd-divider-bg-color: transparent;
	--fd-divider-mt: 0;
	--fd-divider-mb: 0;
	--fd-divider-stroke: 1px;
	width: 100%;
	min-height: 34px;
	margin-top: var(--fd-divider-mt);
	margin-bottom: var(--fd-divider-mb);
	color: var(--fd-divider-text);
	background: transparent;
	box-sizing: border-box;
}

.designer-divider__title {
	display: inline-flex;
	align-items: center;
	justify-content: center;
	min-height: 34px;
	padding: 0 14px;
	max-width: 100%;
	font-size: 14px;
	font-weight: 600;
	line-height: 1.3;
	color: var(--fd-divider-text);
	box-sizing: border-box;
}

.designer-divider__decor {
	flex-shrink: 0;
	font-size: 14px;
	font-weight: 800;
	letter-spacing: 1px;
	line-height: 1;
	color: transparent;
	background-clip: text;
	-webkit-background-clip: text;
	-webkit-text-fill-color: transparent;
}

.designer-divider__decor--left {
	background-image: linear-gradient(
		to right,
		var(--fd-divider-fade-05) 0%,
		var(--fd-divider-fade-40) 45%,
		var(--fd-divider-strong) 100%
	);
}

.designer-divider__decor--right {
	background-image: linear-gradient(
		to right,
		var(--fd-divider-strong) 0%,
		var(--fd-divider-fade-40) 55%,
		var(--fd-divider-fade-05) 100%
	);
}

.designer-divider--align-left {
	text-align: left;
}

.designer-divider--align-left .designer-divider__title {
	padding-left: 0;
	padding-right: 0;
}

.designer-divider--jd-left-border-08.designer-divider--align-left .designer-divider__title {
	padding-left: 14px;
}

.designer-divider--align-center {
	text-align: center;
}

.designer-divider--align-right {
	text-align: right;
}

.designer-divider--jd-line-01 {
	position: relative;
	min-height: 36px;
	display: flex;
	align-items: center;
}

.designer-divider--jd-line-01::after {
	content: '';
	position: absolute;
	left: 0;
	right: 0;
	bottom: 6px;
	height: var(--fd-divider-stroke);
	background: var(--fd-divider-soft);
}

.designer-divider--jd-dashed-02 {
	position: relative;
	min-height: 36px;
	display: flex;
	align-items: center;
}

.designer-divider--jd-dashed-02::after {
	content: '';
	position: absolute;
	left: 0;
	right: 0;
	bottom: 6px;
	border-top: 1px dashed var(--fd-divider-medium);
}

.designer-divider--jd-solid-03 {
	display: flex;
	align-items: center;
	gap: 8px;
	min-height: 36px;
}

.designer-divider--jd-solid-03::after {
	content: '';
	flex: 1;
	min-width: 14px;
	height: 1px;
	background: var(--fd-divider-medium);
}

.designer-divider--jd-heavy-04 {
	position: relative;
	min-height: 36px;
	display: flex;
	align-items: center;
}

.designer-divider--jd-heavy-04::after {
	content: '';
	position: absolute;
	left: 0;
	right: 0;
	bottom: 6px;
	height: 2px;
	background: var(--fd-divider-strong);
}

.designer-divider--jd-left-border-08 {
	min-height: 36px;
	display: flex;
	align-items: center;
}

.designer-divider--jd-left-border-08 .designer-divider__title {
	position: relative;
	min-height: 34px;
	padding-left: 14px;
}

.designer-divider--jd-left-border-08 .designer-divider__title::before {
	content: '';
	position: absolute;
	left: 0;
	top: 50%;
	width: 4px;
	height: 18px;
	transform: translateY(-50%);
	border-radius: 3px;
	background: var(--fd-divider-line);
}

.designer-divider--jd-gradient-slash-09 {
	position: relative;
	min-height: 32px;
	display: flex;
	align-items: center;
	padding: 0;
	background:
		repeating-linear-gradient(115deg, transparent 0 6px, rgba(255, 255, 255, 0.08) 6px 8px),
		linear-gradient(
			90deg,
			var(--fd-divider-strong) 0%,
			var(--fd-divider-strong) 32%,
			var(--fd-divider-fade-70) 50%,
			var(--fd-divider-fade-35) 72%,
			var(--fd-divider-fade-10) 90%,
			transparent 100%
		);
	-webkit-clip-path: polygon(0 0, calc(100% - 120px) 0, 100% 100%, 0 100%);
	clip-path: polygon(0 0, calc(100% - 120px) 0, 100% 100%, 0 100%);
}

.designer-divider--jd-gradient-slash-09 .designer-divider__title {
	position: relative;
	z-index: 1;
	display: inline-flex;
	align-items: center;
	min-height: 32px;
	padding: 0 16px;
	color: #fff;
	font-weight: 700;
}

.designer-divider--jd-arrow-10 {
	min-height: 36px;
	display: flex;
	align-items: center;
	gap: 6px;
}

.designer-divider--jd-arrow-10::before {
	content: '';
	flex-shrink: 0;
	width: 0;
	height: 0;
	border-top: 4px solid transparent;
	border-bottom: 4px solid transparent;
	border-left: 6px solid var(--fd-divider-strong);
}

.designer-divider--jd-arrow-10 .designer-divider__title {
	padding-left: 0;
}

.designer-divider--jd-arrow-10::after {
	content: '';
	flex: 1;
	min-width: 60px;
	height: 8px;
	background:
		repeating-linear-gradient(-45deg, var(--fd-divider-strong) 0 2px, transparent 2px 3.6px) right
			center / 40px 8px no-repeat,
		linear-gradient(to right, var(--fd-divider-medium), var(--fd-divider-medium)) left center /
			calc(100% - 46px) 1px no-repeat;
	opacity: 0.95;
}

.designer-divider--jd-center-decor-11 {
	min-height: 36px;
	display: flex;
	align-items: center;
	justify-content: center;
	gap: 10px;
}

.designer-divider--jd-ribbon-12 {
	position: relative;
	min-height: 46px;
	display: flex;
	align-items: center;
	justify-content: center;
}

.designer-divider--jd-ribbon-12::before {
	content: '';
	position: absolute;
	left: 4px;
	right: 4px;
	top: 50%;
	height: 6px;
	transform: translateY(-50%);
	background:
		linear-gradient(
				to right,
				transparent 0%,
				var(--fd-divider-strong) 10%,
				var(--fd-divider-strong) 90%,
				transparent 100%
			)
			top center / 100% 1.5px no-repeat,
		linear-gradient(
				to right,
				transparent 0%,
				var(--fd-divider-medium) 18%,
				var(--fd-divider-medium) 82%,
				transparent 100%
			)
			bottom center / 100% 1px no-repeat;
}

.designer-divider--jd-ribbon-12 .designer-divider__title {
	position: relative;
	z-index: 1;
	min-height: 32px;
	min-width: 130px;
	padding: 0 30px;
	color: #fff;
	font-weight: 700;
	letter-spacing: 3px;
	background:
		radial-gradient(circle at 7px 7px, rgba(255, 255, 255, 0.7) 0 1.2px, transparent 1.4px) no-repeat,
		radial-gradient(circle at calc(100% - 7px) 7px, rgba(255, 255, 255, 0.7) 0 1.2px, transparent 1.4px) no-repeat,
		radial-gradient(circle at 7px calc(100% - 7px), rgba(255, 255, 255, 0.7) 0 1.2px, transparent 1.4px) no-repeat,
		radial-gradient(circle at calc(100% - 7px) calc(100% - 7px), rgba(255, 255, 255, 0.7) 0 1.2px, transparent 1.4px) no-repeat,
		linear-gradient(135deg, var(--fd-divider-strong) 0%, var(--fd-divider-fade-70) 50%, var(--fd-divider-strong) 100%);
	border-radius: 2px;
	box-shadow:
		inset 0 1px 0 rgba(255, 255, 255, 0.3),
		inset 0 -1px 0 rgba(0, 0, 0, 0.18),
		0 0 0 1px var(--fd-divider-medium),
		0 1px 4px var(--fd-divider-soft);
}

.designer-divider--jd-ribbon-12 .designer-divider__title::before,
.designer-divider--jd-ribbon-12 .designer-divider__title::after {
	content: '';
	position: absolute;
	top: 50%;
	width: 7px;
	height: 7px;
	background: var(--fd-divider-strong);
	border-radius: 1px;
	transform: translateY(-50%);
	box-shadow: inset 0 0 0 1px rgba(255, 255, 255, 0.28);
}

.designer-divider--jd-ribbon-12 .designer-divider__title::before {
	left: -18px;
}

.designer-divider--jd-ribbon-12 .designer-divider__title::after {
	right: -18px;
}

.designer-divider--jd-diamond-13 {
	min-height: 32px;
	display: flex;
	align-items: center;
	gap: 14px;
}

.designer-divider--jd-diamond-13::before {
	content: '';
	flex: 1;
	min-width: 24px;
	height: 1px;
	background: linear-gradient(to right, transparent 0%, var(--fd-divider-medium) 60%);
}

.designer-divider--jd-diamond-13::after {
	content: '';
	flex: 1;
	min-width: 24px;
	height: 1px;
	background: linear-gradient(to left, transparent 0%, var(--fd-divider-medium) 60%);
}

.designer-divider--jd-diamond-13 .designer-divider__title {
	position: relative;
	display: inline-flex;
	align-items: center;
	gap: 12px;
	min-height: 28px;
	padding: 0;
	flex-shrink: 0;
}

.designer-divider--jd-line-01.designer-divider--align-center,
.designer-divider--jd-dashed-02.designer-divider--align-center,
.designer-divider--jd-heavy-04.designer-divider--align-center {
	justify-content: center;
}

.designer-divider--jd-line-01.designer-divider--align-right,
.designer-divider--jd-dashed-02.designer-divider--align-right,
.designer-divider--jd-heavy-04.designer-divider--align-right {
	justify-content: flex-end;
}

.designer-divider--jd-left-border-08.designer-divider--align-center {
	justify-content: center;
}

.designer-divider--jd-left-border-08.designer-divider--align-right {
	justify-content: flex-end;
}

.designer-divider--jd-solid-03.designer-divider--align-center {
	justify-content: center;
}

.designer-divider--jd-solid-03.designer-divider--align-right {
	flex-direction: row-reverse;
}

.designer-divider--jd-arrow-10.designer-divider--align-center {
	justify-content: center;
}

.designer-divider--jd-arrow-10.designer-divider--align-right {
	flex-direction: row-reverse;
}

.designer-divider--jd-diamond-13.designer-divider--align-center {
	justify-content: center;
}

.designer-divider--jd-gradient-slash-09.designer-divider--align-center,
.designer-divider--jd-ribbon-12.designer-divider--align-center {
	justify-content: center;
}

.designer-divider--jd-gradient-slash-09.designer-divider--align-right,
.designer-divider--jd-ribbon-12.designer-divider--align-right {
	justify-content: flex-end;
}
</style>

