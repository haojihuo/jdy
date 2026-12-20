/** 只合并进行中的相同请求；结束即释放，后续操作仍获取最新数据。 */
export function createPendingRequestCache() {
  const pending = new Map<string, Promise<unknown>>();

  return function sharePendingRequest<T>(key: string, load: () => Promise<T>): Promise<T> {
    const existing = pending.get(key);
    if (existing) return existing as Promise<T>;
    const request = Promise.resolve()
      .then(load)
      .finally(() => {
        if (pending.get(key) === request) pending.delete(key);
      });
    pending.set(key, request);
    return request;
  };
}
