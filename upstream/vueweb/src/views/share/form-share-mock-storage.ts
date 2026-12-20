/** Phase 3-2A：localStorage mock，后续替换为 form_share API */

export const FORM_SHARE_MOCK_STORAGE_KEY = 'cube-form-share-mock-v1';

export interface FormShareMockEntry {
  systemId: number;
  columnId: number;
  formTitle: string;
}

export type FormShareMockStore = Record<string, FormShareMockEntry>;

export function readFormShareMockStore(): FormShareMockStore {
  try {
    const raw = localStorage.getItem(FORM_SHARE_MOCK_STORAGE_KEY);
    if (!raw) return {};
    const parsed = JSON.parse(raw) as FormShareMockStore;
    return parsed && typeof parsed === 'object' ? parsed : {};
  } catch {
    return {};
  }
}

export function saveFormShareMockEntry(token: string, entry: FormShareMockEntry): void {
  const store = readFormShareMockStore();
  store[token] = entry;
  localStorage.setItem(FORM_SHARE_MOCK_STORAGE_KEY, JSON.stringify(store));
}

export function getFormShareMockEntry(token: string): FormShareMockEntry | null {
  const entry = readFormShareMockStore()[token];
  if (!entry) return null;
  if (!Number.isFinite(entry.systemId) || !Number.isFinite(entry.columnId)) return null;
  return entry;
}
