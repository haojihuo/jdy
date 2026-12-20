<template>
	<view class="app-icon" :class="{ 'app-icon--spin': spin }" :style="iconStyle" />
</template>

<script setup>
import { computed } from 'vue'

/**
 * 轻量矢量图标：24x24 线性风格（自绘路径），通过 -webkit-mask 着色，
 * 小程序 / H5 通用，不依赖字体文件与第三方图标库。
 *
 * <app-icon name="bell" :size="40" color="#fff" />
 */
const ICONS = {
	home: "<path d='M3 11l9-8 9 8v9a1 1 0 0 1-1 1h-5v-6h-6v6H4a1 1 0 0 1-1-1z'/>",
	briefcase: "<rect x='3' y='7' width='18' height='13' rx='2'/><path d='M8 7V5a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2M3 13h18'/>",
	mail: "<rect x='3' y='5' width='18' height='14' rx='2'/><path d='M3 7l9 6 9-6'/>",
	megaphone: "<path d='M3 10v4l11 4V6zM14 8a4 4 0 0 1 0 8M3 14l1 5h3l-1-5'/>",
	user: "<circle cx='12' cy='8' r='4'/><path d='M4 21a8 8 0 0 1 16 0'/>",
	users: "<circle cx='9' cy='8' r='3.5'/><path d='M2 20a7 7 0 0 1 14 0M16 4.5a3.5 3.5 0 0 1 0 7M18 13.5a6 6 0 0 1 4 6.5'/>",
	smile: "<circle cx='12' cy='12' r='9'/><path d='M8 14s1.5 2 4 2 4-2 4-2M9 9h.01M15 9h.01'/>",
	frown: "<circle cx='12' cy='12' r='9'/><path d='M8 16s1.5-2 4-2 4 2 4 2M9 9h.01M15 9h.01'/>",
	sparkles: "<path d='M12 3l1.8 5.2L19 10l-5.2 1.8L12 17l-1.8-5.2L5 10l5.2-1.8zM19 17l.8 2.2L22 20l-2.2.8L19 23l-.8-2.2L16 20l2.2-.8zM4 15l.6 1.6L6.2 17l-1.6.6L4 19.2l-.6-1.6L1.8 17l1.6-.4z'/>",
	wand: "<path d='M4 20L14 10M15 6l.8-2 .8 2 2 .8-2 .8-.8 2-.8-2-2-.8zM19 12l.5-1.2 1.2-.5-1.2-.5L19 8.6l-.5 1.2-1.2.5 1.2.5z'/>",
	bell: "<path d='M6 16v-5a6 6 0 0 1 12 0v5l2 2H4zM10 21h4'/>",
	'chart-bar': "<path d='M4 20h16M7 16V9M12 16V5M17 16v-3'/>",
	'file-text': "<path d='M6 3h8l5 5v13H6zM14 3v5h5M9 13h6M9 17h6'/>",
	list: "<path d='M9 6h11M9 12h11M9 18h11M4 6h.01M4 12h.01M4 18h.01'/>",
	check: "<path d='M5 12l5 5L20 7'/>",
	'check-square': "<rect x='3' y='3' width='18' height='18' rx='3'/><path d='M8 12l3 3 5-6'/>",
	'badge-check': "<path d='M12 2l2.4 2 3.1-.3 1 3 2.7 1.6-1 3 1 3-2.7 1.6-1 3-3.1-.3L12 22l-2.4-2-3.1.3-1-3-2.7-1.6 1-3-1-3 2.7-1.6 1-3 3.1.3zM8.5 12l2.5 2.5 4.5-5'/>",
	x: "<path d='M6 6l12 12M18 6L6 18'/>",
	plus: "<path d='M12 5v14M5 12h14'/>",
	'arrow-up': "<path d='M12 19V5M5 12l7-7 7 7'/>",
	'arrow-up-right': "<path d='M7 17L17 7M8 7h9v9'/>",
	'chevron-right': "<path d='M9 6l6 6-6 6'/>",
	'chevron-left': "<path d='M15 6l-6 6 6 6'/>",
	'chevron-down': "<path d='M6 9l6 6 6-6'/>",
	'chevron-up': "<path d='M6 15l6-6 6 6'/>",
	folder: "<path d='M3 7a2 2 0 0 1 2-2h4l2 2h8a2 2 0 0 1 2 2v9a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z'/>",
	square: "<rect x='4' y='4' width='16' height='16' rx='3'/>",
	'stop-circle': "<circle cx='12' cy='12' r='9'/><rect x='9' y='9' width='6' height='6' rx='1'/>",
	wrench: "<path d='M14.7 6.3a4 4 0 0 0 5 5L13 18a2.1 2.1 0 0 1-3-3l6.7-6.7zM3 21l5-5'/>",
	'arrow-left': "<path d='M19 12H5M12 19l-7-7 7-7'/>",
	send: "<path d='M21 3L3 10l8 3 3 8z'/>",
	'clipboard-edit': "<rect x='5' y='4' width='14' height='17' rx='2'/><path d='M9 4a3 3 0 0 1 6 0M9 11h6M9 15h3'/>",
	gem: "<path d='M6 3h12l4 6-10 12L2 9zM2 9h20M9 3l3 18 3-18'/>",
	'qr-code': "<rect x='3' y='3' width='7' height='7' rx='1'/><rect x='14' y='3' width='7' height='7' rx='1'/><rect x='3' y='14' width='7' height='7' rx='1'/><path d='M14 14h3v3h-3zM20 14v3M17 20h3M14 20h.01'/>",
	scan: "<path d='M3 8V5a2 2 0 0 1 2-2h3M16 3h3a2 2 0 0 1 2 2v3M21 16v3a2 2 0 0 1-2 2h-3M8 21H5a2 2 0 0 1-2-2v-3M3 12h18'/>",
	grid: "<rect x='3' y='3' width='7' height='7' rx='1.5'/><rect x='14' y='3' width='7' height='7' rx='1.5'/><rect x='3' y='14' width='7' height='7' rx='1.5'/><rect x='14' y='14' width='7' height='7' rx='1.5'/>",
	zap: "<path d='M13 2L4 14h7l-1 8 9-12h-7z'/>",
	search: "<circle cx='11' cy='11' r='7'/><path d='M20 20l-4-4'/>",
	edit: "<path d='M4 20h4l11-11-4-4L4 16zM13 7l4 4'/>",
	lock: "<rect x='5' y='11' width='14' height='10' rx='2'/><path d='M8 11V8a4 4 0 0 1 8 0v3'/>",
	settings: "<circle cx='12' cy='12' r='3'/><path d='M12 2v3M12 19v3M2 12h3M19 12h3M4.9 4.9l2.1 2.1M17 17l2.1 2.1M4.9 19.1L7 17M17 7l2.1-2.1'/>",
	info: "<circle cx='12' cy='12' r='9'/><path d='M12 11v5M12 8h.01'/>",
	'text-size': "<path d='M3 7V5h12v2M9 5v14M7 19h4M14 13v-1h7v1M17.5 12v7M16 19h3'/>",
	mic: "<rect x='9' y='3' width='6' height='11' rx='3'/><path d='M5 11a7 7 0 0 0 14 0M12 18v3M9 21h6'/>",
	circle: "<circle cx='12' cy='12' r='8'/>",
	clock: "<circle cx='12' cy='12' r='9'/><path d='M12 7v5l3 2'/>",
	timer: "<circle cx='12' cy='13' r='8'/><path d='M12 9v4l2.5 2M9 2h6M12 2v3'/>",
	hourglass: "<path d='M6 2h12M6 22h12M7 2c0 5 5 6 5 10s-5 5-5 10M17 2c0 5-5 6-5 10s5 5 5 10'/>",
	loader: "<path d='M12 2v4M12 18v4M4.9 4.9l2.8 2.8M16.3 16.3l2.8 2.8M2 12h4M18 12h4M4.9 19.1l2.8-2.8M16.3 7.7l2.8-2.8'/>",
	rocket: "<path d='M12 2c3 2 5 6 5 10l-2 3H9l-2-3c0-4 2-8 5-10zM9 15l-3 5 4-2M15 15l3 5-4-2'/><circle cx='12' cy='9' r='1.5'/>",
	layout: "<rect x='3' y='3' width='18' height='18' rx='2'/><path d='M3 10h18M10 10v11'/>",
	'git-branch': "<circle cx='6' cy='5' r='2'/><circle cx='6' cy='19' r='2'/><circle cx='18' cy='8' r='2'/><path d='M6 7v10M18 10a6 6 0 0 1-6 6H8'/>",
	printer: "<path d='M7 8V3h10v5M5 8h14a2 2 0 0 1 2 2v6h-4v4H7v-4H3v-6a2 2 0 0 1 2-2zM7 16h10'/>",
	building: "<rect x='4' y='3' width='16' height='18' rx='1'/><path d='M8 7h2M14 7h2M8 11h2M14 11h2M8 15h2M14 15h2M10 21v-3h4v3'/>",
	star: "<path d='M12 3l2.8 5.7 6.2.9-4.5 4.4 1.1 6.2L12 17.3 6.4 20.2l1.1-6.2L3 9.6l6.2-.9z'/>",
	lightbulb: "<path d='M9 18h6M10 21h4M12 3a6 6 0 0 1 4 10.5c-.7.6-1 1.3-1 2.5h-6c0-1.2-.3-1.9-1-2.5A6 6 0 0 1 12 3z'/>",
	camera: "<path d='M4 8h3l2-3h6l2 3h3v12H4z'/><circle cx='12' cy='13' r='4'/>",
	'graduation-cap': "<path d='M2 9l10-5 10 5-10 5zM6 11v5c0 1.5 3 3 6 3s6-1.5 6-3v-5M22 9v6'/>",
	'id-card': "<rect x='2' y='5' width='20' height='14' rx='2'/><circle cx='8' cy='11' r='2'/><path d='M5 16a3 3 0 0 1 6 0M14 10h5M14 14h5'/>",
	flame: "<path d='M12 3c1 3 4 5 4 9a4 4 0 0 1-8 0c0-1.5.5-2.5 1-3.5.5 1 1 1.5 2 1.5 0-2.5-.5-4.5 1-7z'/>",
	copy: "<rect x='9' y='9' width='11' height='11' rx='2'/><path d='M5 15V5a1 1 0 0 1 1-1h10'/>",
	share: "<circle cx='18' cy='5' r='2.5'/><circle cx='6' cy='12' r='2.5'/><circle cx='18' cy='19' r='2.5'/><path d='M8.2 10.8l7.6-4.6M8.2 13.2l7.6 4.6'/>",
	'message-square': "<path d='M4 4h16v12H8l-4 4z'/>",
	'alert-circle': "<circle cx='12' cy='12' r='9'/><path d='M12 8v5M12 16h.01'/>",
	cpu: "<rect x='5' y='5' width='14' height='14' rx='2'/><rect x='9' y='9' width='6' height='6'/><path d='M9 2v3M15 2v3M9 19v3M15 19v3M2 9h3M2 15h3M19 9h3M19 15h3'/>",
	database: "<ellipse cx='12' cy='5' rx='8' ry='3'/><path d='M4 5v14c0 1.7 3.6 3 8 3s8-1.3 8-3V5M4 12c0 1.7 3.6 3 8 3s8-1.3 8-3'/>",
	download: "<path d='M12 3v12M6 11l6 6 6-6M4 21h16'/>",
	refresh: "<path d='M20 11a8 8 0 0 0-14.5-4M4 13a8 8 0 0 0 14.5 4M4 4v5h5M20 20v-5h-5'/>",
	heart: "<path d='M12 20s-7-4.5-7-10a4 4 0 0 1 7-2.6A4 4 0 0 1 19 10c0 5.5-7 10-7 10z'/>",
	'thumbs-up': "<path d='M7 11v9H4v-9zM7 11l4-7a2 2 0 0 1 2 2v4h5a2 2 0 0 1 2 2.3l-1 6a2 2 0 0 1-2 1.7H7'/>",
	calendar: "<rect x='4' y='5' width='16' height='15' rx='2'/><path d='M8 3v4M16 3v4M4 10h16'/>",
	image: "<rect x='4' y='5' width='16' height='14' rx='2'/><circle cx='9' cy='10' r='1.5'/><path d='M20 15l-4-4-7 7'/>",
	minus: "<path d='M6 12h12'/>",
	'trending-up': "<path d='M3 17l6-6 4 4 8-8M15 7h6v6'/>",
	pause: "<rect x='7' y='5' width='3.5' height='14' rx='1'/><rect x='13.5' y='5' width='3.5' height='14' rx='1'/>",
	play: "<path d='M8 5l11 7-11 7z'/>",
	trash: "<path d='M5 7h14M9 7V4h6v3M8 7l1 13h6l1-13'/>"
}

