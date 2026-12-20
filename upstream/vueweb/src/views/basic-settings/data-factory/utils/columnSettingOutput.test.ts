import { describe, expect, it } from 'vitest';
import {
  buildSelectedFieldsFromUpstreamOutput,
  mergeSelectedFieldsFromUpstream,
} from './columnSettingOutput';
import { JOIN_RIGHT_LABEL_SUFFIX } from './previewShape';

const PRODUCT_NAME = '\u5546\u54C1\u540D\u79F0'; // product name
const DROPDOWN = '\u4E0B\u62C9\u6846'; // dropdown
const CUSTOM_NAME = '\u81EA\u5B9A\u4E49\u540D'; // custom name
const SELECT_DATA = '\u9009\u62E9\u6570\u636E'; // select data

describe('columnSettingOutput display names', () => {
  it('seeds display labels while source_column stays the preview key', () => {
    const rows = buildSelectedFieldsFromUpstreamOutput({
      columns: [PRODUCT_NAME, 'field_1', 'field_2'],
      rows: [],
      labels: {
        [PRODUCT_NAME]: PRODUCT_NAME,
        field_1: PRODUCT_NAME,
        field_2: DROPDOWN,
      },
    });
    expect(rows.map((r) => r.source_column)).toEqual([PRODUCT_NAME, 'field_1', 'field_2']);
    expect(rows.map((r) => r.name)).toEqual([
      PRODUCT_NAME,
      `${PRODUCT_NAME}${JOIN_RIGHT_LABEL_SUFFIX}`,
      DROPDOWN,
    ]);
  });

  it('refreshes technical default names but keeps user rename', () => {
    const seeds = buildSelectedFieldsFromUpstreamOutput({
      columns: ['field_1'],
      rows: [],
      labels: { field_1: DROPDOWN },
    });
    const merged = mergeSelectedFieldsFromUpstream(
      [
        {
          field_code: 'field_1',
          name: 'field_1',
          type: 'string',
          enabled: true,
          source_column: 'field_1',
        },
        {
          field_code: 'field_2',
          name: CUSTOM_NAME,
          type: 'string',
          enabled: true,
          source_column: 'field_2',
        },
      ],
      [
        ...seeds,
        {
          field_code: 'field_2',
          name: SELECT_DATA,
          type: 'string',
          enabled: true,
          source_column: 'field_2',
        },
      ],
      new Set(['field_1', 'field_2']),
    );
    expect(merged.find((r) => r.source_column === 'field_1')?.name).toBe(DROPDOWN);
    expect(merged.find((r) => r.source_column === 'field_2')?.name).toBe(CUSTOM_NAME);
  });
});
