import { reactive } from 'vue'
import {
	STORAGE_KEYS,
	getStorageJSON,
	setStorageJSON,
	removeStorage
} from '@/utils/core/storage.js'
import { onSessionReset } from '@/store/user.js'

const state = reactive({
	subscription: getStorageJSON(STORAGE_KEYS.SUBSCRIPTION, null)
})

onSessionReset(() => {
	state.subscription = null
})

export function useSubscriptionStore() {
	return {
		state,

		get subscription() {
			return state.subscription
		},

		setSubscription(subscription) {
			state.subscription = subscription ?? null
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
