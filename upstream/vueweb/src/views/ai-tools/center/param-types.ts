import type { Component } from 'vue';
import {
  Calendar,
  CircleCheck,
  Clock,
  CollectionTag,
  Document,
  DocumentCopy,
  EditPen,
  Files,
  Grid,
  List,
  Notebook,
  OfficeBuilding,
  Picture,
  PictureFilled,
  Switch,
  Tickets,
  User,
} from '@element-plus/icons-vue';
import type { AiParamSpec, AiParamType } from '@/service/api/ai-tools';
import { extName } from '@/utils/ext-name';

/** 搭建器左侧「控件」面板：每种参数类型一张卡片 */
export interface ParamTypeMeta {
  type: AiParamType;
  label: string;
  icon: Component;
  hint: string;
  /** 能否当出参（图片 / 文件 / 整条记录 / 原始 JSON 不能让 AI 产出） */
  outputOk: boolean;
  /** 对应表单里的哪些控件 */
  controls: string;
}

export const PARAM_TYPE_METAS: ParamTypeMeta[] = [
  { type: 'text', label: '单行文本', icon: EditPen, hint: '名称、编号、型号等短文本', outputOk: true, controls: '单行文本 / 流水号' },
  { type: 'long_text', label: '多行文本', icon: Document, hint: '描述、整改措施、说明', outputOk: true, controls: '多行文本 / 富文本' },
  { type: 'number', label: '数字', icon: Tickets, hint: '功率、数量、金额，AI 会去掉单位', outputOk: true, controls: '数字' },
  { type: 'date', label: '日期', icon: Calendar, hint: '出厂日期、有效期，统一成 YYYY-MM-DD', outputOk: true, controls: '日期时间' },
  { type: 'datetime', label: '日期时间', icon: Clock, hint: '精确到时分', outputOk: true, controls: '日期时间' },
  { type: 'boolean', label: '是 / 否', icon: Switch, hint: '是否合格、是否过期', outputOk: true, controls: '单选（是 / 否）' },
  { type: 'enum', label: '单选', icon: CircleCheck, hint: '只能从你给的选项里挑一个', outputOk: true, controls: '单选 / 下拉' },
  { type: 'multi_enum', label: '多选', icon: List, hint: '从选项里挑多个', outputOk: true, controls: '多选 / 下拉多选' },
  { type: 'image', label: '图片', icon: Picture, hint: '一张照片，交给视觉模型或 OCR', outputOk: false, controls: '图片上传' },
  { type: 'images', label: '多张图片', icon: PictureFilled, hint: '最多 6 张', outputOk: false, controls: '图片上传' },
  { type: 'file', label: '附件', icon: DocumentCopy, hint: '只传文件名与链接，不读内容', outputOk: false, controls: '附件' },
  { type: 'files', label: '多个附件', icon: Files, hint: '只传文件名与链接', outputOk: false, controls: '附件' },
  { type: 'table', label: '明细表', icon: Grid, hint: '多行多列，列在属性里定义', outputOk: true, controls: '子表' },
  { type: 'member', label: '成员', icon: User, hint: '以姓名文本传给 AI；暂不自动回填', outputOk: true, controls: '成员' },
  { type: 'department', label: '部门', icon: OfficeBuilding, hint: '以部门名文本传给 AI；暂不自动回填', outputOk: true, controls: '部门' },
  { type: 'json', label: '整张表单', icon: Notebook, get hint() {
    return `把当前记录所有字段一起给 AI（检查类${extName.tool}常用）`;
  }, outputOk: false, controls: '—' },
];

export const PARAM_TYPE_META_MAP: Record<AiParamType, ParamTypeMeta> = Object.fromEntries(PARAM_TYPE_METAS.map((m) => [m.type, m])) as Record<
  AiParamType,
  ParamTypeMeta
>;

/** 明细表的列可用类型（不允许嵌套明细表 / 图片 / 附件） */
export const TABLE_COLUMN_TYPES: AiParamType[] = ['text', 'long_text', 'number', 'date', 'datetime', 'boolean', 'enum', 'multi_enum'];

export const RECORD_ICON = CollectionTag;

export const KEY_PATTERN = /^[a-z][a-z0-9_]{0,31}$/;

/** 生成不与现有冲突的参数 key */
export function nextParamKey(prefix: 'in' | 'out' | 'c', existing: Iterable<string>): string {
  const used = new Set(existing);
  for (let i = 1; i < 1000; i += 1) {
    const k = `${prefix}${i}`;
    if (!used.has(k)) return k;
  }
  return `${prefix}${Date.now().toString(36)}`;
}

export function newParamSpec(type: AiParamType, key: string): AiParamSpec {
  const meta = PARAM_TYPE_META_MAP[type];
  const spec: AiParamSpec = { key, label: meta.label, type, required: false, description: '' };
  if (type === 'enum' || type === 'multi_enum') spec.enum = ['选项一', '选项二'];
  if (type === 'table') spec.item = [{ key: 'c1', label: '列一', type: 'text' }];
  return spec;
}

/** 把 spec 里的空字段去掉，发给后端时干净一点 */
export function compactParamSpec(spec: AiParamSpec): AiParamSpec {
  const out: AiParamSpec = { key: spec.key.trim(), label: spec.label.trim(), type: spec.type };
  if (spec.required) out.required = true;
  if (spec.description?.trim()) out.description = spec.description.trim();
  if ((spec.type === 'enum' || spec.type === 'multi_enum') && spec.enum) {
    out.enum = spec.enum.map((s) => String(s).trim()).filter(Boolean);
  }
  if (spec.type === 'table' && spec.item) out.item = spec.item.map(compactParamSpec);
  if (spec.default !== undefined && spec.default !== null && spec.default !== '') out.default = spec.default;
  // 判断类标记：选项 / 是否 后端会强制为 true，这里只需带上创建者手动标的
  if (spec.judgement) out.judgement = true;
  return out;
}
