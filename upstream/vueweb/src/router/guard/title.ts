import type { Router } from 'vue-router';
import { useTitle } from '@vueuse/core';
import { $t } from '@/locales';

export function createDocumentTitleGuard(router: Router) {
  router.afterEach((to) => {
    if (to.name === 'cube_system-manage') {
      const raw = to.query.tabTitle;
      if (raw !== null && raw !== undefined && String(raw) !== '') {
        try {
          useTitle(decodeURIComponent(String(raw)));
          return;
        } catch {
          useTitle(String(raw));
          return;
        }
      }
    }

    const { i18nKey, title } = to.meta;

    const documentTitle = i18nKey ? $t(i18nKey) : title;

    useTitle(documentTitle);
  });
}