const props = defineProps({
	name: { type: String, required: true },
	/** rpx */
	size: { type: [Number, String], default: 40 },
	color: { type: String, default: 'currentColor' },
	strokeWidth: { type: [Number, String], default: 2 },
	/** 实心（用 fill 而非 stroke，适合星星等） */
	fill: { type: Boolean, default: false },
	spin: { type: Boolean, default: false }
})

const svgDataUrl = computed(() => {
	const body = ICONS[props.name] || ICONS.circle
	const paint = props.fill
		? "fill='black' stroke='none'"
		: `fill='none' stroke='black' stroke-width='${props.strokeWidth}' stroke-linecap='round' stroke-linejoin='round'`
	const svg = `<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' ${paint}>${body}</svg>`
	return `url("data:image/svg+xml,${encodeURIComponent(svg).replace(/'/g, '%27').replace(/\(/g, '%28').replace(/\)/g, '%29')}")`
})

const iconStyle = computed(() => {
	const sizeValue = typeof props.size === 'number' || /^\d+(\.\d+)?$/.test(String(props.size)) ? `${props.size}rpx` : String(props.size)
	return {
		width: sizeValue,
		height: sizeValue,
		'background-color': props.color,
		'-webkit-mask-image': svgDataUrl.value,
		'mask-image': svgDataUrl.value
	}
})
</script>

<style scoped>
/* #ifdef MP-WEIXIN */
:host { display: inline-block; vertical-align: middle; line-height: 0; }
/* #endif */

.app-icon {
	display: inline-block;
	vertical-align: middle;
	flex-shrink: 0;
	-webkit-mask-repeat: no-repeat;
	mask-repeat: no-repeat;
	-webkit-mask-position: center;
	mask-position: center;
	-webkit-mask-size: contain;
	mask-size: contain;
}

.app-icon--spin {
	animation: app-icon-spin 1s linear infinite;
}

@keyframes app-icon-spin {
	to {
		transform: rotate(360deg);
	}
}
</style>
