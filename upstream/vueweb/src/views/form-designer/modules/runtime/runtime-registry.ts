import { type Component, defineAsyncComponent } from 'vue';
import type { FieldType } from '@/views/form-designer/types/schema';
import CheckboxControl from './controls/checkbox-control.vue';
import DateRangeControl from './controls/date-range-control.vue';
import DateTimeControl from './controls/date-time-control.vue';
import MultiSelectControl from './controls/multi-select-control.vue';
import NumberControl from './controls/number-control.vue';
import RadioControl from './controls/radio-control.vue';
import SelectControl from './controls/select-control.vue';
import TextControl from './controls/text-control.vue';
import TextareaControl from './controls/textarea-control.vue';

const RichTextControl = defineAsyncComponent(() => import('./controls/rich-text-control.vue'));
const AttachmentControl = defineAsyncComponent(() => import('./controls/attachment-control.vue'));
const ImageUploadControl = defineAsyncComponent(
  () => import('./controls/image-upload-control.vue'),
);
const DepartmentControl = defineAsyncComponent(() => import('./controls/department-control.vue'));
const MemberControl = defineAsyncComponent(() => import('./controls/member-control.vue'));
const DividerControl = defineAsyncComponent(() => import('./controls/divider-control.vue'));
const SerialNumberControl = defineAsyncComponent(
  () => import('./controls/serial-number-control.vue'),
);
const SelectDataControl = defineAsyncComponent(() => import('./controls/select-data-control.vue'));
const QueryControl = defineAsyncComponent(() => import('./controls/query-control.vue'));

/** FieldType → 运行态字段组件 */
export type RuntimeFieldComponent = Component;

export const runtimeRegistry: Partial<Record<FieldType, RuntimeFieldComponent>> = {
  input_text: TextControl,
  textarea: TextareaControl,
  number: NumberControl,
  date_time: DateTimeControl,
  date_range: DateRangeControl,
  radio: RadioControl,
  select: SelectControl,
  checkbox: CheckboxControl,
  multi_select: MultiSelectControl,
  rich_text: RichTextControl,
  attachment: AttachmentControl,
  image_upload: ImageUploadControl,
  department_picker: DepartmentControl,
  department_multi: DepartmentControl,
  member_picker: MemberControl,
  member_multi: MemberControl,
  divider: DividerControl,
  serial_number: SerialNumberControl,
  select_data: SelectDataControl,
  query: QueryControl,
};
