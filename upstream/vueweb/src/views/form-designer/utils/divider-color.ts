export function resolveDividerTitleColor(style: string, value: unknown): string {
  const customColor = String(value ?? '').trim();
  if (customColor) return customColor;
  return ['jd-gradient-slash-09', 'gradient', 'jd-ribbon-12', 'ribbon', 'ribbon_title'].includes(
    style,
  )
    ? '#ffffff'
    : '#5b7cf2';
}
