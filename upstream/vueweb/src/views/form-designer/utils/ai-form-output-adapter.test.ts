import { describe, expect, it } from 'vitest';
import { inflateFields } from './schema-state';
import {
  AI_FORM_OUTPUT_PROTOCOL_V1,
  AiFormOutputAdaptError,
  adaptFormOutputToImportPayload,
  isAiFormOutputV1Response,
  planV1FormOutputApply,
  resolveAiResponseProtocol,
  resolveV1ApplyDisposition,
} from './ai-form-output-adapter';

describe('isAiFormOutputV1Response', () => {
  it('returns true for ai_form_output_v1', () => {
    expect(isAiFormOutputV1Response({ protocol_version: AI_FORM_OUTPUT_PROTOCOL_V1 })).toBe(true);
  });

  it('returns false for legacy response', () => {
    expect(isAiFormOutputV1Response({ protocol_version: undefined })).toBe(false);
    expect(isAiFormOutputV1Response({ protocol_version: 'legacy' })).toBe(false);
  });
});

describe('resolveV1ApplyDisposition', () => {
  it('maps immediate and legacy replace to immediate', () => {
    expect(resolveV1ApplyDisposition('immediate')).toBe('immediate');
    expect(resolveV1ApplyDisposition('replace')).toBe('immediate');
  });

  it('maps suggest to suggest without applying', () => {
    expect(resolveV1ApplyDisposition('suggest')).toBe('suggest');
  });

  it('defaults missing apply_mode to immediate', () => {
    expect(resolveV1ApplyDisposition(undefined)).toBe('immediate');
    expect(resolveV1ApplyDisposition('')).toBe('immediate');
  });

  it('maps dry_run and preview to preview_only', () => {
    expect(resolveV1ApplyDisposition('dry_run')).toBe('preview_only');
    expect(resolveV1ApplyDisposition('preview')).toBe('preview_only');
  });
});

describe('resolveAiResponseProtocol', () => {
  it('prefers explicit response_protocol', () => {
    expect(
      resolveAiResponseProtocol({
        response_protocol: 'dual',
        protocol_version: AI_FORM_OUTPUT_PROTOCOL_V1,
      }),
    ).toBe('dual');
  });

  it('infers v1 from protocol_version', () => {
    expect(resolveAiResponseProtocol({ protocol_version: AI_FORM_OUTPUT_PROTOCOL_V1 })).toBe('v1');
  });

  it('defaults to legacy when protocol_version absent', () => {
    expect(resolveAiResponseProtocol({})).toBe('legacy');
  });
});

describe('planV1FormOutputApply', () => {
  const sampleFormOutput = {
    title: '请假申请',
    fields: [{ ref: 'f_name', label: '姓名', type: 'input_text' }],
  };

  it('immediate: produces import payload for full schema replace', () => {
    const plan = planV1FormOutputApply({
      apply_mode: 'immediate',
      form_output: sampleFormOutput,
    });

    expect(plan.disposition).toBe('immediate');
    expect(plan.error).toBeNull();
    expect(plan.importPayload?.schema.fieldSchema).toHaveLength(1);
    expect(plan.importPayload?.schema.fieldSchema[0]?.label).toBe('姓名');
  });

  it('suggest: does not produce import payload', () => {
    const plan = planV1FormOutputApply({
      apply_mode: 'suggest',
      form_output: sampleFormOutput,
    });

    expect(plan.disposition).toBe('suggest');
    expect(plan.importPayload).toBeNull();
    expect(plan.error).toBeNull();
  });

  it('preview: produces import payload but disposition is preview_only', () => {
    const plan = planV1FormOutputApply({
      apply_mode: 'preview',
      form_output: sampleFormOutput,
    });

    expect(plan.disposition).toBe('preview_only');
    expect(plan.importPayload?.schema.fieldSchema).toHaveLength(1);
    expect(plan.error).toBeNull();
  });

  it('dry_run: same as preview_only disposition', () => {
    const plan = planV1FormOutputApply({
      apply_mode: 'dry_run',
      form_output: sampleFormOutput,
    });

    expect(plan.disposition).toBe('preview_only');
    expect(plan.importPayload).not.toBeNull();
  });
});

