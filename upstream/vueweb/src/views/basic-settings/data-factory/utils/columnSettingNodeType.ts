export function isColumnSettingNodeType(type: string | undefined): boolean {
  return type === 'filter' || type === 'field';
}
