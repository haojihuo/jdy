import type { DocgenField, DocgenNotifyConfig } from '@/service/api/docgen';
import { fetchDepartmentPickerData } from '@/features/department-picker/service/department-api';
import { fetchMemberPickerData } from '@/features/member-picker/service/member-api';
import type { PickerMember } from '@/features/member-picker/types';
import { labelsToTokens, tokenLabels, tokensToLabels } from './automation-text';

/** 编辑框里的「发站内通知」：人和部门带着名字，标题、正文里的字段写的是名称 */
export interface NotifyForm {
  title: string;
  content: string;
  /** member = 名册里的这个人；没有就是已经不在企业里了 */
  users: Array<{ id: number; name: string; member?: PickerMember }>;
  depts: Array<{ id: number; name: string }>;
  roles: string[];
  submitter: boolean;
  fields: string[];
  link: 'source' | 'target';
}

/** 没改过标题时用的标题：生成单据的，收到的人要处理的是生成出来的那张 */
export function defaultTitle(sourceName: string, targetName = ''): string {
  if (targetName) return `有新的「${targetName}」待处理`.slice(0, 50);
  return sourceName ? `有新的「${sourceName}」`.slice(0, 50) : '';
}

/** 新建时的默认内容：标题说清是哪张表单，正文带上前几个字段 */
export function emptyNotify(sourceName = '', fields: DocgenField[] = []): NotifyForm {
  const labels = tokenLabels(fields);
  const shown = fields.filter((f) => ['serial_number', 'input_text', 'select', 'radio', 'date_time', 'number', 'member_picker'].includes(f.type)).slice(0, 3);
  return {
    title: defaultTitle(sourceName),
    content: [`「${sourceName}」有一张新单据。`, ...shown.map((f) => `${f.label}：{{${labels.get(f.id)}}}`)].join('\n').slice(0, 500),
    users: [],
    depts: [],
    roles: [],
    submitter: false,
    fields: [],
    link: 'source',
  };
}

/** 存着的设置 → 编辑框。人名、部门名现查；查不到也不影响编辑（保存的仍是编号） */
export async function notifyFromConfig(config: DocgenNotifyConfig, fields: DocgenField[]): Promise<NotifyForm> {
  const labels = tokenLabels(fields);
  const users = config.to?.users ?? [];
  const depts = config.to?.depts ?? [];
  const [people, org] = await Promise.all([
    users.length ? fetchMemberPickerData() : null,
    depts.length ? fetchDepartmentPickerData().catch(() => null) : null,
  ]);
  const byUser = new Map((people?.members ?? []).map((m) => [m.platformUserId, m]));
  // 名册整个没取到（接口出错）时不能说人「已经不在企业里」：给一个只有编号的占位
  const rosterFailed = users.length > 0 && !people?.members.length;
  const placeholder = (id: number): PickerMember => ({
    id: `u${id}`,
    name: `成员 #${id}`,
    jobNo: '',
    department: '',
    orgId: '',
    permissionRole: 'employee',
    status: 'normal',
    platformUserId: id,
  });
  const known = new Set(fields.map((f) => f.id));
  return {
    title: tokensToLabels(config.title ?? '', labels),
    content: tokensToLabels(config.content ?? '', labels),
    users: users.map((id) => {
      const member = byUser.get(id) ?? (rosterFailed ? placeholder(id) : undefined);
      return { id, name: member?.name ?? '', member };
    }),
    depts: depts.map((id) => ({ id, name: org?.flat.find((d) => Number(d.id) === id)?.name ?? '' })),
    roles: [...(config.to?.roles ?? [])],
    submitter: config.to?.submitter === true,
    fields: (config.to?.fields ?? []).filter((id) => known.has(id)),
    link: config.link === 'target' ? 'target' : 'source',
  };
}

/** 编辑框 → 要提交的设置；没填好的写进 errors */
export function notifyToConfig(input: { form: NotifyForm; fields: DocgenField[]; canLinkTarget: boolean }, errors: string[]): DocgenNotifyConfig {
  const { form, fields, canLinkTarget } = input;
  const labels = tokenLabels(fields);
  const title = labelsToTokens(form.title.trim(), labels);
  const content = labelsToTokens(form.content.trim(), labels);
  if (!form.users.length && !form.depts.length && !form.roles.length && !form.submitter && !form.fields.length) errors.push('还没有选通知谁');
  if (!title.text) errors.push('通知的标题还没有写');
  if (!content.text) errors.push('通知的正文还没有写');
  const unknown = [...new Set([...title.unknown, ...content.unknown])];
  if (unknown.length) errors.push(`通知里的「${unknown.join('」「')}」不是这张表单现在的字段，请删掉，或者用「插入单据里的内容」重新选`);
  return {
    enabled: true,
    title: title.text,
    content: content.text,
    to: { users: form.users.map((u) => u.id), roles: form.roles, depts: form.depts.map((d) => d.id), submitter: form.submitter, fields: form.fields },
    link: canLinkTarget ? form.link : 'source',
  };
}

/** 通知谁，念给人听的 */
export function recipientNames(form: NotifyForm, roles: Array<{ value: string; label: string }>, fields: DocgenField[]): string[] {
  return [
    ...(form.submitter ? ['提交的人'] : []),
    ...form.roles.map((r) => `全部${roles.find((x) => x.value === r)?.label ?? '管理员'}`),
    ...form.users.map((u) => u.name || `成员 #${u.id}`),
    ...form.depts.map((d) => d.name || `部门 #${d.id}`),
    ...form.fields.map((id) => `「${fields.find((f) => f.id === id)?.label ?? '成员字段'}」里选的人`),
  ];
}
