import type { FormSchema } from './schema';

export type FormSchemaConfig = FormSchema['formSchema'];

export type FieldSchemaItem = FormSchema['fieldSchema'][number];

export type RuntimeState = FormSchema['runtimeState'];

export interface FormSchemaPayload {
  formId: string;
  parentId: string;
  title: string;
  schema: {
    formSchema: FormSchemaConfig;
    fieldSchema: FieldSchemaItem[];
    runtimeState: RuntimeState;
  };
}
