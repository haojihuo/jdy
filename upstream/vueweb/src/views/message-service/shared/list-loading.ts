/** 首屏最短转圈，避免接口极快时 loading 闪一下又空一拍 */
export async function waitMinLoadingDuration(startedAt: number, minMs = 280): Promise<void> {
  const left = minMs - (Date.now() - startedAt);
  if (left > 0) {
    await new Promise<void>((resolve) => {
      window.setTimeout(resolve, left);
    });
  }
}
