import { reactive } from 'vue'
import {
	STORAGE_KEYS,
	getStorageJSON,
	setStorageJSON,
	removeStorage
} from '@/utils/core/storage.js'
import { onSessionReset } from '@/store/user.js'

const state = reactive({
	subscription: getStorageJSON(STORAGE_KEYS.SUBSCRIPTION, null),
	/** 手里这份是这次打开后、替现在这家企业问来的；false = 本机存的旧的，或者上一家的回得晚了 */
	fresh: false
})

onSessionReset(() => {
	state.subscription = null
	state.fresh = false
})

export function useSubscriptionStore() {
	return {
		state,

		get subscription() {
			return state.subscription
		},

		setSubscription(subscription, fresh = true) {
			state.subscription = subscription ?? null
			state.fresh = fresh
			if (state.subscription) {
				setStorageJSON(STORAGE_KEYS.SUBSCRIPTION, state.subscription)
			} else {
				removeStorage(STORAGE_KEYS.SUBSCRIPTION)
			}
		},

		clearSubscription() {
			state.subscription = null
			removeStorage(STORAGE_KEYS.SUBSCRIPTION)
		}
	}
}
