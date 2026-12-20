<script setup lang="ts">
import { computed } from 'vue';
import { useThemeStore } from '@/store/modules/theme';
import { resolveDividerAlign } from '../../utils/divider-alignment';
import { resolveDividerTitleColor } from '../../utils/divider-color';

defineOptions({ name: 'DesignerDivider' });
const themeStore = useThemeStore();

type DividerStyleType =
  | 'jd-line-01'
  | 'jd-dashed-02'
  | 'jd-solid-03'
  | 'jd-heavy-04'
  | 'jd-left-border-08'
  | 'jd-gradient-slash-09'
  | 'jd-arrow-10'
  | 'jd-center-decor-11'
  | 'jd-ribbon-12'
  | 'jd-diamond-13';

const KNOWN_DIVIDER_STYLES = new Set<DividerStyleType>([
  'jd-line-01',
  'jd-dashed-02',
  'jd-solid-03',
  'jd-heavy-04',
  'jd-left-border-08',
  'jd-gradient-slash-09',
  'jd-arrow-10',
  'jd-center-decor-11',
  'jd-ribbon-12',
  'jd-diamond-13',
]);

const LEGACY_STYLE_TYPE_MAP: Record<string, DividerStyleType> = {
  solid: 'jd-line-01',
  dashed: 'jd-dashed-02',
  'left-border': 'jd-left-border-08',
  center: 'jd-center-decor-11',
  gradient: 'jd-gradient-slash-09',
  ribbon: 'jd-ribbon-12',
};

const LEGACY_DIVIDER_STYLE_MAP: Record<string, DividerStyleType> = {
  ribbon_title: 'jd-ribbon-12',
  rounded_title: 'jd-center-decor-11',
  basic_title: 'jd-line-01',
};

const props = defineProps<{
  field: {
    label?: string;
    title?: string;
    specialSettings?: Record<string, unknown>;
  };
}>();

const specialSettings = computed(() => props.field?.specialSettings || {});

const styleType = computed<DividerStyleType>(() => {
  const style = String(specialSettings.value.styleType ?? '').trim();
  if (KNOWN_DIVIDER_STYLES.has(style as DividerStyleType)) return style as DividerStyleType;
  const mapped = LEGACY_STYLE_TYPE_MAP[style];
  if (mapped) return mapped;
  const legacy = String(specialSettings.value.dividerStyle ?? '').trim();
  return LEGACY_DIVIDER_STYLE_MAP[legacy] ?? 'jd-line-01';
});

const align = computed(() => resolveDividerAlign(styleType.value, specialSettings.value.align));

const titleText = computed(() => {
  const byTitle = String(props.field?.title ?? '').trim();
  if (byTitle) return byTitle;
  const byLabel = String(props.field?.label ?? '').trim();
  if (byLabel) return byLabel;
  return '分割线';
});

function resolveLineColor(input: unknown): string {
  const raw = String(input ?? '').trim();
  if (!raw) return themeStore.themeColors.info;
  return raw;
}

function toAlphaColor(color: string, alpha: number, fallback = '#2080f0'): string {
  const safeAlpha = Math.min(1, Math.max(0, alpha));
  return `color-mix(in srgb, ${color || fallback} ${Number((safeAlpha * 100).toFixed(4))}%, transparent)`;
}

const cssVars = computed(() => {
  const lineColor = resolveLineColor(specialSettings.value.lineColor);
  return {
    '--fd-divider-line': lineColor,
    '--fd-divider-soft': toAlphaColor(lineColor, 0.2),
    '--fd-divider-medium': toAlphaColor(lineColor, 0.55),
    '--fd-divider-strong': lineColor,
    '--fd-divider-text': resolveDividerTitleColor(
      styleType.value,
      specialSettings.value.titleColor,
    ),
    '--fd-divider-bg-color': String(specialSettings.value.backgroundColor ?? 'transparent'),
    '--fd-divider-mt': `${Math.max(0, Number(specialSettings.value.marginTop ?? 18))}px`,
    '--fd-divider-mb': `${Math.max(0, Number(specialSettings.value.marginBottom ?? 14))}px`,
  };
});
</script>

<template>
  <div
    class="designer-divider"
    :class="[`designer-divider--${styleType}`, `designer-divider--align-${align}`]"
    :style="cssVars"
  >
    <span class="designer-divider__title">{{ titleText }}</span>
  </div>
</template>

