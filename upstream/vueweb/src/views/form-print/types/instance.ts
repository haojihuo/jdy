export interface FormInstanceMeta {
  /** 单据填写人（平台 user_id，对应实例 created_by / X-User-Id） */
  created_by?: number | null;
  created_at?: string | null;
  updated_at?: string | null;
  index_id?: number | null;
  mongo_instance_id?: string | null;
  /** 已解析的填写人显示名（可选，预览前填入） */
  created_by_name?: string | null;
}

export interface FormInstanceData {
  root_values?: Record<string, unknown>;
  subform_values?: Record<string, Array<Record<string, unknown>>>;
  /** 单据系统字段：填写人/时间等（来自表单实例接口，非打印微服务） */
  meta?: FormInstanceMeta;
}
