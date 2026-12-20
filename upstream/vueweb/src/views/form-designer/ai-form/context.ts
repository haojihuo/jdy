import type { AiFormDsl, AiFormDslField } from './types';

export type AiFormActionType = 'create_form' | 'add_field' | 'update_layout' | 'unknown';

interface AiFormContext {
  hasForm: boolean;
  formName: string;
  dsl: AiFormDsl | null;
  lastAction: AiFormActionType;
}

interface AiFormActionResult {
  action: AiFormActionType;
  reason: string;
}

const CREATE_FORM_KEYWORDS = ['生成', '创建', '新建', '做一个', '搭建', '设计一个'];
const UPDATE_LAYOUT_KEYWORDS = ['单列', '双列', '三列', '四列', '布局'];

export function createEmptyAiFormContext(): AiFormContext {
  return {
    hasForm: false,
    formName: '',
    dsl: null,
    lastAction: 'unknown',
  };
}

export function createAiFormContextFromDsl(dsl: AiFormDsl): AiFormContext {
  return {
    hasForm: true,
    formName: dsl.formName,
    dsl,
    lastAction: 'create_form',
  };
}

function normalizeAiFormInput(input: string): string {
  return input.trim().replace(/\s+/g, '');
}

export function inferAiFormAction(input: string, context: AiFormContext): AiFormActionResult {
  const normalizedInput = normalizeAiFormInput(input);
  if (!normalizedInput) {
    return { action: 'unknown', reason: '输入为空' };
  }

  if (
    UPDATE_LAYOUT_KEYWORDS.some((keyword) => normalizedInput.includes(keyword)) &&
    context.hasForm
  ) {
    return { action: 'update_layout', reason: '当前已有表单，并命中布局关键词' };
  }

  if (CREATE_FORM_KEYWORDS.some((keyword) => normalizedInput.includes(keyword))) {
    return { action: 'create_form', reason: '命中新建表单关键词' };
  }

  if (context.hasForm) {
    return {
      action: 'add_field',
      reason: '当前已有表单，未命中新建关键词，默认作为新增字段处理',
    };
  }

  return { action: 'create_form', reason: '当前没有表单，默认作为新建表单处理' };
}

export function createFieldFromText(input: string): AiFormDslField {
  const label = normalizeAiFormInput(input);
  return {
    label,
    component: inferComponentByFieldLabel(label),
    required: false,
  };
}

function inferComponentByFieldLabel(label: string): string {
  if (label.includes('时间') || label.includes('日期')) return 'date_time';
  if (label.includes('金额') || label.includes('数量') || label.includes('天数')) return 'number';
  if (label.includes('附件') || label.includes('上传')) return 'attachment';
  if (label.includes('原因') || label.includes('说明') || label.includes('备注')) return 'textarea';
  if (label.includes('部门')) return 'department_picker';
  if (label.includes('人员') || label.includes('申请人') || label.includes('审批人')) {
    return 'member_picker';
  }
  return 'input_text';
}

export function addFieldToAiFormContext(
  context: AiFormContext,
  field: AiFormDslField,
): AiFormContext {
  if (!context.dsl) return context;

  return {
    ...context,
    dsl: {
      ...context.dsl,
      fields: [...context.dsl.fields, field],
    },
    lastAction: 'add_field',
  };
}

export function updateAiFormLayout(context: AiFormContext, input: string): AiFormContext {
  if (!context.dsl) return context;

  const normalizedInput = normalizeAiFormInput(input);
  let layout: AiFormDsl['layout'] = context.dsl.layout;

  if (normalizedInput.includes('单列')) layout = 'single';
  else if (normalizedInput.includes('双列')) layout = 'double';
  else if (normalizedInput.includes('三列')) layout = 'triple';
  else if (normalizedInput.includes('四列')) layout = 'quad';

  return {
    ...context,
    dsl: {
      ...context.dsl,
      layout,
    },
    lastAction: 'update_layout',
  };
}