<style scoped lang="scss">
.designer-divider {
  --fd-divider-line: #2080f0;
  --fd-divider-soft: rgba(32, 128, 240, 0.2);
  --fd-divider-medium: rgba(32, 128, 240, 0.55);
  --fd-divider-strong: #2080f0;
  --fd-divider-text: #5b7cf2;
  --fd-divider-bg-color: transparent;
  --fd-divider-mt: 18px;
  --fd-divider-mb: 14px;
  --fd-divider-stroke: 1px;
  --fd-divider-radius-sm: 4px;
  --fd-divider-radius-md: 8px;
  --fd-divider-radius-pill: 999px;
  --fd-divider-decor-alpha: 0.62;
  width: 100%;
  min-height: 34px;
  margin-top: var(--fd-divider-mt);
  margin-bottom: var(--fd-divider-mb);
  color: var(--fd-divider-text);
  background: transparent;
}

.designer-divider__title {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  min-height: 34px;
  padding: 0 14px;
  max-width: 100%;
  font-size: 14px;
  font-weight: 600;
  line-height: 1.3;
  color: var(--fd-divider-text);
}

.designer-divider.designer-divider--align-left {
  justify-content: flex-start;
  text-align: left;
}

.designer-divider.designer-divider--align-center {
  justify-content: center;
  text-align: center;
}

.designer-divider.designer-divider--align-right {
  justify-content: flex-end;
  text-align: right;
}

.designer-divider--jd-line-01 {
  position: relative;
  min-height: 36px;
  display: flex;
  align-items: center;
}

.designer-divider--jd-line-01::after {
  content: '';
  position: absolute;
  left: 0;
  right: 0;
  bottom: 6px;
  height: var(--fd-divider-stroke);
  background: var(--fd-divider-soft);
}

.designer-divider--jd-dashed-02 {
  position: relative;
  min-height: 36px;
  display: flex;
  align-items: center;
}

.designer-divider--jd-dashed-02::after {
  content: '';
  position: absolute;
  left: 0;
  right: 0;
  bottom: 6px;
  border-top: 1px dashed var(--fd-divider-medium);
}

.designer-divider--jd-solid-03 {
  display: flex;
  align-items: center;
  gap: 8px;
  min-height: 36px;
}

.designer-divider--jd-solid-03::after {
  content: '';
  flex: 1;
  min-width: 14px;
  height: 1px;
  background: var(--fd-divider-medium);
}

.designer-divider--jd-heavy-04 {
  position: relative;
  min-height: 36px;
  display: flex;
  align-items: center;
}

.designer-divider--jd-heavy-04::after {
  content: '';
  position: absolute;
  left: 0;
  right: 0;
  bottom: 6px;
  height: 2px;
  background: var(--fd-divider-strong);
}

.designer-divider--jd-left-border-08 {
  min-height: 36px;
  display: flex;
  align-items: center;
}

.designer-divider--jd-left-border-08 .designer-divider__title {
  position: relative;
  min-height: 34px;
  padding-left: 14px;
}

.designer-divider--jd-left-border-08 .designer-divider__title::before {
  content: '';
  position: absolute;
  left: 0;
  top: 50%;
  width: 4px;
  height: 18px;
  transform: translateY(-50%);
  border-radius: 3px;
  background: var(--fd-divider-line);
}

.designer-divider--jd-gradient-slash-09 {
  position: relative;
  min-height: 32px;
  display: flex;
  align-items: center;
  padding: 0;
  background:
    repeating-linear-gradient(115deg, transparent 0 6px, rgba(255, 255, 255, 0.08) 6px 8px),
    linear-gradient(
      90deg,
      var(--fd-divider-strong) 0%,
      var(--fd-divider-strong) 32%,
      color-mix(in srgb, var(--fd-divider-strong) 70%, transparent) 50%,
      color-mix(in srgb, var(--fd-divider-strong) 35%, transparent) 72%,
      color-mix(in srgb, var(--fd-divider-strong) 10%, transparent) 90%,
      transparent 100%
    );
  clip-path: polygon(0 0, calc(100% - 120px) 0, 100% 100%, 0 100%);
}

.designer-divider--jd-gradient-slash-09 .designer-divider__title {
  position: relative;
  z-index: 1;
  display: inline-flex;
  align-items: center;
  min-height: 32px;
  padding: 0 16px;
  color: var(--fd-divider-text);
  font-weight: 700;
}

