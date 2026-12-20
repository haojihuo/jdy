export type DividerAlign = 'left' | 'center' | 'right';

const ALL_ALIGNMENTS: readonly DividerAlign[] = ['left', 'center', 'right'];

export function getDividerAlignments(style: string): readonly DividerAlign[] {
  switch (style) {
    case 'jd-left-border-08':
    case 'left-border':
    case 'jd-arrow-10':
      return ['left'];
    case 'jd-gradient-slash-09':
    case 'gradient':
      return ['left', 'center'];
    case 'jd-center-decor-11':
    case 'center':
    case 'rounded_title':
    case 'jd-ribbon-12':
    case 'ribbon':
    case 'ribbon_title':
    case 'jd-diamond-13':
      return ['center'];
    default:
      return ALL_ALIGNMENTS;
  }
}

export function resolveDividerAlign(style: string, value: unknown): DividerAlign {
  const allowed = getDividerAlignments(style);
  const align = String(value ?? '').trim() as DividerAlign;
  return allowed.includes(align) ? align : allowed[0];
}
