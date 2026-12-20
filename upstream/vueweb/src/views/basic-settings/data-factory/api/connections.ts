import { http } from './http';

export type ExternalConnection = {
  id: number;
  connection_name: string;
  db_type: string;
  host: string;
  port: number;
  default_database: string | null;
  username: string;
  has_password: boolean;
  status: number;
  updated_at?: string;
};

export type RemoteTable = {
  table_name: string;
  table_comment: string | null;
};

export type RemoteColumn = {
  column_name: string;
  data_type: string;
  column_type: string;
  field_type: string;
  is_nullable: boolean;
  column_comment: string | null;
  ordinal_position: number;
};

export type SelectedDbField = {
  source_column_name: string;
  field_name: string;
  field_code: string;
  field_type: string;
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

export async function listConnections(
  appId: number,
  keyword?: string,
): Promise<ExternalConnection[]> {
  const { data } = await http.get<ApiBody<ExternalConnection[]>>('/api/v1/connections', {
    params: { app_id: appId, keyword: keyword || undefined },
  });
  const rows = unwrap(data, '连接列表加载失败');
  return Array.isArray(rows) ? rows : [];
}

export async function createConnection(
  appId: number,
  payload: {
    connection_name: string;
    host: string;
    port?: number;
    default_database?: string;
    username: string;
    password: string;
  },
): Promise<ExternalConnection> {
  const { data } = await http.post<ApiBody<ExternalConnection>>('/api/v1/connections', {
    app_id: appId,
    ...payload,
  });
  return unwrap(data, '创建连接失败');
}

export async function updateConnection(
  appId: number,
  connectionId: number,
  payload: Partial<{
    connection_name: string;
    host: string;
    port: number;
    default_database: string;
    username: string;
    password: string;
  }>,
): Promise<ExternalConnection> {
  const { data } = await http.put<ApiBody<ExternalConnection>>(
    `/api/v1/connections/${connectionId}`,
    {
      app_id: appId,
      ...payload,
    },
  );
  return unwrap(data, '更新连接失败');
}

export async function deleteConnection(appId: number, connectionId: number): Promise<void> {
  const { data } = await http.delete<ApiBody<null>>(`/api/v1/connections/${connectionId}`, {
    params: { app_id: appId },
  });
  unwrap(data, '删除连接失败');
}

export async function testConnection(
  appId: number,
  payload: {
    connection_id?: number;
    host?: string;
    port?: number;
    database_name?: string;
    username?: string;
    password?: string;
  },
): Promise<void> {
  const { data } = await http.post<ApiBody<null>>('/api/v1/connections/test', {
    app_id: appId,
    ...payload,
  });
  unwrap(data, '连接测试失败');
}

export async function listRemoteTables(
  appId: number,
  connectionId: number,
  databaseName: string,
): Promise<RemoteTable[]> {
  const { data } = await http.get<ApiBody<{ tables: RemoteTable[] }>>(
    `/api/v1/connections/${connectionId}/tables`,
    { params: { app_id: appId, database_name: databaseName } },
  );
  const body = unwrap(data, '表列表加载失败');
  return Array.isArray(body.tables) ? body.tables : [];
}

export async function listRemoteFields(
  appId: number,
  connectionId: number,
  databaseName: string,
  tableName: string,
): Promise<RemoteColumn[]> {
  const { data } = await http.get<ApiBody<{ fields: RemoteColumn[] }>>(
    `/api/v1/connections/${connectionId}/tables/${encodeURIComponent(tableName)}/fields`,
    { params: { app_id: appId, database_name: databaseName } },
  );
  const body = unwrap(data, '字段列表加载失败');
  return Array.isArray(body.fields) ? body.fields : [];
}

export async function createDatabaseDataset(
  appId: number,
  payload: {
    dataset_name: string;
    connection_id: number;
    database_name: string;
    table_name: string;
    sync_mode?: string;
    fields: SelectedDbField[];
  },
): Promise<{ source_code: string; dataset_name: string; dataset_code: string }> {
  const { data } = await http.post<
    ApiBody<{ source_code: string; dataset_name: string; dataset_code: string }>
  >('/api/v1/datasets/database', {
    app_id: appId,
    ...payload,
    fields: payload.fields.map((f) => ({
      source_column_name: f.source_column_name,
      field_name: f.field_name,
      field_code: f.field_code,
      field_type: f.field_type,
    })),
  });
  return unwrap(data, '创建数据集失败');
}
