import { AxiosError, AxiosHeaders } from 'axios';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

const { getFormDesignerDisplayFields } = vi.hoisted(() => ({
  getFormDesignerDisplayFields: vi.fn(),
}));

vi.mock('@/service/api/form-designer', () => ({ getFormDesignerDisplayFields }));

const {
  ensureSelectDataSourceChecked,
  isSelectDataSourceDeleted,
  resetSelectDataSourceStatusForTest,
} = await import('./select-data-source-status');

const settings = { sourceSystemId: 3, sourceColumnId: 12 };

function deletedError(): AxiosError {
  const config = { headers: new AxiosHeaders() };
  return new AxiosError('request failed', 'ERR_BAD_REQUEST', config, null, {
    status: 404,
    statusText: '',
    data: { code: 'SOURCE_FORM_DELETED' },
    headers: {},
    config,
  });
}

describe('select-data-source-status', () => {
  beforeEach(() => {
    resetSelectDataSourceStatusForTest();
    getFormDesignerDisplayFields.mockReset();
  });

  afterEach(() => {
    vi.useRealTimers();
  });

  it('marks the source deleted when the server reports SOURCE_FORM_DELETED', async () => {
    getFormDesignerDisplayFields.mockRejectedValue(deletedError());
    await ensureSelectDataSourceChecked(settings);
    expect(getFormDesignerDisplayFields).toHaveBeenCalledWith({
      system_id: 3,
      column_id: 12,
      require_active_column: true,
    });
    expect(isSelectDataSourceDeleted(settings)).toBe(true);
  });

  it('keeps showing data on network errors', async () => {
    getFormDesignerDisplayFields.mockRejectedValue(new Error('network'));
    await ensureSelectDataSourceChecked(settings);
    expect(isSelectDataSourceDeleted(settings)).toBe(false);
  });

  it('shares one request across concurrent checks and caches within the TTL', async () => {
    getFormDesignerDisplayFields.mockResolvedValue({ items: [] });
    await Promise.all([
      ensureSelectDataSourceChecked(settings),
      ensureSelectDataSourceChecked({ ...settings }),
    ]);
    await ensureSelectDataSourceChecked(settings);
    expect(getFormDesignerDisplayFields).toHaveBeenCalledTimes(1);
    expect(isSelectDataSourceDeleted(settings)).toBe(false);
  });

  it('rechecks after the TTL so a restored form becomes usable again', async () => {
    vi.useFakeTimers();
    getFormDesignerDisplayFields.mockRejectedValueOnce(deletedError());
    await ensureSelectDataSourceChecked(settings);
    expect(isSelectDataSourceDeleted(settings)).toBe(true);

    vi.advanceTimersByTime(31_000);
    getFormDesignerDisplayFields.mockResolvedValueOnce({ items: [] });
    await ensureSelectDataSourceChecked(settings);
    expect(isSelectDataSourceDeleted(settings)).toBe(false);
  });

  it('skips the check when the source is not configured', async () => {
    await ensureSelectDataSourceChecked({});
    expect(getFormDesignerDisplayFields).not.toHaveBeenCalled();
    expect(isSelectDataSourceDeleted({})).toBe(false);
  });
});
