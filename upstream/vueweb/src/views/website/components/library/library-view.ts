import type { InjectionKey } from 'vue';
import type { LibraryItemDto, LibrarySetDto } from '@/service/api/website';

/** 平台素材库（product/50）：把选中的图 / 套装写进首屏参数的纯函数（有单测 library-view.test.ts）。 */

type Bag = Record<string | number, unknown>;

export interface LibraryPick {
  item: LibraryItemDto;
  /** 换图之前的值 */
  previous: string;
  owner: Bag;
  name: string;
}
export const LIBRARY_PICK_KEY: InjectionKey<(p: LibraryPick) => void> = Symbol('website-library-pick');

/** 首屏是居中、选的图却适合文字靠左：选图处给提示和「改成靠左」。只提示，不替客户改。 */
export interface LibraryAlign {
  needsLeft: (item: LibraryItemDto, name: string) => boolean;
  toLeft: () => void;
}
export const LIBRARY_ALIGN_KEY: InjectionKey<LibraryAlign> = Symbol('website-library-align');

/** 视频背景用的是封面图（poster），其余样式用幻灯片的图（image）；没在用的那张不提示 */
export function needsLeft(props: Bag, variant: string, name: string, item: LibraryItemDto): boolean {
  return props.align === 'center' && item.align === 'left' && name === (variant === 'video' ? 'poster' : 'image');
}

const DEFAULT_OVERLAY = 35;
const MAX_SLIDES = 6;

const isBag = (v: unknown): v is Bag => Boolean(v) && typeof v === 'object' && !Array.isArray(v);

/**
 * 单张换图之后的配套改动（图片引用本身已经写好）：
 *   图片说明 —— 没写过、或还是上一张平台图自带的说明才换，客户自己写的不动；
 *   遮罩 —— 整个首屏共用，只加深不调浅（免得别的幻灯片看不清）；
 *   文字颜色 —— 回到「自动」，跟着新图走。
 */
export function applyLibraryItem(props: Bag, owner: Bag, name: string, item: LibraryItemDto, previousAlt: string): void {
  if (name === 'image') {
    const alt = typeof owner.image_alt === 'string' ? owner.image_alt.trim() : '';
    if (!alt || (previousAlt && alt === previousAlt)) owner.image_alt = item.alt;
    delete owner.text_color;
  }
  const now = typeof props.overlay === 'number' ? props.overlay : DEFAULT_OVERLAY;
  if (item.overlay > now) props.overlay = item.overlay;
}

export interface SetOptions {
  /** 现有张数比套装少：补足到一整套（新增的先沿用已有文字） */
  fill: boolean;
  /** 文字位置也按套装建议 */
  align: boolean;
}

/**
 * 换一整套：图片、图片说明、遮罩、文字颜色、间隔换成套装的；标题、副标题、按钮一个字不动。
 *   张数一样：一一对应；现有的多：全部保留，图片循环用；现有的少：fill 时补足，新增的复制已有幻灯片的文字（标题必填，不能留空）。
 */
export function applyLibrarySet(props: Bag, set: LibrarySetDto, opt: SetOptions): { slides: number; added: number; reused: boolean } {
  const pics = set.items;
  const slides: Bag[] = Array.isArray(props.slides) ? (props.slides as unknown[]).filter(isBag) : [];
  if (!pics.length) return { slides: slides.length, added: 0, reused: false };
  if (!slides.length) slides.push({ title: '在这里填写标题' });
  const had = slides.length;
  if (opt.fill) {
    while (slides.length < Math.min(pics.length, MAX_SLIDES)) slides.push(JSON.parse(JSON.stringify(slides[(slides.length - had) % had])) as Bag);
  }
  let overlay = 0;
  slides.forEach((s, i) => {
    const p = pics[i % pics.length];
    s.image = p.ref;
    s.image_alt = p.alt;
    delete s.text_color;
    overlay = Math.max(overlay, p.overlay);
  });
  props.slides = slides;
  props.overlay = overlay;
  props.interval = set.interval;
  if (opt.align) props.align = pics[0].align;
  return { slides: slides.length, added: slides.length - had, reused: slides.length > pics.length };
}

/** 换之前给用户看的一句话 */
export function setHint(have: number, size: number, fill: boolean): string {
  if (have === size) return `现有 ${have} 张幻灯片，和套装一一对应。`;
  if (have > size) return `现有 ${have} 张幻灯片，套装 ${size} 张：全部保留，图片循环使用，文字不会丢。`;
  return fill ? `现有 ${have} 张幻灯片，会补到 ${size} 张；新增的先沿用已有文字，换完再改。` : `现有 ${have} 张幻灯片，只换这 ${have} 张的图，不增加张数。`;
}

/** 来源链接只认 http(s) */
export function httpLink(v: string): string {
  return /^https?:\/\/[^\s<>"'\\]+$/i.test(v) ? v : '';
}
