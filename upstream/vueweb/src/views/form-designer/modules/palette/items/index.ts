import type { Component } from 'vue';
import type { FieldType } from '../../../types/schema';
import FieldAttachmentItem from './field-attachment-item.vue';
import FieldCheckboxItem from './field-checkbox-item.vue';
import FieldDateRangeItem from './field-date-range-item.vue';
import FieldDateTimeItem from './field-date-time-item.vue';
import FieldDepartmentMultiItem from './field-department-multi-item.vue';
import FieldDepartmentPickerItem from './field-department-picker-item.vue';
import FieldDividerItem from './field-divider-item.vue';
import FieldImageUploadItem from './field-image-upload-item.vue';
import FieldInputTextItem from './field-input-text-item.vue';
import FieldMemberMultiItem from './field-member-multi-item.vue';
import FieldMemberPickerItem from './field-member-picker-item.vue';
import FieldMultiSelectItem from './field-multi-select-item.vue';
import FieldNumberItem from './field-number-item.vue';
import FieldRadioItem from './field-radio-item.vue';
import FieldQueryItem from './field-query-item.vue';
import FieldRichTextItem from './field-rich-text-item.vue';
import FieldSelectDataItem from './field-select-data-item.vue';
import FieldSelectItem from './field-select-item.vue';
import FieldSerialNumberItem from './field-serial-number-item.vue';
import FieldSubformItem from './field-subform-item.vue';
import FieldTabsItem from './field-tabs-item.vue';
import FieldTextareaItem from './field-textarea-item.vue';

export const paletteItemComponentMap: Record<FieldType, Component> = {
  input_text: FieldInputTextItem,
  textarea: FieldTextareaItem,
  number: FieldNumberItem,
  date_time: FieldDateTimeItem,
  date_range: FieldDateRangeItem,
  radio: FieldRadioItem,
  checkbox: FieldCheckboxItem,
  select: FieldSelectItem,
  multi_select: FieldMultiSelectItem,
  member_picker: FieldMemberPickerItem,
  member_multi: FieldMemberMultiItem,
  department_picker: FieldDepartmentPickerItem,
  department_multi: FieldDepartmentMultiItem,
  subform: FieldSubformItem,
  select_data: FieldSelectDataItem,
  query: FieldQueryItem,
  attachment: FieldAttachmentItem,
  image_upload: FieldImageUploadItem,
  rich_text: FieldRichTextItem,
  divider: FieldDividerItem,
  serial_number: FieldSerialNumberItem,
  tabs: FieldTabsItem,
};
