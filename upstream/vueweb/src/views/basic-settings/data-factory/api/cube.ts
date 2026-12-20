import { http } from './http';

export type CubeApp = {
  id: number;
  name: string;
  code: string;
  icon: string | null;
};

export type CubeMenuNode = {
  id: number;
  name: string;
  node_type: string;
  selectable?: boolean;
  children?: CubeMenuNode[];
};

export type CubeField = {
  field_code: string;
  field_name: string;
  field_type: string;
  original_name: string;
  table_type?: 'main' | 'sub';
  subform_id?: string | null;
  subform_code?: string | null;
  subform_name?: string | null;
};

type ApiBody<T> = { ok?: boolean; message?: string; data?: T };

function unwrap<T>(data: ApiBody<T> | undefined, fallback: string): T {
  if (data?.ok === false) {
    throw new Error(data.message || fallback);
  }
  if (data?.data === undefined) {
    throw new Error(data?.message || fallback);
  }
  return data.data;
}

export async function listCubeApps(appId: number): Promise<CubeApp[]> {
  const { data } = await http.get<ApiBody<CubeApp[]>>('/api/v1/cube/apps', {
    params: { app_id: appId },
  });
  const rows = unwrap(data, 'CUBE 应用列表加载失败');
  return Array.isArray(rows) ? rows : [];
}

export async function listCubeMenus(appId: number, systemId: number): Promise<CubeMenuNode[]> {
  const { data } = await http.get<ApiBody<CubeMenuNode[]>>(`/api/v1/cube/apps/${systemId}/menus`, {
    params: { app_id: appId },
  });
  const rows = unwrap(data, 'CUBE 栏目列表加载失败');
  return Array.isArray(rows) ? rows : [];
}

export async function listCubeMenuFields(
  appId: number,
  systemId: number,
  menuId: number,
): Promise<{ form_title: string | null; fields: CubeField[] }> {
  const { data } = await http.get<ApiBody<{ form_title?: string | null; fields?: CubeField[] }>>(
    `/api/v1/cube/menus/${menuId}/fields`,
    {
      params: { app_id: appId, system_id: systemId },
    },
  );
  const body = unwrap(data, 'CUBE 字段列表加载失败');
  return {
    form_title: body.form_title ?? null,
    fields: Array.isArray(body.fields) ? body.fields : [],
  };
}

export async function previewCubeMenu(
  appId: number,
  systemId: number,
  menuId: number,
  fieldCodes?: string[],
): Promise<{ columns: string[]; rows: Array<Record<string, unknown>>; row_count: number }> {
  const { data } = await http.post<
    ApiBody<{ columns?: string[]; rows?: Array<Record<string, unknown>>; row_count?: number }>
  >(`/api/v1/cube/menus/${menuId}/preview`, {
    app_id: appId,
    system_id: systemId,
    field_codes: fieldCodes && fieldCodes.length > 0 ? fieldCodes : undefined,
  });
  const body = unwrap(data, 'CUBE 预览加载失败');
  return {
    columns: Array.isArray(body.columns) ? body.columns : [],
    rows: Array.isArray(body.rows) ? body.rows : [],
    row_count: typeof body.row_count === 'number' ? body.row_count : 0,
  };
}

export async function registerCubeMenuDataset(
  appId: number,
  payload: {
    system_id: number;
    column_id: number;
    dataset_name: string;
    app_name?: string;
    app_code?: string;
    menu_name?: string;
    group_path?: string[];
    fields: Array<{ field_code: string; field_name: string; field_type: string }>;
  },
): Promise<{ source_code: string; source_name: string }> {
  const { data } = await http.post<ApiBody<{ source_code: string; source_name: string }>>(
    '/api/v1/datasets/cube-menu',
    { app_id: appId, ...payload },
  );
  return unwrap(data, 'CUBE 数据源注册失败');
}
