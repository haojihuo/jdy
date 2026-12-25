import { shallowRef } from 'vue';

/** 网关这次下发的全部 routeKey（含旧市场菜单）；由 store/modules/route 写，标签显示不显示只看它 */
export const grantedMenuKeys = shallowRef<ReadonlySet<string>>(new Set());

export function setGrantedMenuKeys(keys: ReadonlySet<string>) {
  grantedMenuKeys.value = keys;
}
