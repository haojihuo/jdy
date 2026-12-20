import { describe, expect, it } from 'vitest';
import { buildInputFieldsForInspector } from './inputSourceFields';

const WORK_ORDER = '\u751F\u4EA7\u5DE5\u5355\u53F7';
const SELECT_DATA = '\u9009\u62E9\u6570\u636E';

describe('buildInputFieldsForInspector cube field_code keys', () => {
  it('shows live CUBE label while the inspector row key stays field_code', () => {
    const fields = buildInputFieldsForInspector(
      [
        {
          field_code: 'select_data_1',
          field_name: WORK_ORDER,
          field_type: 'string',
          original_name: 'select_data_1',
          is_nullable: 1,
        },
      ],
      ['select_data_1'],
      [{ select_data_1: 'GD-1' }],
      {
        header_rows: [[WORK_ORDER]],
        header_merges: [],
        rowspan_columns: [],
        column_keys: ['select_data_1'],
        column_display_names: { select_data_1: WORK_ORDER },
        main_fields: ['select_data_1'],
        sub_fields: [],
      },
      { sourceType: 'cube_menu' },
    );
    expect(fields[0]?.field_code).toBe('select_data_1');
    expect(fields[0]?.field_name).toBe(WORK_ORDER);
    expect(fields[0]?.field_name).not.toBe(SELECT_DATA);
  });
});
