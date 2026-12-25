/**
 * 绑定教程截图（已打码，源文件在 product/weixin-guide/img/）。
 * alt 要能代替图片：图没加载出来时，用户靠它和正文也做得下去。
 */
const FILES = import.meta.glob<string>('./shots/*.webp', {
  eager: true,
  query: '?url',
  import: 'default',
});

const SHOTS = {
  '01-home': { height: 753, alt: '微信开发者平台首页：左下方有「前往使用」按钮，右上角有「登录」按钮' },
  '02-login-scan': { height: 850, alt: '登录弹窗：中间一个二维码，下面写着「微信扫码登录微信开发者平台」' },
  '03-pick-service': { height: 677, alt: '「我的业务」区域：一排排账号类型，「服务号」在第一行最右边，「公众号」在它左边' },
  '04-base-info': { height: 1143, alt: '「基础信息」页：「AppID」这一行右边有复制图标，下面是「开发密钥」' },
  '04a-switch': { height: 546, alt: '「基础信息」页的右上角：公众号名称是下拉框，点它可以换成别的公众号' },
  '04b-ip-edit': { height: 440, alt: '「开发密钥」区域：「API IP白名单」这一行的最右边有「编辑」' },
  '04c-secret-reset': { height: 498, alt: '「开发密钥」区域：AppSecret 右边有「重置」和「冻结」，要点的是「重置」' },
  '05-ip-scan': { height: 787, alt: '扫码弹窗：标题是「管理员扫码授权设置 API IP 白名单」，中间一个二维码' },
  '06-ip-fill': { height: 966, alt: '「设置 API IP 白名单」弹窗：中间一个大输入框，右下角有绿色「确定」' },
  '07-secret-confirm': { height: 650, alt: '「重置 AppSecret」确认框：右下角有绿色「重置」' },
  '08-secret-scan': { height: 787, alt: '扫码弹窗：标题是「服务号管理员扫码授权」，中间一个二维码' },
  '09-secret-copy': { height: 926, alt: '新的 AppSecret 显示在弹窗里，在 AppID 的下一行，右下角有「完成」' },
  '10-mp-settings': { height: 1100, alt: '微信公众平台：左侧「设置与开发」下面的「账号设置」，上方「功能设置」，最下面一行「网页授权域名」右边有「设置」' },
  '11-mp-domain': { height: 1181, alt: '「网页授权域名」弹窗：说明文字中间有「点击下载」' },
  '11b-mp-domain-save': { height: 959, alt: '「网页授权域名」弹窗：「域名1」是空的时候，把我们的域名粘在这里，底部有绿色「保存」' },
  '12-mp-domain-add': { height: 1090, alt: '「网页授权域名」弹窗：「域名1」保持原样，我们的域名填在「域名2」，底部有绿色「保存」' },
} as const;

export type ShotName = keyof typeof SHOTS;

/** 所有截图都是这个宽度 */
export const SHOT_WIDTH = 1280;

export function shotOf(name: ShotName) {
  return { ...SHOTS[name], src: FILES[`./shots/${name}.webp`] ?? '' };
}
