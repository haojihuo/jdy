export type { TreeNode, TreeNodeKind } from '@/service/api/system-column';

export type RuntimeMode = 'data-manage' | 'create-only';

export interface FdEntry {
  formId: string;
  parentId: string;
  title: string;
  schema: {
    formSchema?: { title?: string };
    fieldSchema?: Array<{
      id: string;
      type: string;
      label: string;
      code: string;
      /** 扁平 schema：子字段指向父 tabs/subform 的 id */
      parentId?: string | null;
      /** 仅在 tabs 容器下：归属的标签页 id */
      tabId?: string | null;
      order?: number;
      placeholder?: string;
      /** 基础设置 · 字段说明 */
      description?: string;
      /** 子表列宽：half | standard | double */
      subformWidth?: string;
      specialSettings?: {
        placeholder?: string;
        rows?: number;
        direction?: string;
        enableOptionColor?: boolean;
        /** 与 filterable 任一为 true 时 select 可检索 */
        showSearch?: boolean;
        filterable?: boolean;
        clearable?: boolean;
        options?: Array<{ label?: string; value?: string; color?: string }>;
        /** tabs 容器 */
        tabs?: Array<{ id: string; label: string }>;
        activeTabId?: string;
        /** subform 容器：默认行数与行数上下限（Cube） */
        defaultRows?: number;
        minRows?: number;
        maxRows?: number;
      };
    }>;
    widgetList?: Array<{
      id: string;
      type: string;
      label: string;
      name: string;
      placeholder?: string;
    }>;
  };
}

export interface DynamicTableColumn {
  key: string;
  label: string;
  type: string;
  /** 与表单设计器 `specialSettings.enableOptionColor` 一致 */
  enableOptionColor?: boolean;
  options?: Array<{ label: string; value: string; color?: string }>;
}

export interface ColumnSettingItem {
  key: string;
  label: string;
  type: string;
  checked: boolean;
  fixed?: boolean;
  enableOptionColor?: boolean;
  options?: Array<{ label: string; value: string; color?: string }>;
}

export interface SelectedFdFieldItem {
  id: string;
  label: string;
  type: string;
  name: string;
  placeholder: string;
  rows?: number;
  /** select / multi_select / radio / checkbox：与设计器「彩色」开关一致 */
  enableOptionColor?: boolean;
  options?: Array<{ label: string; value: string; color?: string }>;
  /** 子表列字段列宽预设 */
  subformWidth?: string;
}

export type { PersistedFileItem as CubePersistedFileItem } from '@/views/form-designer/types/persisted-file';

export type DynamicTableRow = Record<string, string | number> & { id: number };

/** `schema.fieldSchema` 单项，供 Cube 按 parentId/tabId 过滤 */
export type FdFieldSchemaItem = NonNullable<NonNullable<FdEntry['schema']['fieldSchema']>[number]>;

/** 高级搜索面板控件类型 */
export type AdvancedSearchControlKind =
  | 'input'
  | 'date'
  | 'datetime'
  | 'daterange'
  | 'select'
  | 'multiselect';

/** 高级搜索：由 fieldSchema 顶层可搜索字段派生的元数据 */
export interface AdvancedSearchFieldMeta {
  /** 与表格行、dynamicTableColumns.key 一致：code 优先，否则 id */
  key: string;
  schemaFieldId: string;
  label: string;
  type: string;
  control: AdvancedSearchControlKind;
  options: Array<{ label: string; value: string }>;
  dateFormat: string;
  dateValueFormat: string;
  /** 仅 date_range：Element Plus DatePicker type */
  dateRangePickerType?: 'daterange' | 'datetimerange';
  /**
   * 仅 number。百分比搜索按列表显示文本填写，请求原样提交这段文本。
   * 非接口模式用小数位把行值格式化后再包含；接口模式的格式由服务端从字段定义读取。
   */
  numberDisplay?: {
    formatType: 'number' | 'percent';
    decimalEnabled: boolean;
    precision: number;
  };
}
