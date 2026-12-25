import axios from 'axios';
import { getServiceBaseURL } from '@/utils/service';
import {
  type CloseImpact,
  type SystemShutKind,
  type SystemStateFilter,
  normalizeImpact,
  shutKindOf,
} from '@/views/basic-settings/cube-system/system-config/close/system-close-model';
import { getAuthorization } from '../request/shared';
import { type SystemAppDto, type SystemConfigItem, mapSystemAppToConfigItem } from './system-app';

/** 系统关闭 / 恢复 / 删除（契约 product/60 §3.1）。返回都没有 data 外壳，错误码在 response.data.code */
const url = (path: string) => `${getServiceBaseURL()}/api/v1/system-apps/${path}`;

function options(timeout = 30_000) {
  const Authorization = getAuthorization();
  return { headers: Authorization ? { Authorization } : {}, timeout };
}

/** 可搭建的系统，按状态筛。结果不要写回共用的 designableItems，别的页面也在用那份清单 */
export async function fetchDesignableByState(state: SystemStateFilter): Promise<SystemConfigItem[]> {
  const res = await axios.get<SystemAppDto[]>(url('designable'), { ...options(), params: { state } });
  if (!Array.isArray(res.data)) throw new Error('系统列表的格式不对');
  return res.data.map(mapSystemAppToConfigItem);
}

export async function fetchCloseImpact(id: number): Promise<CloseImpact> {
  const res = await axios.get<unknown>(url(`${id}/close-impact`), options(60_000));
  return normalizeImpact(res.data);
}

export async function closeSystem(id: number): Promise<void> {
  await axios.post(url(`${id}/close`), {}, options(70_000));
}

export async function reopenSystem(id: number): Promise<void> {
  await axios.post(url(`${id}/reopen`), {}, options(70_000));
}

/** confirmText 原样提交，对不对由后端判断 */
export async function destroySystem(id: number, confirmText: string): Promise<void> {
  await axios.post(url(`${id}/destroy`), { confirm_text: confirmText }, options(70_000));
}

/** 这个系统是不是已经关闭 / 删除。问不到（没权限、断网）时返回 null，按原来的样子显示 */
export async function fetchSystemShut(id: number): Promise<SystemShutKind | null> {
  try {
    await axios.get(url(`${id}/columns/visible-tree`), options());
    return null;
  } catch (error) {
    return shutKindOf(error);
  }
}