.designer-divider--jd-gradient-slash-09 .designer-divider__title,
.designer-divider--jd-ribbon-12 .designer-divider__title {
  text-shadow:
    -0.5px 0 0.5px rgba(255, 255, 255, 0.35),
    0.5px 0 0.5px rgba(255, 255, 255, 0.35),
    0 -0.5px 0.5px rgba(255, 255, 255, 0.35),
    0 0.5px 0.5px rgba(255, 255, 255, 0.35);
}

.designer-divider--jd-arrow-10 {
  min-height: 36px;
  display: flex;
  align-items: center;
  gap: 6px;
}

.designer-divider--jd-arrow-10 .designer-divider__title::before {
  content: '';
  flex-shrink: 0;
  width: 0;
  height: 0;
  border-top: 4px solid transparent;
  border-bottom: 4px solid transparent;
  border-left: 6px solid var(--fd-divider-strong);
}

.designer-divider--jd-arrow-10 .designer-divider__title {
  gap: 6px;
  padding-left: 0;
}

.designer-divider--jd-arrow-10::after {
  content: '';
  flex: 1;
  min-width: 60px;
  height: 8px;
  background:
    repeating-linear-gradient(-45deg, var(--fd-divider-strong) 0 2px, transparent 2px 3.6px) right
      center / 40px 8px no-repeat,
    linear-gradient(to right, var(--fd-divider-medium), var(--fd-divider-medium)) left center /
      calc(100% - 46px) 1px no-repeat;
  opacity: 0.95;
}

.designer-divider--jd-center-decor-11 {
  min-height: 36px;
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 10px;
}

.designer-divider--jd-center-decor-11::before,
.designer-divider--jd-center-decor-11::after {
  font-size: 14px;
  font-weight: 800;
  letter-spacing: 1px;
  line-height: 1;
  color: transparent;
  background-clip: text;
  -webkit-background-clip: text;
  -webkit-text-fill-color: transparent;
}

.designer-divider--jd-center-decor-11::before {
  content: '<<<<';
  background-image: linear-gradient(
    to right,
    color-mix(in srgb, var(--fd-divider-strong) 5%, transparent) 0%,
    color-mix(in srgb, var(--fd-divider-strong) 40%, transparent) 45%,
    var(--fd-divider-strong) 100%
  );
}

.designer-divider--jd-center-decor-11::after {
  content: '>>>>';
  background-image: linear-gradient(
    to right,
    var(--fd-divider-strong) 0%,
    color-mix(in srgb, var(--fd-divider-strong) 40%, transparent) 55%,
    color-mix(in srgb, var(--fd-divider-strong) 5%, transparent) 100%
  );
}

.designer-divider--jd-ribbon-12 {
  position: relative;
  min-height: 46px;
  display: flex;
  align-items: center;
  justify-content: center;
}

/* 双轨贯穿线：上方主线 + 下方副线 */
.designer-divider--jd-ribbon-12::before {
  content: '';
  position: absolute;
  left: 4px;
  right: 4px;
  top: 50%;
  height: 6px;
  transform: translateY(-50%);
  background:
    linear-gradient(
        to right,
        transparent 0%,
        var(--fd-divider-strong) 10%,
        var(--fd-divider-strong) 90%,
        transparent 100%
      )
      top center / 100% 1.5px no-repeat,
    linear-gradient(
        to right,
        transparent 0%,
        var(--fd-divider-medium) 18%,
        var(--fd-divider-medium) 82%,
        transparent 100%
      )
      bottom center / 100% 1px no-repeat;
}

