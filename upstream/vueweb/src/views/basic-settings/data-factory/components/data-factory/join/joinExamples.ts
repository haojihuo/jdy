/**
 * 关联节点右侧「说明 + 示例表」的静态演示数据（与真实画布数据无关，仅用于帮助理解 LEFT/INNER/RIGHT）。
 * 切换 joinType 时由 {@link JoinExamplePanel} 读取对应条目渲染。
 */

export type JoinTypeKey = 'left' | 'inner' | 'right';

/** 示例表格：列标题 + 若干行（单元格 null 表示空值） */
export interface JoinDemoTable {
  /** 卡片标题，如「左表」 */
  label: string;
  /** 视觉主题：左表暖色 / 右表冷色 / 结果中性 */
  theme: 'left' | 'right' | 'result';
  columns: string[];
  rows: Array<Array<string | null>>;
}

export interface JoinExampleBundle {
  /** 与关联类型按钮文案一致 */
  title: string;
  /** 一句话说明 */
  description: string;
  /** 关联条件示意（非真实 SQL，仅展示逻辑） */
  conditionLine: string;
  leftTable: JoinDemoTable;
  rightTable: JoinDemoTable;
  resultTable: JoinDemoTable;
}

/** 三种关联类型对应的示例（内容可随产品文案调整，不影响保存与执行 SQL） */
export const JOIN_EXAMPLES: Record<JoinTypeKey, JoinExampleBundle> = {
  left: {
    title: '左关联（LEFT JOIN）',
    description:
      '保留左表全部行；右表无匹配时，右侧字段为空。适用于「以左表为主表，补充右表信息」的场景。',
    conditionLine: '左表.合同编号 = 右表.合同编号',
    leftTable: {
      label: '左表',
      theme: 'left',
      columns: ['合同编号', '入库产品'],
      rows: [
        ['C001', '物料A'],
        ['C002', '物料B'],
        ['C003', '物料C'],
      ],
    },
    rightTable: {
      label: '右表',
      theme: 'right',
      columns: ['合同编号', '出库产品'],
      rows: [
        ['C001', '成品X'],
        ['C002', '成品Y'],
      ],
    },
    resultTable: {
      label: '关联结果',
      theme: 'result',
      columns: ['合同编号', '入库产品', '合同编号_右', '出库产品'],
      rows: [
        ['C001', '物料A', 'C001', '成品X'],
        ['C002', '物料B', 'C002', '成品Y'],
        ['C003', '物料C', null, null],
      ],
    },
  },
  inner: {
    title: '内关联（INNER JOIN）',
    description: '仅保留左右两侧在连接字段上能匹配到的行；任一侧无匹配则整行不出现在结果中。',
    conditionLine: '左表.合同编号 = 右表.合同编号',
    leftTable: {
      label: '左表',
      theme: 'left',
      columns: ['合同编号', '入库产品'],
      rows: [
        ['C001', '物料A'],
        ['C002', '物料B'],
        ['C003', '物料C'],
      ],
    },
    rightTable: {
      label: '右表',
      theme: 'right',
      columns: ['合同编号', '出库产品'],
      rows: [
        ['C001', '成品X'],
        ['C002', '成品Y'],
      ],
    },
    resultTable: {
      label: '关联结果',
      theme: 'result',
      columns: ['合同编号', '入库产品', '合同编号_右', '出库产品'],
      rows: [
        ['C001', '物料A', 'C001', '成品X'],
        ['C002', '物料B', 'C002', '成品Y'],
      ],
    },
  },
  right: {
    title: '右关联（RIGHT JOIN）',
    description:
      '保留右表全部行；左表无匹配时，左侧字段为空。与左关联对称，适用于「以右表为主表」的场景。',
    conditionLine: '左表.合同编号 = 右表.合同编号',
    leftTable: {
      label: '左表',
      theme: 'left',
      columns: ['合同编号', '入库产品'],
      rows: [
        ['C001', '物料A'],
        ['C002', '物料B'],
      ],
    },
    rightTable: {
      label: '右表',
      theme: 'right',
      columns: ['合同编号', '出库产品'],
      rows: [
        ['C001', '成品X'],
        ['C002', '成品Y'],
        ['C003', '成品Z'],
      ],
    },
    resultTable: {
      label: '关联结果',
      theme: 'result',
      columns: ['合同编号', '入库产品', '合同编号_右', '出库产品'],
      rows: [
        ['C001', '物料A', 'C001', '成品X'],
        ['C002', '物料B', 'C002', '成品Y'],
        [null, null, 'C003', '成品Z'],
      ],
    },
  },
};

export function getJoinExample(joinType: JoinTypeKey): JoinExampleBundle {
  return JOIN_EXAMPLES[joinType] ?? JOIN_EXAMPLES.inner;
}
