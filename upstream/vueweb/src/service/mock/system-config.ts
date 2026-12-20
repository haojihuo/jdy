import {
  type SystemConfigItem,
  type SystemConfigMutationInput,
  createSystemApp,
  deleteSystemApp,
  fetchSystemAppDetail,
  fetchSystemAppList,
  mapSystemAppToConfigItem,
  updateSystemApp,
} from '@/service/api/system-app';

export type { SystemConfigItem, SystemConfigMutationInput };

/** GET /api/v1/system-apps */
export async function getSystemConfigList(keyword?: string): Promise<SystemConfigItem[]> {
  const list = await fetchSystemAppList(keyword);
  return list.map(mapSystemAppToConfigItem);
}

/** GET /api/v1/system-apps/{id} */
export async function getSystemConfigDetail(id: number): Promise<SystemConfigItem | null> {
  try {
    const dto = await fetchSystemAppDetail(id);
    return mapSystemAppToConfigItem(dto);
  } catch (error) {
    const err = error as { response?: { status?: number } };
    if (err?.response?.status === 404) return null;
    throw error;
  }
}

/** POST /api/v1/system-apps */
export async function createSystemConfig(
  input: SystemConfigMutationInput,
): Promise<SystemConfigItem> {
  const icon = input.iconUrl?.trim();
  const dto = await createSystemApp({
    name: input.name,
    icon: icon || undefined,
  });
  return mapSystemAppToConfigItem(dto);
}

/** PUT /api/v1/system-apps/{id} */
export async function updateSystemConfig(
  id: number,
  input: SystemConfigMutationInput,
): Promise<SystemConfigItem | null> {
  const payload: { name: string; icon?: string | null } = { name: input.name };
  if (input.iconTouched) {
    const icon = input.iconUrl?.trim();
    payload.icon = icon || null;
  }
  try {
    const dto = await updateSystemApp(id, payload);
    return mapSystemAppToConfigItem(dto);
  } catch (error) {
    const err = error as { response?: { status?: number } };
    if (err?.response?.status === 404) return null;
    throw error;
  }
}

/** DELETE /api/v1/system-apps/{id} — 栏目为空才可删除 */
export async function deleteSystemConfig(id: number): Promise<boolean> {
  await deleteSystemApp(id);
  return true;
}
