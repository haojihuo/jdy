import { reactive } from 'vue'
import {
	STORAGE_KEYS,
	getStorageJSON,
	setStorageJSON,
	removeStorage
} from '@/utils/core/storage.js'
import { onSessionReset } from '@/store/user.js'

const state = reactive({
	accessibleSystems: getStorageJSON(STORAGE_KEYS.ACCESSIBLE_SYSTEMS, [])
})

onSessionReset(() => {
	state.accessibleSystems = []
})

export function useSystemStore() {
	return {
		state,

		get accessibleSystems() {
			return state.accessibleSystems
		},

		setSystems(systems) {
			state.accessibleSystems = systems || []
			if (state.accessibleSystems.length) {
				setStorageJSON(STORAGE_KEYS.ACCESSIBLE_SYSTEMS, state.accessibleSystems)
			} else {
				removeStorage(STORAGE_KEYS.ACCESSIBLE_SYSTEMS)
			}
		},

		clearSystems() {
			state.accessibleSystems = []
			removeStorage(STORAGE_KEYS.ACCESSIBLE_SYSTEMS)
		}
	}
}
