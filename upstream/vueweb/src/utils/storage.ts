import { createLocalforage, createStorage } from '@sa/utils';
import { jdy2SupportAwareStorage } from '@/components/support-view/support-session'; // jdy2-admin: Y3 storage import
import { jdy2DelegateAwareForage } from '@/components/delegation/delegate-session'; // jdy2-partner-W4: forage import
import { jdy2DelegateAwareStorage } from '@/components/delegation/delegate-session'; // jdy2-partner-F: storage import

const storagePrefix = import.meta.env.VITE_STORAGE_PREFIX || '';

// jdy2-partner-F: storage wrap —— 委托标签页（sessionStorage 有委托标记）读写转到 sessionStorage，伙伴本人的 localStorage 登录态不被读到、也不被改到
// jdy2-admin: Y3 storage wrap —— 代查看标签页（sessionStorage 有代查看标记）读写转 sessionStorage / 内存，套在委托那一层外面
export const localStg = jdy2SupportAwareStorage(
  jdy2DelegateAwareStorage(
    createStorage<StorageType.Local>('local', storagePrefix),
    createStorage<StorageType.Local>('session', `${storagePrefix}dlg_`),
    storagePrefix,
  ),
  createStorage<StorageType.Local>('session', `${storagePrefix}sv_`),
  storagePrefix,
);

export const sessionStg = createStorage<StorageType.Session>('session', storagePrefix);

// jdy2-partner-W4: forage wrap —— 委托标签页里的键加 dlg_<委托单 id>_ 前缀，读写删清只碰本委托那一份；非委托模式行为不变
export const localforage = jdy2DelegateAwareForage(createLocalforage<StorageType.Local>('local'));
