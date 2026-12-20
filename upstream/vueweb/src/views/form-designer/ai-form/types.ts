export interface AiFormDsl {
  formName: string;
  layout: 'single' | 'double' | 'triple' | 'quad';
  fields: AiFormDslField[];
}

export interface AiFormDslOption {
  label: string;
  color?: string;
}

export interface AiFormDslField {
  label: string;
  component: string;
  required?: boolean;
  options?: Array<string | AiFormDslOption>;
  placeholder?: string;
}
