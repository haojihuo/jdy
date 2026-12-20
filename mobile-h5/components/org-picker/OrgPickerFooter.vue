<template>
	<view class="org-picker-footer">
		<view class="org-picker-footer__head">
			<text class="org-picker-footer__count">已选 {{ count }} {{ unit }}</text>
			<view class="org-picker-footer__actions">
				<text
					v-if="showSelectAll"
					class="org-picker-footer__action"
					@click="$emit('select-all')"
				>{{ selectAllLabel }}</text>
				<text
					v-if="count > 0"
					class="org-picker-footer__action"
					@click="$emit('clear')"
				>清空</text>
			</view>
		</view>
		<scroll-view
			v-if="items.length"
			scroll-y
			class="org-picker-footer__tags"
			:show-scrollbar="false"
		>
			<view class="org-picker-footer__tags-inner">
				<OrgAvatarTag
					v-for="item in items"
					:key="item.id"
					:item="item"
					@remove="$emit('remove', item.id)"
				/>
			</view>
		</scroll-view>
		<view v-else class="org-picker-footer__empty-wrap">
			<text class="org-picker-footer__empty">{{ emptyText }}</text>
		</view>
	</view>
</template>

<script setup>
import OrgAvatarTag from './OrgAvatarTag.vue'

defineProps({
	count: {
		type: Number,
		default: 0
	},
	unit: {
		type: String,
		default: '人'
	},
	items: {
		type: Array,
		default: () => []
	},
	emptyText: {
		type: String,
		default: '暂未选择'
	},
	showSelectAll: {
		type: Boolean,
		default: false
	},
	selectAllLabel: {
		type: String,
		default: '全选'
	}
})

defineEmits(['clear', 'remove', 'select-all'])
</script>

<style scoped lang="scss">
.org-picker-footer {
	flex-shrink: 0;
	height: calc(200rpx + env(safe-area-inset-bottom));
	padding: 16rpx 24rpx env(safe-area-inset-bottom);
	background: #fff;
	border-top: 1rpx solid #ebedf0;
	box-sizing: border-box;
	display: flex;
	flex-direction: column;
}

.org-picker-footer__head {
	flex-shrink: 0;
	display: flex;
	align-items: center;
	justify-content: space-between;
	height: 40rpx;
	font-size: 26rpx;
	color: #646566;
}

.org-picker-footer__actions {
	display: flex;
	align-items: center;
	gap: 24rpx;
}

.org-picker-footer__action {
	font-size: 26rpx;
	color: #1989fa;
}

.org-picker-footer__tags {
	flex: 1;
	height: 0;
	min-height: 0;
	margin-top: 12rpx;
}

.org-picker-footer__tags-inner {
	display: flex;
	flex-wrap: wrap;
	align-content: flex-start;
}

.org-picker-footer__empty-wrap {
	flex: 1;
	min-height: 0;
	margin-top: 12rpx;
	display: flex;
	align-items: flex-start;
}

.org-picker-footer__empty {
	font-size: 26rpx;
	color: #969799;
	line-height: 1.4;
}

/* #ifdef H5 */
.org-picker-footer__tags {
	scrollbar-width: none;
	-ms-overflow-style: none;
}

.org-picker-footer__tags::-webkit-scrollbar {
	display: none;
	width: 0;
	height: 0;
}
/* #endif */
</style>
