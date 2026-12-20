<template>
	<view class="app">
		<view class="system-list-title">
			<text> 系统名称</text>
		</view>

		<scroll-view
			scroll-y
			class="system-list"
			refresher-enabled
			:refresher-triggered="refreshing"
			@refresherrefresh="onRefresh"
		>
			<view class="system-wrapped">
				<view
					v-for="(item, index) in columnList"
					:key="item.id || index"
					class="approve-item system-item"
					@click="systemItemClick(item)"
				>
					<view class="approve-icon-wrap">
						<app-image
							class="approve-icon"
							:src="item.iconUrl"
							mode="aspectFit"
							:preview="false"
						/>
					</view>
					<text class="approve-item-title">{{ item.title }}</text>
				</view>

				<view v-if="!refreshing && columnList.length === 0" class="system-list-nodata">
					<app-image
						class="empty-img"
						src="/static/images/zwsj.svg"
						mode="aspectFit"
						:preview="false"
					/>
					<text class="empty-text">暂无数据</text>
				</view>
			</view>
		</scroll-view>
	</view>
</template>

<script setup>
import { ref } from 'vue'
import { onLoad } from '@dcloudio/uni-app'
import { useUserStore } from '@/store/user.js'
import { getCloudApiUrl } from '@/utils/core/config.js'
import { getSystemList } from '@/api/system.js'
import { buildUniappPageUrl, normalizeRouteOptions } from '@/utils/core/entry-url.js'

const userStore = useUserStore()

const menuId = ref('')
const menuTitle = ref('')
const columnList = ref([])
const refreshing = ref(false)

const mapIconUrl = (logo) => {
	if (!logo) return ''
	const cloudUrl = getCloudApiUrl()
	return String(logo).startsWith('http') ? logo : cloudUrl + logo
}

const loadData = async () => {
	const userInfo = userStore.userInfo || {}
	const userId = userInfo.user_id || userInfo.id || ''
	if (!userStore.companyId || !userId || !menuId.value) {
		columnList.value = []
		refreshing.value = false
		return
	}

	try {
		const data = await getSystemList({
			company_id: userStore.companyId,
			user_id: userId,
			m_id: menuId.value
		})
		const list = Array.isArray(data) ? data : []
		columnList.value = list.map((item) => ({
			...item,
			iconUrl: mapIconUrl(item.logo)
		}))
	} catch (e) {
		columnList.value = []
	} finally {
		refreshing.value = false
	}
}

const onRefresh = async () => {
	refreshing.value = true
	await loadData()
}

const systemItemClick = (item) => {
	uni.navigateTo({
		url: buildUniappPageUrl('/pages/column/list', {
			systemId: menuId.value,
			systemName: menuTitle.value,
			menuTitle: menuTitle.value,
			menuId: menuId.value,
			columnTitle: item.title || '',
			columnId: item.id || ''
		})
	})
}

onLoad((options) => {
	const normalized = normalizeRouteOptions(options)
	menuId.value = normalized.menuId || ''
	menuTitle.value = normalized.menuTitle || ''

	if (menuTitle.value) {
		uni.setNavigationBarTitle({ title: menuTitle.value })
	}

	refreshing.value = true
	loadData()
})
</script>

<style scoped>
.app {
	overflow: hidden;
	height: 100vh;
	display: flex;
	flex-direction: column;
	background: #fff;
}

.system-list-title {
	font-size: 28rpx;
	margin: 47rpx 5% 0;
	color: #323233;
}

.system-list {
	flex: 1;
	height: 0;
	min-height: calc(100vh - 200rpx);
}

.system-wrapped {
	margin: 5% 4%;
	border-radius: 8rpx;
	background-color: #fff;
	display: flex;
	flex-wrap: wrap;
	padding-bottom: 24rpx;
	box-sizing: border-box;
}

.approve-item {
	display: flex;
	justify-content: flex-start;
	align-items: center;
	flex-direction: column;
	margin: 23rpx 0;
}

.system-item {
	flex-basis: 25%;
	box-sizing: border-box;
}

.approve-icon-wrap {
	width: 66rpx;
	height: 66rpx;
}

.approve-icon {
	width: 66rpx;
	height: 66rpx;
}

.approve-item-title {
	display: inline-block;
	font-size: 26rpx;
	width: 80%;
	text-align: center;
	color: #323233;
}

.system-list-nodata {
	text-align: center;
	width: 100%;
	padding: 80rpx 0;
	display: flex;
	flex-direction: column;
	align-items: center;
}

.empty-img {
	width: 200rpx;
	height: 200rpx;
	margin-bottom: 16rpx;
}

.empty-text {
	font-size: 28rpx;
	color: #969799;
}
</style>
