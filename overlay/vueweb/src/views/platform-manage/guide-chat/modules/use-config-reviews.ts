import { onMounted, ref } from 'vue';
import { ElMessageBox } from 'element-plus';
import { type ReviewApi, type ReviewRequest, createReviewApi } from '@/components/admin-review';
import { GUIDE_CONFIG_BASE, requestGuideReview } from '@/service/api/ai-guide-config';
import { guideErrorCode } from '@/service/api/ai-guide';
import { useTabStore } from '@/store/modules/tab';
import { reviewOutcome, reviewTitle } from './config-card';
import { isCancelled, withIdentity } from './guide-verify';

/** 审核通过要验证是本人；拒绝、撤回不用。用户关掉验证框时给一句看得懂的话 */
const request: ReviewRequest = async (method, url, body) => {
  if (method === 'get') return requestGuideReview(method, url);
  try {
    return await withIdentity(url.endsWith('/approve'), '通过这项改动', (headers) =>
      requestGuideReview(method, url, body, headers),
    );
  } catch (e) {
    throw isCancelled(e) ? new Error('没有验证身份，审核没有提交') : e;
  }
};

/** 等第二个人审核的改动（平台通用双审组件，数据在 guide/config/changes） */
export function useConfigReviews() {
  const base = createReviewApi(GUIDE_CONFIG_BASE, { request });
  const api: ReviewApi = {
    ...base,
    async list(...args) {
      const r = await base.list(...args);
      return { ...r, items: r.items.map((i) => ({ ...i, title: reviewTitle(i.title, i.meta) })) };
    },
    async approve(...args) {
      const done = await base.approve(...args);
      const text = reviewOutcome(done.meta);
      if (text) ElMessageBox.alert(text, '请留意', { type: 'warning' }).catch(() => undefined);
      return done;
    },
  };
  /** 等我审核的数量，自己提交的不算 */
  const mine = ref(0);
  /** 后台有没有开配置功能；没开时只能问教程 */
  const enabled = ref(true);

  const tabStore = useTabStore();
  const tabId = tabStore.activeTabId;

  async function refresh() {
    try {
      const { items } = await api.list('pending', 50);
      mine.value = items.filter((i) => i.actions.approve).length;
      enabled.value = true;
      // 配置功能开着，这一页才叫「AI 配置助手」（侧栏的名字由网关按同一个开关给）
      tabStore.setTabLabel('AI 配置助手', tabId);
    } catch (e) {
      mine.value = 0;
      const status = (e as { response?: { status?: number } } | null)?.response?.status;
      // 404 = 后台还是旧版本
      if (guideErrorCode(e) === 'GUIDE_CONFIG_DISABLED' || status === 404) enabled.value = false;
    }
  }
  onMounted(refresh);

  return { api, mine, enabled, refresh };
}
