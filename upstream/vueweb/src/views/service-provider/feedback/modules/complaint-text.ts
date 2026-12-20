import type { Complaint, ComplaintTarget, ComplaintTargets } from '@/service/api/partner-score';

/**
 * 「我的投诉」给企业客户看的文字（纯函数，便于单测）。
 * 平台和服务商后台用的是「受理 / 申辩 / 裁定」这套词；客户不熟，这里换成大白话，不影响那两端。
 */

export const TYPE_TEXT: Record<Api.PartnerScore.ComplaintType, string> = {
  SLOW_RESPONSE: '回复慢，或联系不上',
  DELIVERY_OVERDUE: '没有按约定的时间交付',
  QUALITY: '做出来的和约定的不一样',
  ATTITUDE: '服务态度不好',
  OVERCHARGE: '乱收费，或临时加价',
  DIVERSION: '要求绕开平台私下交易',
  DATA_ABUSE: '泄露或乱用我们的数据',
  FALSE_CLAIM: '宣传或资质不真实',
  OTHER: '其他问题',
};

/** 已上传的附件：单子上只存 id，文件名只在上传时显示 */
export interface UploadedFile {
  id: string;
  name: string;
}

type TagType = 'info' | 'primary' | 'warning' | 'success' | 'danger';

export const STATUS_TEXT: Record<Api.PartnerScore.ComplaintStatus, { label: string; type: TagType }> = {
  SUBMITTED: { label: '等平台受理', type: 'info' },
  ACCEPTED: { label: '平台已受理', type: 'primary' },
  NOT_ACCEPTED: { label: '平台没有受理', type: 'info' },
  DEFENDING: { label: '等服务商说明', type: 'warning' },
  MEDIATING: { label: '平台调解中', type: 'warning' },
  RULED: { label: '已有结论', type: 'primary' },
  APPEALING: { label: '服务商申诉中', type: 'warning' },
  CLOSED: { label: '已结束', type: 'success' },
  WITHDRAWN: { label: '已撤回', type: 'info' },
};

export const RULING_TEXT: Record<Api.PartnerScore.Ruling, { label: string; type: TagType }> = {
  UPHELD: { label: '投诉成立', type: 'success' },
  PARTIAL: { label: '部分成立', type: 'warning' },
  REJECTED: { label: '投诉不成立', type: 'info' },
  SETTLED: { label: '双方和解', type: 'success' },
};

export const EMPTY_TEXT: Record<NonNullable<ComplaintTargets['empty_reason']>, string> = {
  NO_RELATION: '你的企业还没有和服务商合作过。只能投诉合作过的服务商。',
  EXPIRED: '合作都已结束超过 90 天，不能再投诉了。仍需要帮助，请联系平台客服。',
  NOT_CONTACT: '这些合作不是你对接的。请让企业超管、管理员，或这次合作的对接人来投诉。',
};

/** 处理中：可以补充、撤回 */
export const isOpen = (c: Pick<Complaint, 'status'>) => ['SUBMITTED', 'ACCEPTED', 'DEFENDING', 'MEDIATING'].includes(c.status);

const day = (v: string | null | undefined) => (v ?? '').slice(0, 10);

/** 选投诉对象时的一行：同一家可能合作过几次，用时间区分（同一时间和同一家只会有一个进行中的合作） */
export function targetText(t: ComplaintTarget): string {
  const kind = t.kind === 'delegation' ? `委托单 ${t.ref_id}` : '合作';
  const when = t.status === 'ENDED' && t.ended_at ? `${day(t.ended_at)} 结束` : `${day(t.started_at) ? `${day(t.started_at)} 开始，` : ''}进行中`;
  return `${kind} · ${when}`;
}

/** 一句话说清现在到哪一步、客户接下来等什么 */
export function progressText(c: Complaint, now = new Date()): string {
  const due = c.sla_due_at && new Date(c.sla_due_at) > now ? day(c.sla_due_at) : '';
  const ruling = c.ruling ? RULING_TEXT[c.ruling]?.label : '';
  const late = c.escalated ? '处理比预计的慢，平台主管已在跟进。' : '';
  switch (c.status) {
    case 'SUBMITTED':
      return `平台已收到你的投诉${due ? `，最晚 ${due} 告诉你是否受理` : '，正在安排受理'}。${late}`;
    case 'ACCEPTED':
    case 'DEFENDING':
      return `平台已受理，正在听服务商说明情况${due ? `，预计 ${due} 前给出结论` : ''}。${late}`;
    case 'MEDIATING':
      return `平台正在调解，方案见下面的处理记录。同意就点「接受调解」；不同意请补充说明，平台会继续处理。${late}`;
    case 'NOT_ACCEPTED':
      return '平台没有受理这次投诉，原因见下面的处理记录。有新的材料可以重新投诉。';
    case 'RULED':
      return `平台的结论：${ruling || '已给出'}。服务商可以${c.appeal_due_at ? `在 ${day(c.appeal_due_at)} 前` : ''}申诉一次，没有申诉就自动结束，你不用再操作。`;
    case 'APPEALING':
      return `平台的结论：${ruling || '已给出'}。服务商不服，平台正在换一个人复核。`;
    case 'WITHDRAWN':
      return '你们已经撤回了这次投诉，平台不再处理。';
    default:
      return ruling ? `处理结束，结论：${ruling}。` : '处理结束。';
  }
}

/** 进度条：提交 → 平台受理 → 服务商说明 → 平台给结论 → 结束；返回已完成的步数 */
export function stepOf(c: Pick<Complaint, 'status'>): number {
  return { SUBMITTED: 1, NOT_ACCEPTED: 1, ACCEPTED: 2, DEFENDING: 2, MEDIATING: 3, RULED: 4, APPEALING: 4, WITHDRAWN: 4, CLOSED: 5 }[c.status] ?? 0;
}

/** 处理记录里的后台用语换成客户看得懂的 */
export function logText(action: string): string {
  return action
    .replace(/伙伴/g, '服务商')
    .replace('视为放弃申辩', '视为放弃说明')
    .replace('提交申辩', '提交了情况说明')
    .replace('（补充）申辩', '补充说明')
    .replace('申辩超时', '没有按时说明情况')
    .replace(/申辩/g, '说明情况')
    .replace('裁定：', '平台结论：')
    .replace('撤诉', '撤回投诉')
    .replace('立案', '登记投诉');
}
