import { localStg } from '@/utils/storage';

/** false = Chinese-only product; later English: set to true */
export const I18N_ENGLISH_ENABLED = false;

export const DEFAULT_LOCALE: App.I18n.LangType = 'zh-CN';

export function resolvePersistedLocale(): App.I18n.LangType {
  if (!I18N_ENGLISH_ENABLED) {
    localStg.set('lang', DEFAULT_LOCALE);
    return DEFAULT_LOCALE;
  }

  return localStg.get('lang') || DEFAULT_LOCALE;
}
