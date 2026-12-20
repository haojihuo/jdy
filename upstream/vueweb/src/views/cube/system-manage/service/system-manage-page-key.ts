import type { InjectionKey } from 'vue';
import type { SystemManagePageApi } from './use-system-manage-page';

export const systemManagePageKey: InjectionKey<SystemManagePageApi> = Symbol('systemManagePage');
