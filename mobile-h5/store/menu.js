import { reactive } from 'vue'
import {
	STORAGE_KEYS,
	getStorageJSON,
	setStorageJSON,
	removeStorage
} from '@/utils/core/storage.js'
import { onSessionReset } from '@/store/user.js'

const state = reactive({
	menus: getStorageJSON(STORAGE_KEYS.MENUS, [])
})

onSessionReset(() => {
	state.menus = []
})

export function useMenuStore() {
	return {
		state,

		get menus() {
			return state.menus
		},

		setMenus(menus) {
			state.menus = menus || []
			if (state.menus.length) {
				setStorageJSON(STORAGE_KEYS.MENUS, state.menus)
			} else {
				removeStorage(STORAGE_KEYS.MENUS)
			}
		},

		clearMenus() {
			state.menus = []
			removeStorage(STORAGE_KEYS.MENUS)
		}
	}
}
