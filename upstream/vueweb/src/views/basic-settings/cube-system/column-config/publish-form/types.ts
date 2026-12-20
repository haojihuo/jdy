import type { PickerMember } from '@/features/member-picker';

export type PublishMemberScope = 'all' | 'custom';

/** 栏目发布目标（流程表单在树里 kind=form，通过 formType=flow 区分） */
export type ColumnPublishKind = 'form' | 'flow_form' | 'aggregate' | 'dashboard' | 'custom_page';

export interface PublishDataScopeOption {
  label: string;
  value: string;
}

export interface FormPermissionBlockModel {
  id: string;
  name?: string;
  dataScope: string;
  memberScope: PublishMemberScope;
  members: PickerMember[];
}

export interface PageMemberPermissionModel {
  memberScope: PublishMemberScope;
  members: PickerMember[];
}

export interface MemberPickerContext {
  scene: string;
  systemId: number;
  columnId: number;
  nodeId: string;
}
