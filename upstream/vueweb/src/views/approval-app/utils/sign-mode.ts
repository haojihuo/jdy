/** 加签方式的说法；会签的「新增负责人」没有方向，就叫加签 */
const SIGN_MODE_LABEL: Record<string, string> = {
  before: '前加签',
  after: '后加签',
  parallel: '加签',
};

export function signLabel(mode: string): string {
  return SIGN_MODE_LABEL[mode] || '加签';
}