describe('adaptFormOutputToImportPayload', () => {
  it('maps member_picker without legacy alias conversion', () => {
    const payload = adaptFormOutputToImportPayload({
      title: '成员表单',
      fields: [
        {
          ref: 'f_member',
          label: '负责人',
          type: 'member_picker',
          required: true,
        },
      ],
    });

    expect(payload.schema.fieldSchema[0]?.type).toBe('member_picker');
    expect(payload.schema.fieldSchema[0]?.label).toBe('负责人');
    expect(payload.schema.fieldSchema[0]?.required).toBe(true);
  });

  it('resolves parentRef to parentId', () => {
    const payload = adaptFormOutputToImportPayload({
      form: { title: '子表表单', layoutMode: 'triple' },
      fields: [
        {
          ref: 'f_sub',
          label: '明细',
          type: 'subform',
          parentRef: null,
        },
        {
          ref: 'f_name',
          label: '名称',
          type: 'input_text',
          parentRef: 'f_sub',
        },
      ],
    });

    const subform = payload.schema.fieldSchema.find((field) => field.type === 'subform');
    const child = payload.schema.fieldSchema.find((field) => field.label === '名称');
    expect(subform?.parentId).toBeNull();
    expect(child?.parentId).toBe(subform?.id);

    const tree = inflateFields(payload.schema.fieldSchema);
    const subformNode = tree.find((field) => field.type === 'subform');
    expect(subformNode?.children).toHaveLength(1);
    expect(subformNode?.children[0]?.label).toBe('名称');
  });

  it('preserves whitelisted specialSettings.placeholder and normalizes options for select', () => {
    const payload = adaptFormOutputToImportPayload({
      title: '选项表单',
      fields: [
        {
          ref: 'f_select',
          label: '类型',
          type: 'select',
          specialSettings: {
            placeholder: '请选择类型',
            options: [
              { label: '选项A', value: 'A' },
              { label: '选项B', value: 'B' },
            ],
            defaultMode: 'custom',
            defaultValue: 'A',
            unknownKey: 'ignored',
          },
        },
      ],
    });

    const field = payload.schema.fieldSchema[0];
    expect(field?.specialSettings.placeholder).toBe('请选择类型');
    expect(field?.specialSettings.options).toEqual([
      { label: '选项A', value: 'A' },
      { label: '选项B', value: 'B' },
    ]);
    expect(field?.specialSettings.defaultMode).toBeUndefined();
    expect(field?.specialSettings.defaultValue).toBeUndefined();
    expect(field?.specialSettings.unknownKey).toBeUndefined();

    const inflated = inflateFields(payload.schema.fieldSchema);
    expect(inflated[0]?.specialSettings.placeholder).toBe('请选择类型');
    expect(inflated[0]?.specialSettings.options).toEqual([
      { label: '选项A', value: 'A' },
      { label: '选项B', value: 'B' },
    ]);
  });

  it('maps readonly and visible', () => {
    const payload = adaptFormOutputToImportPayload({
      fields: [
        {
          ref: 'f1',
          label: '只读字段',
          type: 'input_text',
          readonly: true,
          visible: false,
        },
      ],
    });

    expect(payload.schema.fieldSchema[0]?.readonly).toBe(true);
    expect(payload.schema.fieldSchema[0]?.visible).toBe(false);
  });

  it('maps department_picker directly without alias', () => {
    const payload = adaptFormOutputToImportPayload({
      fields: [
        {
          ref: 'f_dept',
          label: '所属部门',
          type: 'department_picker',
        },
      ],
    });

    expect(payload.schema.fieldSchema[0]?.type).toBe('department_picker');
    expect(payload.schema.fieldSchema[0]?.label).toBe('所属部门');
  });

  it('rejects deprecated member_single as invalid V1 type', () => {
    expect(() =>
      adaptFormOutputToImportPayload({
        fields: [{ ref: 'f1', label: '非法', type: 'member_single' }],
      }),
    ).toThrow(AiFormOutputAdaptError);
  });

  it('rejects deprecated department_single as invalid V1 type', () => {
    expect(() =>
      adaptFormOutputToImportPayload({
        fields: [{ ref: 'f1', label: '非法', type: 'department_single' }],
      }),
    ).toThrow(AiFormOutputAdaptError);
  });

  it('rejects duplicate ref', () => {
    expect(() =>
      adaptFormOutputToImportPayload({
        fields: [
          { ref: 'f1', label: 'A', type: 'input_text' },
          { ref: 'f1', label: 'B', type: 'input_text' },
        ],
      }),
    ).toThrow(AiFormOutputAdaptError);
  });

  describe('Phase 2.1 properties', () => {
    it('场景1：姓名必填 → required=true', () => {
      const payload = adaptFormOutputToImportPayload({
        fields: [
          {
            type: 'input_text',
            label: '姓名',
            properties: {
              required: true,
            },
          },
        ],
      });

      const field = payload.schema.fieldSchema[0];
      expect(field?.label).toBe('姓名');
      expect(field?.required).toBe(true);
    });

    it('场景2：备注说明 → description 存在', () => {
      const payload = adaptFormOutputToImportPayload({
        fields: [
          {
            type: 'textarea',
            label: '备注',
            properties: {
              description: '员工姓名',
            },
          },
        ],
      });

      const field = payload.schema.fieldSchema[0];
      expect(field?.description).toBe('员工姓名');
    });

    it('场景3：手机号提示 → placeholder 存在', () => {
      const payload = adaptFormOutputToImportPayload({
        fields: [
          {
            type: 'input_text',
            label: '手机号',
            specialSettings: {
              placeholder: '请输入手机号',
            },
          },
        ],
      });

      const field = payload.schema.fieldSchema[0];
      expect(field?.specialSettings.placeholder).toBe('请输入手机号');
      expect(field?.placeholder).toBe('请输入手机号');
    });

    it('新协议 properties 覆盖顶层同名字段', () => {
      const payload = adaptFormOutputToImportPayload({
        fields: [
          {
            ref: 'f1',
            type: 'input_text',
            label: '旧标题',
            required: false,
            properties: {
              label: '新标题',
              required: true,
              description: '员工姓名',
            },
          },
        ],
      });

      const field = payload.schema.fieldSchema[0];
      expect(field?.label).toBe('新标题');
      expect(field?.required).toBe(true);
      expect(field?.description).toBe('员工姓名');
    });

    it('旧协议仅 type + label 可正常生成', () => {
      const payload = adaptFormOutputToImportPayload({
        fields: [{ type: 'input_text', label: '姓名' }],
      });

      expect(payload.schema.fieldSchema).toHaveLength(1);
      expect(payload.schema.fieldSchema[0]?.type).toBe('input_text');
      expect(payload.schema.fieldSchema[0]?.label).toBe('姓名');
      expect(payload.schema.fieldSchema[0]?.required).toBe(false);
    });

    it('忽略 properties 中的非法键', () => {
      const payload = adaptFormOutputToImportPayload({
        fields: [
          {
            type: 'input_text',
            label: '姓名',
            properties: {
              required: true,
              malicious: 'drop',
              span: 'full',
            } as Record<string, unknown>,
          },
        ],
      });

      const field = payload.schema.fieldSchema[0];
      expect(field?.required).toBe(true);
      expect(field?.layoutSpan).toBe('1/3');
    });

    it('properties.label 可单独提供标题', () => {
      const payload = adaptFormOutputToImportPayload({
        fields: [
          {
            type: 'input_text',
            label: '',
            properties: {
              label: '姓名',
              required: true,
              description: '员工姓名',
            },
          },
        ],
      });

      const field = payload.schema.fieldSchema[0];
      expect(field?.label).toBe('姓名');
      expect(field?.required).toBe(true);
      expect(field?.description).toBe('员工姓名');
    });
  });

  describe('Phase 2.3 options', () => {
    it('场景1：性别 男/女 → radio options 存在', () => {
      const payload = adaptFormOutputToImportPayload({
        fields: [
          {
            type: 'radio',
            label: '性别',
            options: ['男', '女'],
          },
        ],
      });

      const field = payload.schema.fieldSchema[0];
      expect(field?.type).toBe('radio');
      expect(field?.specialSettings.options).toEqual([
        { label: '男', value: '男' },
        { label: '女', value: '女' },
      ]);
    });

    it('场景2：订单状态 → select options 存在', () => {
      const payload = adaptFormOutputToImportPayload({
        fields: [
          {
            type: 'select',
            label: '订单状态',
            options: ['待提交', '审核中', '完成'],
          },
        ],
      });

      const field = payload.schema.fieldSchema[0];
      expect(field?.type).toBe('select');
      expect(field?.specialSettings.options).toEqual([
        { label: '待提交', value: '待提交' },
        { label: '审核中', value: '审核中' },
        { label: '完成', value: '完成' },
      ]);
    });

    it('场景3：采购类型 → select options 存在（对象数组格式）', () => {
      const payload = adaptFormOutputToImportPayload({
        fields: [
          {
            type: 'select',
            label: '采购类型',
            options: [
              { label: '物料采购', value: 'material' },
              { label: '服务采购', value: 'service' },
            ],
          },
        ],
      });

      const field = payload.schema.fieldSchema[0];
      expect(field?.specialSettings.options).toEqual([
        { label: '物料采购', value: 'material' },
        { label: '服务采购', value: 'service' },
      ]);
    });

    it('顶层 options 优先于 specialSettings.options', () => {
      const payload = adaptFormOutputToImportPayload({
        fields: [
          {
            type: 'select',
            label: '状态',
            options: ['A', 'B'],
            specialSettings: {
              options: [{ label: '旧', value: 'old' }],
            },
          },
        ],
      });

      expect(payload.schema.fieldSchema[0]?.specialSettings.options).toEqual([
        { label: 'A', value: 'A' },
        { label: 'B', value: 'B' },
      ]);
    });

    it('非选择类组件忽略 options', () => {
      const payload = adaptFormOutputToImportPayload({
        fields: [
          {
            type: 'input_text',
            label: '姓名',
            options: ['男', '女'],
          },
        ],
      });

      expect(payload.schema.fieldSchema[0]?.specialSettings.options).toBeUndefined();
    });

    it('非法 options 字符串不进入 Schema', () => {
      const payload = adaptFormOutputToImportPayload({
        fields: [
          {
            type: 'select',
            label: '性别',
            options: '男,女',
          },
        ],
      });

      expect(payload.schema.fieldSchema[0]?.specialSettings.options).toBeUndefined();
    });

    it('过滤非法选项项并保留合法项', () => {
      const payload = adaptFormOutputToImportPayload({
        fields: [
          {
            type: 'checkbox',
            label: '权限',
            options: ['读', { label: '' }, { label: '写', value: 'write' }, null, 123],
          },
        ],
      });

      expect(payload.schema.fieldSchema[0]?.specialSettings.options).toEqual([
        { label: '读', value: '读' },
        { label: '写', value: 'write' },
      ]);
    });

    it('与 Phase 2.1 properties 可同时使用', () => {
      const payload = adaptFormOutputToImportPayload({
        fields: [
          {
            type: 'select',
            label: '采购类型',
            properties: {
              required: true,
              description: '请选择采购类型',
            },
            options: ['物料采购', '服务采购'],
          },
        ],
      });

      const field = payload.schema.fieldSchema[0];
      expect(field?.required).toBe(true);
      expect(field?.description).toBe('请选择采购类型');
      expect(field?.specialSettings.options).toEqual([
        { label: '物料采购', value: '物料采购' },
        { label: '服务采购', value: '服务采购' },
      ]);
    });
  });

  describe('Phase 2.4 children', () => {
    it('场景1：采购明细 → subform children 含商品名称/数量/单价/金额', () => {
      const payload = adaptFormOutputToImportPayload({
        fields: [
          {
            type: 'subform',
            label: '采购明细',
            children: [
              { type: 'input_text', label: '商品名称' },
              { type: 'number', label: '数量' },
              { type: 'number', label: '单价' },
              { type: 'number', label: '金额' },
            ],
          },
        ],
      });

      const tree = inflateFields(payload.schema.fieldSchema);
      expect(tree).toHaveLength(1);
      expect(tree[0]?.type).toBe('subform');
      expect(tree[0]?.label).toBe('采购明细');
      expect(tree[0]?.children.map((f) => f.label)).toEqual(['商品名称', '数量', '单价', '金额']);
      expect(tree[0]?.children.map((f) => f.type)).toEqual([
        'input_text',
        'number',
        'number',
        'number',
      ]);
    });

    it('场景2：销售明细 → children 存在', () => {
      const payload = adaptFormOutputToImportPayload({
        fields: [
          {
            type: 'subform',
            label: '销售明细',
            children: [
              { type: 'input_text', label: '产品名称' },
              { type: 'number', label: '销售数量' },
            ],
          },
        ],
      });

      const subform = payload.schema.fieldSchema.find((f) => f.type === 'subform');
      const children = payload.schema.fieldSchema.filter((f) => f.parentId === subform?.id);
      expect(subform).toBeDefined();
      expect(children).toHaveLength(2);
    });

    it('场景3：费用明细 → select/number/textarea 子字段', () => {
      const payload = adaptFormOutputToImportPayload({
        fields: [
          {
            type: 'subform',
            label: '费用明细',
            children: [
              {
                type: 'select',
                label: '费用类型',
                options: ['差旅', '餐饮', '办公'],
              },
              { type: 'number', label: '金额' },
              { type: 'textarea', label: '备注' },
            ],
          },
        ],
      });

      const tree = inflateFields(payload.schema.fieldSchema);
      const children = tree[0]?.children ?? [];
      expect(children[0]?.type).toBe('select');
      expect(children[0]?.specialSettings.options).toEqual([
        { label: '差旅', value: '差旅' },
        { label: '餐饮', value: '餐饮' },
        { label: '办公', value: '办公' },
      ]);
      expect(children[1]?.type).toBe('number');
      expect(children[2]?.type).toBe('textarea');
    });

    it('普通字段带 children 时忽略', () => {
      const payload = adaptFormOutputToImportPayload({
        fields: [
          {
            type: 'input_text',
            label: '姓名',
            children: [{ type: 'number', label: '不应出现' }],
          },
        ],
      });

      expect(payload.schema.fieldSchema).toHaveLength(1);
      expect(payload.schema.fieldSchema[0]?.type).toBe('input_text');
    });

    it('过滤非法 children（null/string/无 type 对象）', () => {
      const payload = adaptFormOutputToImportPayload({
        fields: [
          {
            type: 'subform',
            label: '明细',
            children: [
              null,
              'invalid',
              { label: '无类型' },
              { type: 'input_text', label: '有效字段' },
            ],
          },
        ],
      });

      const tree = inflateFields(payload.schema.fieldSchema);
      expect(tree[0]?.children).toHaveLength(1);
      expect(tree[0]?.children[0]?.label).toBe('有效字段');
    });

    it('子字段复用 Phase 2.1 properties', () => {
      const payload = adaptFormOutputToImportPayload({
        fields: [
          {
            type: 'subform',
            label: '明细',
            children: [
              {
                type: 'input_text',
                label: '名称',
                properties: { required: true, description: '子表字段说明' },
              },
            ],
          },
        ],
      });

      const child = inflateFields(payload.schema.fieldSchema)[0]?.children[0];
      expect(child?.required).toBe(true);
      expect(child?.description).toBe('子表字段说明');
    });

    it('与 parentRef 扁平协议兼容', () => {
      const payload = adaptFormOutputToImportPayload({
        fields: [
          { ref: 'f_sub', label: '明细', type: 'subform' },
          { ref: 'f_name', label: '名称', type: 'input_text', parentRef: 'f_sub' },
        ],
      });

      const tree = inflateFields(payload.schema.fieldSchema);
      expect(tree[0]?.children).toHaveLength(1);
      expect(tree[0]?.children[0]?.label).toBe('名称');
    });
  });

  describe('Phase 2.5 formula', () => {
    it('场景1：采购明细 → 金额字段 formulaText 存在', () => {
      const payload = adaptFormOutputToImportPayload({
        fields: [
          {
            type: 'subform',
            label: '采购明细',
            children: [
              { type: 'input_text', label: '商品名称' },
              { type: 'number', label: '数量' },
              { type: 'number', label: '单价' },
              {
                type: 'number',
                label: '金额',
                formula: { expression: '{数量}*{单价}' },
              },
            ],
          },
        ],
      });

      const tree = inflateFields(payload.schema.fieldSchema);
      const amount = tree[0]?.children.find((f) => f.label === '金额');
      expect(amount?.specialSettings.formulaText).toBe('{数量}*{单价}');
    });

    it('场景2：销售订单 → 小计 formula 转换', () => {
      const payload = adaptFormOutputToImportPayload({
        fields: [
          {
            type: 'subform',
            label: '销售订单',
            children: [
              { type: 'number', label: '数量' },
              { type: 'number', label: '销售价格' },
              {
                type: 'number',
                label: '小计',
                formula: { expression: '{数量}*{销售价格}' },
              },
            ],
          },
        ],
      });

      const tree = inflateFields(payload.schema.fieldSchema);
      const subtotal = tree[0]?.children.find((f) => f.label === '小计');
      expect(subtotal?.specialSettings.formulaText).toBe('{数量}*{销售价格}');
    });

    it('场景3：费用报销总金额 → 无 formula 时安全忽略', () => {
      const payload = adaptFormOutputToImportPayload({
        fields: [{ type: 'number', label: '总金额' }],
      });

      const field = payload.schema.fieldSchema[0];
      expect(field?.label).toBe('总金额');
      expect(field?.specialSettings.formulaText).toBeUndefined();
    });

    it('非法 formula 字符串格式忽略', () => {
      const payload = adaptFormOutputToImportPayload({
        fields: [
          {
            type: 'number',
            label: '金额',
            formula: '数量*单价',
          },
        ],
      });

      expect(payload.schema.fieldSchema[0]?.specialSettings.formulaText).toBeUndefined();
    });

    it('非法 expression 非字符串忽略', () => {
      const payload = adaptFormOutputToImportPayload({
        fields: [
          {
            type: 'number',
            label: '金额',
            formula: { expression: 123 },
          },
        ],
      });

      expect(payload.schema.fieldSchema[0]?.specialSettings.formulaText).toBeUndefined();
    });

    it('input_text 带 formula 不写入 Schema', () => {
      const payload = adaptFormOutputToImportPayload({
        fields: [
          {
            type: 'input_text',
            label: '备注',
            formula: { expression: '{数量}+{单价}' },
          },
        ],
      });

      expect(payload.schema.fieldSchema[0]?.specialSettings.formulaText).toBeUndefined();
    });

    it('空 expression 不写入 Schema', () => {
      const payload = adaptFormOutputToImportPayload({
        fields: [
          {
            type: 'number',
            label: '金额',
            formula: { expression: '' },
          },
        ],
      });

      expect(payload.schema.fieldSchema[0]?.specialSettings.formulaText).toBeUndefined();
    });
  });

  describe('Phase 2.6 selectData', () => {
    it('场景1：销售订单客户选择 → select_data 配置与带出联系人', () => {
      const payload = adaptFormOutputToImportPayload({
        title: '销售订单',
        fields: [
          {
            type: 'select_data',
            label: '客户',
            selectData: {
              dataSource: { name: '客户' },
              mappingRules: [
                {
                  sourceDisplayPath: '联系人',
                  targetFieldLabel: '联系人',
                  sourceType: 'input_text',
                },
              ],
            },
          },
          { type: 'input_text', label: '联系人' },
        ],
      });

      const selectField = payload.schema.fieldSchema.find((f) => f.type === 'select_data');
      const contactField = payload.schema.fieldSchema.find((f) => f.label === '联系人');
      expect(selectField?.specialSettings.sourceFormName).toBe('客户');
      expect(Array.isArray(selectField?.specialSettings.mappingRules)).toBe(true);
      expect(selectField?.specialSettings.processConfigured).toBe(true);

      const rule = (selectField?.specialSettings.mappingRules as Array<Record<string, unknown>>)[0];
      expect(rule?.sourceDisplayPath).toBe('联系人');
      expect(rule?.targetFieldId).toBe(contactField?.id);
      expect(rule?.targetFieldLabel).toBe('联系人');
    });

    it('场景2：采购申请供应商选择 → dataSource 存在', () => {
      const payload = adaptFormOutputToImportPayload({
        title: '采购申请',
        fields: [
          {
            type: 'select_data',
            label: '供应商',
            selectData: {
              dataSource: { name: '供应商' },
            },
          },
        ],
      });

      const field = payload.schema.fieldSchema[0];
      expect(field?.type).toBe('select_data');
      expect(field?.specialSettings.sourceFormName).toBe('供应商');
    });

    it('场景3：非法 selectData 结构安全忽略', () => {
      const payload = adaptFormOutputToImportPayload({
        fields: [
          {
            type: 'select_data',
            label: '客户A',
            selectData: '客户',
          },
          {
            type: 'select_data',
            label: '客户B',
            selectData: {
              dataSource: { name: 123 },
              mappingRules: 'invalid',
            },
          },
        ],
      });

      expect(payload.schema.fieldSchema[0]?.specialSettings.sourceFormName).toBeUndefined();
      expect(payload.schema.fieldSchema[0]?.specialSettings.mappingRules).toBeUndefined();
      expect(payload.schema.fieldSchema[1]?.specialSettings.sourceFormName).toBeUndefined();
      expect(payload.schema.fieldSchema[1]?.specialSettings.mappingRules).toBeUndefined();
    });

    it('子表内 select_data 正常转换', () => {
      const payload = adaptFormOutputToImportPayload({
        fields: [
          {
            type: 'subform',
            label: '明细',
            children: [
              {
                type: 'select_data',
                label: '供应商',
                selectData: {
                  dataSource: { name: '供应商档案' },
                },
              },
            ],
          },
        ],
      });

      const tree = inflateFields(payload.schema.fieldSchema);
      const child = tree[0]?.children[0];
      expect(child?.type).toBe('select_data');
      expect(child?.specialSettings.sourceFormName).toBe('供应商档案');
    });

    it('与 Phase 2.1 properties 可同时使用', () => {
      const payload = adaptFormOutputToImportPayload({
        fields: [
          {
            type: 'select_data',
            label: '客户',
            properties: { required: true },
            selectData: {
              dataSource: { name: '客户' },
            },
          },
        ],
      });

      const field = payload.schema.fieldSchema[0];
      expect(field?.required).toBe(true);
      expect(field?.specialSettings.sourceFormName).toBe('客户');
    });
  });

  describe('Phase 2.7 queryData', () => {
    it('场景1：客户查询 → source / displayFields / filters / sort', () => {
      const payload = adaptFormOutputToImportPayload({
        fields: [
          {
            type: 'query',
            label: '客户查询',
            queryData: {
              dataSource: { name: '客户' },
              displayFields: ['客户名称', '联系人', '电话'],
              filters: [
                {
                  sourceDisplayPath: '状态',
                  operator: 'eq',
                  valueType: 'static',
                  staticValue: '启用',
                },
              ],
              sort: { field: '客户名称' },
            },
          },
        ],
      });

      const field = payload.schema.fieldSchema[0];
      expect(field?.type).toBe('query');
      expect(field?.specialSettings.sourceFormName).toBe('客户');
      expect(field?.specialSettings.selectedDisplayFields).toEqual(['客户名称', '联系人', '电话']);
      expect(field?.specialSettings.displayFieldsText).toBe('客户名称\n联系人\n电话');
      expect(Array.isArray(field?.specialSettings.filters)).toBe(true);
      expect((field?.specialSettings.filters as Array<Record<string, unknown>>)[0]).toMatchObject({
        sourceDisplayPath: '状态',
        operator: 'eq',
        valueType: 'static',
        staticValue: '启用',
      });
      expect(field?.specialSettings.sortField).toBe('客户名称');
      expect(field?.specialSettings.processConfigured).toBe(true);
    });

    it('场景2：商品库存查询 → query 配置正确', () => {
      const payload = adaptFormOutputToImportPayload({
        fields: [
          {
            type: 'query',
            label: '商品库存查询',
            queryData: {
              dataSource: { name: '商品库存' },
              displayFields: ['商品名称', '库存数量'],
              allowMultiple: true,
              sortField: '库存数量',
            },
          },
        ],
      });

      const field = payload.schema.fieldSchema[0];
      expect(field?.specialSettings.sourceFormName).toBe('商品库存');
      expect(field?.specialSettings.selectedDisplayFields).toEqual(['商品名称', '库存数量']);
      expect(field?.specialSettings.allowMultiple).toBe(true);
      expect(field?.specialSettings.sortField).toBe('库存数量');
    });

    it('场景3：非法 queryData 不污染 Schema', () => {
      const payload = adaptFormOutputToImportPayload({
        fields: [
          {
            type: 'query',
            label: '客户查询A',
            queryData: '客户',
          },
          {
            type: 'query',
            label: '客户查询B',
            queryData: {
              dataSource: { name: 123 },
              filters: 'invalid',
              sort: { field: 123 },
            },
          },
          {
            type: 'input_text',
            label: '姓名',
            queryData: {
              dataSource: { name: '不应写入' },
            },
          },
        ],
      });

      expect(payload.schema.fieldSchema[0]?.specialSettings.sourceFormName).toBeUndefined();
      expect(payload.schema.fieldSchema[0]?.specialSettings.filters).toBeUndefined();
      expect(payload.schema.fieldSchema[1]?.specialSettings.sourceFormName).toBeUndefined();
      expect(payload.schema.fieldSchema[1]?.specialSettings.sortField).toBeUndefined();
      expect(payload.schema.fieldSchema[2]?.specialSettings.sourceFormName).toBeUndefined();
    });

    it('子表 children 内 query 递归转换', () => {
      const payload = adaptFormOutputToImportPayload({
        fields: [
          {
            type: 'subform',
            label: '明细',
            children: [
              {
                type: 'query',
                label: '库存查询',
                queryData: {
                  dataSource: { name: '库存' },
                  displayFields: ['数量'],
                },
              },
            ],
          },
        ],
      });

      const tree = inflateFields(payload.schema.fieldSchema);
      const child = tree[0]?.children[0];
      expect(child?.type).toBe('query');
      expect(child?.specialSettings.sourceFormName).toBe('库存');
      expect(child?.specialSettings.selectedDisplayFields).toEqual(['数量']);
    });

    it('filters 可按 targetFieldLabel 解析 targetFieldId', () => {
      const payload = adaptFormOutputToImportPayload({
        fields: [
          { type: 'input_text', label: '客户名称' },
          {
            type: 'query',
            label: '客户查询',
            queryData: {
              dataSource: { name: '客户' },
              filters: [
                {
                  sourceDisplayPath: '名称',
                  operator: 'eq',
                  valueType: 'form_field',
                  targetFieldLabel: '客户名称',
                },
              ],
            },
          },
        ],
      });

      const nameField = payload.schema.fieldSchema.find((f) => f.label === '客户名称');
      const queryField = payload.schema.fieldSchema.find((f) => f.type === 'query');
      const filter = (queryField?.specialSettings.filters as Array<Record<string, unknown>>)[0];
      expect(filter?.targetFieldId).toBe(nameField?.id);
    });
  });

  describe('Phase 2.8 extended components', () => {
    it('场景1：项目管理 → date_range / member multiple / department multiple', () => {
      const payload = adaptFormOutputToImportPayload({
        title: '项目管理',
        fields: [
          {
            type: 'date_range',
            label: '项目周期',
            dateRange: { format: 'date' },
          },
          {
            type: 'member_picker',
            label: '项目成员',
            memberConfig: { multiple: true },
          },
          {
            type: 'department_picker',
            label: '负责部门',
            departmentConfig: { multiple: true },
          },
        ],
      });

      const dateRange = payload.schema.fieldSchema.find((f) => f.type === 'date_range');
      const member = payload.schema.fieldSchema.find((f) => f.label === '项目成员');
      const department = payload.schema.fieldSchema.find((f) => f.label === '负责部门');

      expect(dateRange?.specialSettings.format).toBe('YYYY-MM-DD');
      expect(dateRange?.specialSettings.startPlaceholder).toBe('开始日期');
      expect(dateRange?.specialSettings.endPlaceholder).toBe('结束日期');
      expect(member?.type).toBe('member_multi');
      expect(department?.type).toBe('department_multi');
    });

    it('场景2：员工档案 → checkbox / multi_select options', () => {
      const payload = adaptFormOutputToImportPayload({
        title: '员工档案',
        fields: [
          {
            type: 'checkbox',
            label: '技能标签',
            options: ['前端', '后端', '测试'],
          },
          {
            type: 'multi_select',
            label: '兴趣方向',
            options: [
              { label: '男', value: 'male' },
              { label: '女', value: 'female' },
            ],
          },
        ],
      });

      const checkbox = payload.schema.fieldSchema.find((f) => f.type === 'checkbox');
      const multiSelect = payload.schema.fieldSchema.find((f) => f.type === 'multi_select');

      expect(checkbox?.specialSettings.options).toEqual([
        { label: '前端', value: '前端' },
        { label: '后端', value: '后端' },
        { label: '测试', value: '测试' },
      ]);
      expect(multiSelect?.specialSettings.options).toEqual([
        { label: '男', value: 'male' },
        { label: '女', value: 'female' },
      ]);
    });

    it('场景3：非法输入不污染 Schema', () => {
      const payload = adaptFormOutputToImportPayload({
        fields: [
          {
            type: 'date_range',
            label: '周期',
            dateRange: 'invalid',
          },
          {
            type: 'input_text',
            label: '姓名',
            memberConfig: { multiple: true },
            departmentConfig: { multiple: true },
          },
          {
            type: 'member_picker',
            label: '成员',
            memberConfig: { multiple: 'yes' },
          },
        ],
      });

      expect(payload.schema.fieldSchema[0]?.specialSettings.format).toBeUndefined();
      expect(payload.schema.fieldSchema[1]?.type).toBe('input_text');
      expect(payload.schema.fieldSchema[2]?.type).toBe('member_picker');
    });

    it('子表 children 内 date_range 与 member multiple 递归转换', () => {
      const payload = adaptFormOutputToImportPayload({
        fields: [
          {
            type: 'subform',
            label: '明细',
            children: [
              {
                type: 'date_range',
                label: '起止日期',
                dateRange: { format: 'YYYY-MM' },
              },
              {
                type: 'member_picker',
                label: '参与人',
                memberConfig: { multiple: true },
              },
            ],
          },
        ],
      });

      const tree = inflateFields(payload.schema.fieldSchema);
      expect(tree[0]?.children[0]?.specialSettings.format).toBe('YYYY-MM');
      expect(tree[0]?.children[1]?.type).toBe('member_multi');
    });

    it('memberConfig.multiple=false 将 member_multi 降为 member_picker', () => {
      const payload = adaptFormOutputToImportPayload({
        fields: [
          {
            type: 'member_multi',
            label: '负责人',
            memberConfig: { multiple: false },
          },
        ],
      });

      expect(payload.schema.fieldSchema[0]?.type).toBe('member_picker');
    });
  });

  describe('Phase 2.9.1 serialConfig', () => {
    it('场景1：采购编号 → fixed/date/counter 转换', () => {
      const payload = adaptFormOutputToImportPayload({
        title: '采购申请',
        fields: [
          {
            type: 'serial_number',
            label: '采购编号',
            serialConfig: {
              rules: [
                { type: 'fixed', value: 'CG' },
                { type: 'date', preset: 'yyyyMMdd' },
                { type: 'counter', length: 4, resetCycle: 'month', initialValue: 1 },
              ],
            },
          },
        ],
      });

      const field = payload.schema.fieldSchema.find((f) => f.label === '采购编号');
      const rules = field?.specialSettings.rules as Array<Record<string, unknown>>;

      expect(field?.type).toBe('serial_number');
      expect(rules).toHaveLength(3);
      expect(rules[0]).toMatchObject({ type: 'literal', value: 'CG' });
      expect(rules[1]).toMatchObject({
        type: 'date',
        formatMode: 'preset',
        preset: 'yyyyMMdd',
      });
      expect(rules[2]).toMatchObject({
        type: 'counter',
        digits: 4,
        resetCycle: 'month',
        initialValue: 1,
        fixedDigits: true,
      });
    });

    it('场景2：合同编号 → date/counter 转换', () => {
      const payload = adaptFormOutputToImportPayload({
        title: '合同管理',
        fields: [
          {
            type: 'serial_number',
            label: '合同编号',
            serialConfig: {
              rules: [
                { type: 'date', format: 'yyyyMM' },
                { type: 'counter', digits: 5, resetCycle: 'year', fixedDigits: false },
              ],
            },
          },
        ],
      });

      const field = payload.schema.fieldSchema.find((f) => f.label === '合同编号');
      const rules = field?.specialSettings.rules as Array<Record<string, unknown>>;

      expect(rules).toHaveLength(2);
      expect(rules[0]).toMatchObject({
        type: 'date',
        formatMode: 'preset',
        preset: 'yyyyMM',
      });
      expect(rules[1]).toMatchObject({
        type: 'counter',
        digits: 5,
        resetCycle: 'year',
        fixedDigits: false,
      });
    });

    it('场景3：非法 serialConfig 不污染 Schema', () => {
      const payload = adaptFormOutputToImportPayload({
        fields: [
          {
            type: 'serial_number',
            label: '无效配置字符串',
            serialConfig: 'invalid',
          },
          {
            type: 'serial_number',
            label: '无效 rules',
            serialConfig: { rules: 'not-array' },
          },
          {
            type: 'serial_number',
            label: '过滤非法规则',
            serialConfig: {
              rules: [
                { type: 'unknown' },
                { type: 'fixed' },
                { type: 'counter', length: 'abc' },
                { type: 'fixed', value: 'OK' },
              ],
            },
          },
          {
            type: 'input_text',
            label: '姓名',
            serialConfig: { rules: [{ type: 'fixed', value: 'X' }] },
          },
        ],
      });

      expect(
        payload.schema.fieldSchema.find((f) => f.label === '无效配置字符串')?.specialSettings.rules,
      ).toBeUndefined();
      expect(
        payload.schema.fieldSchema.find((f) => f.label === '无效 rules')?.specialSettings.rules,
      ).toBeUndefined();

      const filtered = payload.schema.fieldSchema.find((f) => f.label === '过滤非法规则');
      const rules = filtered?.specialSettings.rules as Array<Record<string, unknown>>;
      expect(rules).toHaveLength(1);
      expect(rules[0]).toMatchObject({ type: 'literal', value: 'OK' });

      expect(
        payload.schema.fieldSchema.find((f) => f.label === '姓名')?.specialSettings.rules,
      ).toBeUndefined();
    });

    it('场景4：subform children 内 serial_number 递归转换', () => {
      const payload = adaptFormOutputToImportPayload({
        fields: [
          {
            type: 'subform',
            label: '明细',
            children: [
              {
                type: 'serial_number',
                label: '行流水号',
                serialConfig: {
                  rules: [
                    { type: 'fixed', value: 'L' },
                    { type: 'counter', length: 3 },
                  ],
                },
              },
            ],
          },
        ],
      });

      const tree = inflateFields(payload.schema.fieldSchema);
      const serialField = tree[0]?.children.find((f) => f.type === 'serial_number');
      const rules = serialField?.specialSettings.rules as Array<Record<string, unknown>>;

      expect(serialField?.label).toBe('行流水号');
      expect(rules).toHaveLength(2);
      expect(rules[0]).toMatchObject({ type: 'literal', value: 'L' });
      expect(rules[1]).toMatchObject({ type: 'counter', digits: 3 });
    });
  });

  describe('Phase 2.9.2 attachmentConfig', () => {
    it('场景1：合同附件 → maxCount / maxSize / accept 转换', () => {
      const payload = adaptFormOutputToImportPayload({
        title: '合同管理',
        fields: [
          {
            type: 'attachment',
            label: '合同附件',
            attachmentConfig: {
              maxCount: 5,
              maxSize: 20,
              accept: ['.pdf', '.doc'],
            },
          },
        ],
      });

      const field = payload.schema.fieldSchema.find((f) => f.label === '合同附件');
      expect(field?.type).toBe('attachment');
      expect(field?.specialSettings.maxCount).toBe(5);
      expect(field?.specialSettings.maxSizeMB).toBe(20);
      expect(field?.specialSettings.allowedTypes).toBe('.pdf,.doc');
    });

    it('场景2：采购附件 → PDF / Excel 及文案转换', () => {
      const payload = adaptFormOutputToImportPayload({
        title: '采购申请',
        fields: [
          {
            type: 'attachment',
            label: '采购附件',
            attachmentConfig: {
              buttonText: '上传采购文件',
              placeholder: '请上传 PDF 或 Excel',
              accept: ['.pdf', '.xlsx', '', '  '],
            },
          },
        ],
      });

      const field = payload.schema.fieldSchema.find((f) => f.label === '采购附件');
      expect(field?.specialSettings.buttonText).toBe('上传采购文件');
      expect(field?.specialSettings.placeholder).toBe('请上传 PDF 或 Excel');
      expect(field?.specialSettings.allowedTypes).toBe('.pdf,.xlsx');
    });

    it('场景3：非法 attachmentConfig 不污染 Schema', () => {
      const payload = adaptFormOutputToImportPayload({
        fields: [
          {
            type: 'attachment',
            label: '无效配置字符串',
            attachmentConfig: 'invalid',
          },
          {
            type: 'attachment',
            label: '无效数值与 accept',
            attachmentConfig: {
              maxCount: '5',
              maxSize: '20',
              accept: '.pdf,.doc',
            },
          },
          {
            type: 'attachment',
            label: '空 accept 数组',
            attachmentConfig: {
              accept: ['', '  '],
            },
          },
          {
            type: 'input_text',
            label: '姓名',
            attachmentConfig: {
              maxCount: 3,
              accept: ['.pdf'],
            },
          },
        ],
      });

      expect(
        payload.schema.fieldSchema.find((f) => f.label === '无效配置字符串')?.specialSettings
          .maxCount,
      ).toBeUndefined();
      expect(
        payload.schema.fieldSchema.find((f) => f.label === '无效数值与 accept')?.specialSettings
          .maxCount,
      ).toBeUndefined();
      expect(
        payload.schema.fieldSchema.find((f) => f.label === '无效数值与 accept')?.specialSettings
          .maxSizeMB,
      ).toBeUndefined();
      expect(
        payload.schema.fieldSchema.find((f) => f.label === '无效数值与 accept')?.specialSettings
          .allowedTypes,
      ).toBeUndefined();
      expect(
        payload.schema.fieldSchema.find((f) => f.label === '空 accept 数组')?.specialSettings
          .allowedTypes,
      ).toBeUndefined();
      expect(
        payload.schema.fieldSchema.find((f) => f.label === '姓名')?.specialSettings.maxCount,
      ).toBeUndefined();
    });

    it('场景4：subform children 内 attachment 递归转换', () => {
      const payload = adaptFormOutputToImportPayload({
        fields: [
          {
            type: 'subform',
            label: '明细',
            children: [
              {
                type: 'attachment',
                label: '行附件',
                attachmentConfig: {
                  maxCount: 2,
                  maxSize: 10,
                  accept: ['.jpg', '.png'],
                },
              },
            ],
          },
        ],
      });

      const tree = inflateFields(payload.schema.fieldSchema);
      const attachmentField = tree[0]?.children.find((f) => f.type === 'attachment');

      expect(attachmentField?.label).toBe('行附件');
      expect(attachmentField?.specialSettings.maxCount).toBe(2);
      expect(attachmentField?.specialSettings.maxSizeMB).toBe(10);
      expect(attachmentField?.specialSettings.allowedTypes).toBe('.jpg,.png');
    });
  });

  describe('Phase 2.9.3 imageConfig', () => {
    it('场景1：现场照片 → maxCount / recognition 转换', () => {
      const payload = adaptFormOutputToImportPayload({
        title: '巡检表单',
        fields: [
          {
            type: 'image_upload',
            label: '现场照片',
            imageConfig: {
              maxCount: 9,
              recognition: true,
            },
          },
        ],
      });

      const field = payload.schema.fieldSchema.find((f) => f.label === '现场照片');
      expect(field?.type).toBe('image_upload');
      expect(field?.specialSettings.maxCount).toBe(9);
      expect(field?.specialSettings.enableImageRecognition).toBe(true);
    });

    it('场景2：身份证照片 → maxSize / accept 转换', () => {
      const payload = adaptFormOutputToImportPayload({
        title: '实名认证',
        fields: [
          {
            type: 'image_upload',
            label: '身份证照片',
            imageConfig: {
              maxSize: 5,
              accept: ['.jpg', '.jpeg', '.png'],
            },
          },
        ],
      });

      const field = payload.schema.fieldSchema.find((f) => f.label === '身份证照片');
      expect(field?.specialSettings.maxSizeMB).toBe(5);
      expect(field?.specialSettings.allowedTypes).toBe('.jpg,.jpeg,.png');
    });

    it('场景3：产品图片 → displayMode 转换', () => {
      const payload = adaptFormOutputToImportPayload({
        title: '商品管理',
        fields: [
          {
            type: 'image_upload',
            label: '产品图片',
            imageConfig: {
              displayMode: 'list',
              buttonText: '上传产品图',
              placeholder: '支持 JPG/PNG',
            },
          },
        ],
      });

      const field = payload.schema.fieldSchema.find((f) => f.label === '产品图片');
      expect(field?.specialSettings.displayMode).toBe('list');
      expect(field?.specialSettings.buttonText).toBe('上传产品图');
      expect(field?.specialSettings.placeholder).toBe('支持 JPG/PNG');
    });

    it('场景4：非法 imageConfig 不污染 Schema，且 subform children 递归转换', () => {
      const pollutedPayload = adaptFormOutputToImportPayload({
        fields: [
          {
            type: 'image_upload',
            label: '无效配置字符串',
            imageConfig: 'invalid',
          },
          {
            type: 'image_upload',
            label: '无效字段值',
            imageConfig: {
              maxCount: '9',
              maxSize: '10',
              accept: '.jpg,.png',
              displayMode: 'grid',
              recognition: 'yes',
            },
          },
          {
            type: 'input_text',
            label: '姓名',
            imageConfig: {
              maxCount: 3,
              recognition: true,
            },
          },
        ],
      });

      expect(
        pollutedPayload.schema.fieldSchema.find((f) => f.label === '无效配置字符串')
          ?.specialSettings.maxCount,
      ).toBeUndefined();
      expect(
        pollutedPayload.schema.fieldSchema.find((f) => f.label === '无效字段值')?.specialSettings
          .maxCount,
      ).toBeUndefined();
      expect(
        pollutedPayload.schema.fieldSchema.find((f) => f.label === '无效字段值')?.specialSettings
          .maxSizeMB,
      ).toBeUndefined();
      expect(
        pollutedPayload.schema.fieldSchema.find((f) => f.label === '无效字段值')?.specialSettings
          .allowedTypes,
      ).toBeUndefined();
      expect(
        pollutedPayload.schema.fieldSchema.find((f) => f.label === '无效字段值')?.specialSettings
          .displayMode,
      ).toBeUndefined();
      expect(
        pollutedPayload.schema.fieldSchema.find((f) => f.label === '无效字段值')?.specialSettings
          .enableImageRecognition,
      ).toBeUndefined();
      expect(
        pollutedPayload.schema.fieldSchema.find((f) => f.label === '姓名')?.specialSettings
          .maxCount,
      ).toBeUndefined();

      const subformPayload = adaptFormOutputToImportPayload({
        fields: [
          {
            type: 'subform',
            label: '明细',
            children: [
              {
                type: 'image_upload',
                label: '行图片',
                imageConfig: {
                  maxCount: 3,
                  maxSize: 8,
                  accept: ['.webp'],
                  displayMode: 'card',
                  recognition: false,
                },
              },
            ],
          },
        ],
      });

      const tree = inflateFields(subformPayload.schema.fieldSchema);
      const imageField = tree[0]?.children.find((f) => f.type === 'image_upload');

      expect(imageField?.label).toBe('行图片');
      expect(imageField?.specialSettings.maxCount).toBe(3);
      expect(imageField?.specialSettings.maxSizeMB).toBe(8);
      expect(imageField?.specialSettings.allowedTypes).toBe('.webp');
      expect(imageField?.specialSettings.displayMode).toBe('card');
      expect(imageField?.specialSettings.enableImageRecognition).toBe(false);
    });
  });

  describe('Phase 2.9.4 tabs', () => {
    it('场景1：员工档案 tabs → tab 生成与 tab 内字段', () => {
      const payload = adaptFormOutputToImportPayload({
        title: '员工档案',
        fields: [
          {
            type: 'tabs',
            label: '员工档案',
            tabs: [
              {
                title: '基础信息',
                children: [{ type: 'input_text', label: '姓名' }],
              },
            ],
          },
        ],
      });

      const tree = inflateFields(payload.schema.fieldSchema);
      const tabsField = tree.find((f) => f.type === 'tabs');

      expect(tabsField?.label).toBe('员工档案');
      expect(tabsField?.specialSettings.tabs).toEqual([{ id: 'tab_1', label: '基础信息' }]);
      expect(tabsField?.specialSettings.activeTabId).toBe('tab_1');
      expect(tabsField?.children).toHaveLength(1);
      expect(tabsField?.children[0]?.label).toBe('姓名');
      expect(tabsField?.children[0]?.tabId).toBe('tab_1');
    });

    it('场景2：客户资料 tabs → 多个 tab 生成', () => {
      const payload = adaptFormOutputToImportPayload({
        title: '客户资料',
        fields: [
          {
            type: 'tabs',
            label: '客户资料',
            tabs: [
              {
                title: '基本信息',
                children: [{ type: 'input_text', label: '客户名称' }],
              },
              {
                title: '联系信息',
                children: [{ type: 'input_text', label: '联系电话' }],
              },
            ],
          },
        ],
      });

      const tree = inflateFields(payload.schema.fieldSchema);
      const tabsField = tree.find((f) => f.type === 'tabs');
      const tabOneChild = tabsField?.children.find((f) => f.tabId === 'tab_1');
      const tabTwoChild = tabsField?.children.find((f) => f.tabId === 'tab_2');

      expect(tabsField?.specialSettings.tabs).toEqual([
        { id: 'tab_1', label: '基本信息' },
        { id: 'tab_2', label: '联系信息' },
      ]);
      expect(tabsField?.specialSettings.activeTabId).toBe('tab_1');
      expect(tabOneChild?.label).toBe('客户名称');
      expect(tabTwoChild?.label).toBe('联系电话');
    });

    it('场景3：tab 内 subform / formula / select 及 subform 内 tabs 递归转换', () => {
      const payload = adaptFormOutputToImportPayload({
        title: '业务表单',
        fields: [
          {
            type: 'tabs',
            label: '业务分区',
            tabs: [
              {
                title: '明细',
                children: [
                  {
                    type: 'subform',
                    label: '采购明细',
                    children: [
                      {
                        type: 'select',
                        label: '类型',
                        options: ['物料', '服务'],
                      },
                      {
                        type: 'number',
                        label: '金额',
                        formula: { expression: '[数量]*[单价]' },
                      },
                      {
                        type: 'tabs',
                        label: '内层标签',
                        tabs: [
                          {
                            title: '补充',
                            children: [{ type: 'textarea', label: '备注' }],
                          },
                        ],
                      },
                    ],
                  },
                ],
              },
            ],
          },
        ],
      });

      const tree = inflateFields(payload.schema.fieldSchema);
      const outerTabs = tree.find((f) => f.type === 'tabs');
      const subform = outerTabs?.children.find((f) => f.type === 'subform');
      const subformChildren = subform?.children ?? [];
      const innerTabs = subformChildren.find((f) => f.type === 'tabs');

      expect(subform?.label).toBe('采购明细');
      expect(subform?.tabId).toBe('tab_1');
      expect(subformChildren[0]?.specialSettings.options).toEqual([
        { label: '物料', value: '物料' },
        { label: '服务', value: '服务' },
      ]);
      expect(subformChildren[1]?.specialSettings.formulaText).toBe('[数量]*[单价]');
      expect(innerTabs?.specialSettings.tabs).toEqual([{ id: 'tab_1', label: '补充' }]);
      expect(innerTabs?.children[0]?.label).toBe('备注');
    });

    it('场景4：非法 tabs 结构不污染 Schema', () => {
      const payload = adaptFormOutputToImportPayload({
        fields: [
          {
            type: 'tabs',
            label: '无效 tabs 字符串',
            tabs: 'invalid',
          },
          {
            type: 'tabs',
            label: '过滤非法 tab',
            tabs: [
              null,
              { title: '' },
              { title: '有效页', children: [{ type: 'input_text', label: '保留字段' }] },
              { title: '无 type 子项', children: [{ label: '应忽略' }] },
            ],
          },
          {
            type: 'input_text',
            label: '姓名',
            tabs: [{ title: '不应生效', children: [{ type: 'number', label: 'X' }] }],
          },
        ],
      });

      const invalidStringTabs = payload.schema.fieldSchema.find(
        (f) => f.label === '无效 tabs 字符串',
      );
      const filteredTabs = payload.schema.fieldSchema.find((f) => f.label === '过滤非法 tab');
      const tree = inflateFields(payload.schema.fieldSchema);
      const filteredTabsTree = tree.find((f) => f.label === '过滤非法 tab');

      expect(invalidStringTabs?.specialSettings.tabs).toBeUndefined();
      expect(
        payload.schema.fieldSchema.filter((f) => f.parentId === invalidStringTabs?.id),
      ).toHaveLength(0);
      expect(filteredTabs?.specialSettings.tabs).toEqual([
        { id: 'tab_1', label: '有效页' },
        { id: 'tab_2', label: '无 type 子项' },
      ]);
      expect(filteredTabsTree?.children).toHaveLength(1);
      expect(filteredTabsTree?.children[0]?.label).toBe('保留字段');
      expect(
        payload.schema.fieldSchema.find((f) => f.label === '姓名')?.specialSettings.tabs,
      ).toBeUndefined();
    });
  });

  describe('Phase 2.9.5 richTextConfig', () => {
    it('场景1：审批说明富文本 → rich_text 类型与配置转换', () => {
      const payload = adaptFormOutputToImportPayload({
        title: '审批表单',
        fields: [
          {
            type: 'rich_text',
            label: '审批说明',
            richTextConfig: {
              placeholder: '请输入审批说明',
              defaultContent: '',
              height: 300,
            },
          },
        ],
      });

      const field = payload.schema.fieldSchema.find((f) => f.label === '审批说明');
      expect(field?.type).toBe('rich_text');
      expect(field?.specialSettings.placeholder).toBe('请输入审批说明');
      expect(field?.specialSettings.defaultValue).toBe('');
      expect(field?.specialSettings.defaultMode).toBe('custom');
      expect(field?.specialSettings.minHeight).toBe(300);
    });

    it('场景2：合同条款 → placeholder 转换', () => {
      const payload = adaptFormOutputToImportPayload({
        title: '合同管理',
        fields: [
          {
            type: 'rich_text',
            label: '合同条款',
            richTextConfig: {
              placeholder: '请填写合同条款正文',
            },
          },
        ],
      });

      const field = payload.schema.fieldSchema.find((f) => f.label === '合同条款');
      expect(field?.specialSettings.placeholder).toBe('请填写合同条款正文');
      expect(field?.specialSettings.minHeight).toBeUndefined();
    });

    it('场景3：默认内容高度 → defaultContent / height 转换', () => {
      const payload = adaptFormOutputToImportPayload({
        fields: [
          {
            type: 'rich_text',
            label: '产品说明',
            richTextConfig: {
              defaultContent: '<p>默认说明</p>',
              height: 280,
            },
          },
        ],
      });

      const field = payload.schema.fieldSchema.find((f) => f.label === '产品说明');
      expect(field?.specialSettings.defaultValue).toBe('<p>默认说明</p>');
      expect(field?.specialSettings.defaultMode).toBe('custom');
      expect(field?.specialSettings.minHeight).toBe(280);
    });

    it('场景4：非法 richTextConfig 不污染 Schema，且 tabs/subform 内递归转换', () => {
      const pollutedPayload = adaptFormOutputToImportPayload({
        fields: [
          {
            type: 'rich_text',
            label: '无效配置字符串',
            richTextConfig: 'invalid',
          },
          {
            type: 'rich_text',
            label: '无效字段类型',
            richTextConfig: {
              placeholder: 123,
              defaultContent: { html: 'x' },
              height: '300',
            },
          },
          {
            type: 'input_text',
            label: '姓名',
            richTextConfig: {
              placeholder: '不应生效',
            },
          },
        ],
      });

      expect(
        pollutedPayload.schema.fieldSchema.find((f) => f.label === '无效配置字符串')
          ?.specialSettings.placeholder,
      ).toBeUndefined();
      expect(
        pollutedPayload.schema.fieldSchema.find((f) => f.label === '无效字段类型')?.specialSettings
          .placeholder,
      ).toBeUndefined();
      expect(
        pollutedPayload.schema.fieldSchema.find((f) => f.label === '无效字段类型')?.specialSettings
          .defaultValue,
      ).toBeUndefined();
      expect(
        pollutedPayload.schema.fieldSchema.find((f) => f.label === '无效字段类型')?.specialSettings
          .minHeight,
      ).toBeUndefined();
      expect(
        pollutedPayload.schema.fieldSchema.find((f) => f.label === '姓名')?.specialSettings
          .placeholder,
      ).toBeUndefined();

      const nestedPayload = adaptFormOutputToImportPayload({
        fields: [
          {
            type: 'tabs',
            label: '分区',
            tabs: [
              {
                title: '说明',
                children: [
                  {
                    type: 'rich_text',
                    label: 'Tab 内富文本',
                    richTextConfig: { placeholder: 'Tab 占位', height: 320 },
                  },
                ],
              },
            ],
          },
          {
            type: 'subform',
            label: '明细',
            children: [
              {
                type: 'rich_text',
                label: '子表富文本',
                richTextConfig: {
                  defaultContent: '<p>子表默认</p>',
                  height: 240,
                },
              },
            ],
          },
        ],
      });

      const tree = inflateFields(nestedPayload.schema.fieldSchema);
      const tabRichText = tree
        .find((f) => f.type === 'tabs')
        ?.children.find((f) => f.type === 'rich_text');
      const subformRichText = tree
        .find((f) => f.type === 'subform')
        ?.children.find((f) => f.type === 'rich_text');

      expect(tabRichText?.specialSettings.placeholder).toBe('Tab 占位');
      expect(tabRichText?.specialSettings.minHeight).toBe(320);
      expect(subformRichText?.specialSettings.defaultValue).toBe('<p>子表默认</p>');
      expect(subformRichText?.specialSettings.minHeight).toBe(240);
    });
  });
});

describe('V1 form_output canonical type pass-through', () => {
  it('member_picker flows through V1 planV1FormOutputApply to FormRuntime', () => {
    const plan = planV1FormOutputApply({
      apply_mode: 'immediate',
      form_output: {
        title: '人员表单',
        fields: [{ ref: 'f_m', label: '负责人', type: 'member_picker' }],
      },
    });

    expect(plan.disposition).toBe('immediate');
    expect(plan.error).toBeNull();
    expect(plan.importPayload?.schema.fieldSchema[0]?.type).toBe('member_picker');
  });

  it('department_picker flows through V1 planV1FormOutputApply to FormRuntime', () => {
    const plan = planV1FormOutputApply({
      apply_mode: 'immediate',
      form_output: {
        title: '部门表单',
        fields: [{ ref: 'f_d', label: '所属部门', type: 'department_picker' }],
      },
    });

    expect(plan.disposition).toBe('immediate');
    expect(plan.error).toBeNull();
    expect(plan.importPayload?.schema.fieldSchema[0]?.type).toBe('department_picker');
  });
});
