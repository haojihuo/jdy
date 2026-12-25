import { computed, nextTick, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import { useReleaseWatch } from '@/store/modules/data-release';

/**
 * 基础布局用：企业停用时整页换成说明（covered）。
 * 换回来时布局整个重装，左侧菜单靠 Teleport 放进侧栏，必须等侧栏先在页面上，所以晚一拍再装（menuReady）。
 * 从没停用过的企业 menuReady 一直是 true，和原来一样。
 */
export function useLayoutCover() {
  const releaseStore = useReleaseWatch();
  const route = useRoute();
  const covered = computed(() => releaseStore.coversRoute(route.name));
  const menuReady = ref(true);
  watch(covered, async (now) => {
    menuReady.value = false;
    if (now) return;
    await nextTick();
    if (!covered.value) menuReady.value = true;
  });
  return { releaseStore, covered, menuReady };
}