/* 居中工业铭牌：金属渐变 + 四角铆钉 + 多层光影 */
.designer-divider--jd-ribbon-12 .designer-divider__title {
  position: relative;
  z-index: 1;
  min-height: 32px;
  min-width: 130px;
  padding: 0 30px;
  color: var(--fd-divider-text);
  font-weight: 700;
  letter-spacing: 3px;
  background:
    radial-gradient(
        circle at 7px 7px,
        color-mix(in srgb, #fff 70%, transparent) 0 1.2px,
        transparent 1.4px
      )
      no-repeat,
    radial-gradient(
        circle at calc(100% - 7px) 7px,
        color-mix(in srgb, #fff 70%, transparent) 0 1.2px,
        transparent 1.4px
      )
      no-repeat,
    radial-gradient(
        circle at 7px calc(100% - 7px),
        color-mix(in srgb, #fff 70%, transparent) 0 1.2px,
        transparent 1.4px
      )
      no-repeat,
    radial-gradient(
        circle at calc(100% - 7px) calc(100% - 7px),
        color-mix(in srgb, #fff 70%, transparent) 0 1.2px,
        transparent 1.4px
      )
      no-repeat,
    linear-gradient(
      135deg,
      var(--fd-divider-strong) 0%,
      color-mix(in srgb, var(--fd-divider-strong) 60%, #fff 40%) 50%,
      var(--fd-divider-strong) 100%
    );
  border-radius: 2px;
  box-shadow:
    inset 0 1px 0 color-mix(in srgb, #fff 30%, transparent),
    inset 0 -1px 0 color-mix(in srgb, #000 18%, transparent),
    0 0 0 1px color-mix(in srgb, var(--fd-divider-strong) 60%, transparent),
    0 1px 4px color-mix(in srgb, var(--fd-divider-strong) 18%, transparent);
}

/* 标签两侧的方形数据接头 */
.designer-divider--jd-ribbon-12 .designer-divider__title::before,
.designer-divider--jd-ribbon-12 .designer-divider__title::after {
  content: '';
  position: absolute;
  top: 50%;
  width: 7px;
  height: 7px;
  background: var(--fd-divider-strong);
  border-radius: 1px;
  transform: translateY(-50%);
  box-shadow: inset 0 0 0 1px color-mix(in srgb, #fff 28%, transparent);
}

.designer-divider--jd-ribbon-12 .designer-divider__title::before {
  left: -18px;
}

.designer-divider--jd-ribbon-12 .designer-divider__title::after {
  right: -18px;
}

.designer-divider--jd-diamond-13 {
  min-height: 32px;
  display: flex;
  align-items: center;
  gap: 14px;
}

/* 左侧细线：朝外淡入 */
.designer-divider--jd-diamond-13::before {
  content: '';
  flex: 1;
  min-width: 24px;
  height: 1px;
  background: linear-gradient(to right, transparent 0%, var(--fd-divider-medium) 60%);
}

/* 右侧细线：朝外淡出 */
.designer-divider--jd-diamond-13::after {
  content: '';
  flex: 1;
  min-width: 24px;
  height: 1px;
  background: linear-gradient(to left, transparent 0%, var(--fd-divider-medium) 60%);
}

/* 标题区：左右对称渐变色条夹击 */
.designer-divider--jd-diamond-13 .designer-divider__title {
  position: relative;
  display: inline-flex;
  align-items: center;
  gap: 12px;
  min-height: 28px;
  padding: 0;
}

/* 左侧色条：上深下浅 */
.designer-divider--jd-diamond-13 .designer-divider__title::before {
  content: '';
  flex-shrink: 0;
  width: 3px;
  height: 16px;
  border-radius: 1.5px;
  // background: linear-gradient(
  //   to bottom,
  //   var(--fd-divider-strong) 0%,
  //   color-mix(in srgb, var(--fd-divider-strong) 35%, transparent) 100%
  // );
}

/* 右侧色条：上浅下深，与左侧镜像对称 */
.designer-divider--jd-diamond-13 .designer-divider__title::after {
  content: '';
  flex-shrink: 0;
  width: 3px;
  height: 16px;
  border-radius: 1.5px;
  // background: linear-gradient(
  //   to bottom,
  //   color-mix(in srgb, var(--fd-divider-strong) 35%, transparent) 0%,
  //   var(--fd-divider-strong) 100%
  // );
}

// 两侧使用等宽伸展线条，避免单侧 flex: 1 吃掉居中所需的空间。
.designer-divider--jd-solid-03:not(.designer-divider--align-left)::before,
.designer-divider--jd-arrow-10:not(.designer-divider--align-left)::before {
  content: '';
  flex: 1;
  min-width: 14px;
  height: 1px;
  background: var(--fd-divider-medium);
}

.designer-divider--jd-arrow-10.designer-divider--align-center::before {
  min-width: 60px;
}

.designer-divider--jd-solid-03.designer-divider--align-right::after,
.designer-divider--jd-arrow-10.designer-divider--align-right::after {
  display: none;
}

// 双侧渐变线保留短装饰线，将剩余空间交给另一侧。
.designer-divider--jd-diamond-13.designer-divider--align-left::before,
.designer-divider--jd-diamond-13.designer-divider--align-right::after {
  flex: 0 0 24px;
}
</style>
