/** 运行态上传字段持久化结构（不含 File） */
export interface PersistedFileItem {
  name: string;
  size: number;
  type: string;
  uid: string;
  /** OSS 文件 id：入库主键，后续可凭此换取访问地址 */
  id?: number;
  /** 访问地址：OSS 上传成功后为可访问 URL；上传中为本地 objectURL 预览 */
  url?: string;
  /** 上传状态（仅会话内使用，落库可忽略） */
  status?: 'uploading' | 'success' | 'fail';
}
