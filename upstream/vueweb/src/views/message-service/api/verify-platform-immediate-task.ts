import type { TaskMessageDTO } from './message-task';
import { MAX_PLATFORM_COMPANIES } from './platform-company-directory';

function csvIds(raw: string | undefined): string[] {
  return [
    ...new Set(
      String(raw || '')
        .split(',')
        .map((id) => id.trim())
        .filter(Boolean),
    ),
  ];
}

function sameIds(actual: string[], expected: string[]): boolean {
  return actual.length === expected.length && expected.every((id) => actual.includes(id));
}

/**
 * 即时发送前核对已落库任务的企业范围 / 接收对象。
 * 全部企业由 crontab 创建时重新生成名单，但即时发送前仍须与创建前完整目录一致。
 * 两套目录不一致时无法证明没有漏发，应停在已创建未发送状态，等待后端核对。
 * 平台 pushmessage 按已保存的范围和角色在服务端展开，只能调用一次。
 */
export function verifyPlatformImmediateTask(
  task: TaskMessageDTO,
  expected: {
    enterpriseScope: string;
    companyIds: string[];
    receiveTargets: string;
  },
): string | null {
  if (task.sendcompany !== expected.enterpriseScope) {
    return '任务未保存正确的企业范围';
  }
  const savedCompanyIds = csvIds(task.sendcompanyids);
  if (savedCompanyIds.some((id) => !/^\d+$/.test(id) || Number(id) <= 0)) {
    return '任务保存的企业名单包含无效 ID';
  }
  if (expected.enterpriseScope === 'all') {
    if (!savedCompanyIds.length) return '任务未保存全部企业名单';
    if (savedCompanyIds.length > MAX_PLATFORM_COMPANIES) return '任务企业名单超过即时发送安全上限';
    if (!sameIds(savedCompanyIds, [...new Set(expected.companyIds)])) {
      return '任务保存的全部企业名单与创建前目录不一致';
    }
  } else if (!sameIds(savedCompanyIds, [...new Set(expected.companyIds)])) {
    return '任务保存的指定企业名单与创建配置不一致';
  }
  if (task.sendman !== expected.receiveTargets) {
    return '任务保存的接收对象与创建配置不一致';
  }
  return null;
}
