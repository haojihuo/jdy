import { ElMessage } from 'element-plus';
import type { Studio } from './use-studio';

/**
 * 「保存并编译」：「代码」「清单」两个页签各有一个，做的是同一件事——把清单和源码一起存成新的一版。
 * 存下了但没编译过：留在 / 去「代码」页看问题；清单不对：去「清单」页看哪里不对。
 */
export async function saveAndBuild(studio: Studio, note: string): Promise<boolean> {
  if (studio.saving.value) return false;
  if (studio.assistantBusy.value) {
    ElMessage.warning('页面助手这一轮还没结束，等它做完或者让它停下再保存');
    return false;
  }
  if (!studio.dirty.value && studio.hasVersion.value) {
    ElMessage.info('没有改动，不用保存');
    return false;
  }
  const outcome = await studio.save(note.trim());
  if (outcome.result === 'saved' && outcome.built) {
    ElMessage.success(outcome.message);
    return true;
  }
  if (outcome.result === 'saved') {
    ElMessage.warning(`${outcome.message}，问题列在「代码」页下面`);
    studio.activeTab.value = 'code';
    return true;
  }
  if (outcome.result === 'manifest') {
    ElMessage.error(`${outcome.message || '清单不对'}，没有保存`);
    studio.activeTab.value = 'manifest';
    return false;
  }
  ElMessage.error(outcome.message);
  return false;
}
