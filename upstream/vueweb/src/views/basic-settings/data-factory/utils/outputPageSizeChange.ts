export type OutputPageSizeChange = {
  page: number;
  reload: true;
};

/**
 * ElPagination emits size-change before it clamps the current page.
 * Assigning current-page from that handler does not emit current-change,
 * so the handler must reset to page 1 and reload itself.
 */
export function outputPagerAfterSizeChange(_page: number): OutputPageSizeChange {
  return { page: 1, reload: true };
}
