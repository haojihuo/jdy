/**
 * 公式编辑器：函数分类与说明（与 {@link evaluateFormula} / PHP CleanFormulaEvaluator 能力对齐）。
 */
export type FormulaFunctionCategoryId = 'math' | 'text' | 'date' | 'logic';

/**
 * 公式函数元数据（与「计算字段」说明结构对齐）。
 * - `label`：中文短标题，用于列表第二行；缺省时由 {@link getFormulaListSubtitle} 从 description 推导。
 * - `template`：插入模板；缺省时使用 {@link insertSnippet}，再缺省为 `NAME()`。
 */
export interface FormulaFunctionDef {
  /** 函数名，大写展示 */
  name: string;
  /** 中文短标题（如「取年份」），列表与说明区展示 */
  label?: string;
  /** 一句话说明 */
  description: string;
  /** 语法模板 */
  usage: string;
  /** 示例表达式 */
  example: string;
  /** 点击插入到编辑器的片段（若为空则插入 name + '('） */
  insertSnippet?: string;
  /** 插入模板，优先级高于 insertSnippet（与产品文档中的 template 字段一致） */
  template?: string;
}

/** 与产品文档中的 FormulaFunctionItem 命名一致（目录行即此结构） */
export type FormulaFunctionItem = FormulaFunctionDef;

export interface FormulaFunctionCategory {
  id: FormulaFunctionCategoryId;
  title: string;
  items: FormulaFunctionDef[];
}

export const FORMULA_FUNCTION_CATALOG: FormulaFunctionCategory[] = [
  {
    id: 'math',
    title: '数学函数',
    items: [
      {
        name: 'AVERAGE',
        description: '返回所有参数的平均值（空参数时返回 0）。',
        usage: 'AVERAGE(数值1, 数值2, …)',
        example: 'AVERAGE([语文], [数学], [英语])',
        insertSnippet: 'AVERAGE(, )',
      },
      {
        name: 'CEILING',
        description:
          '向上取整；单参数同 CEIL；双参数时按 significance 向上取整（与 Excel 常见用法一致）。',
        usage: 'CEILING(数值) 或 CEILING(数值, 基数)',
        example: 'CEILING([金额], 0.05)',
        insertSnippet: 'CEILING(, )',
      },
      {
        name: 'COS',
        description: '余弦，参数为弧度。',
        usage: 'COS(弧度)',
        example: 'COS(RADIANS([角度]))',
        insertSnippet: 'COS()',
      },
      {
        name: 'COT',
        description: '余切，参数为弧度。',
        usage: 'COT(弧度)',
        example: 'COT(RADIANS(45))',
        insertSnippet: 'COT()',
      },
      {
        name: 'COUNT',
        description: '统计参数中为数字的个数（含可解析为数字的文本）。',
        usage: 'COUNT(字段或表达式1, …)',
        example: 'COUNT([Q1], [Q2], [Q3])',
        insertSnippet: 'COUNT(, )',
      },
      {
        name: 'COUNTIF',
        description: '判断单个单元格是否满足条件，满足返回 1，否则 0。',
        usage: 'COUNTIF(字段, "条件")',
        example: 'COUNTIF([分数], ">=60")',
        insertSnippet: 'COUNTIF(, ">=60")',
      },
      {
        name: 'FLOOR',
        description: '向下取整为不大于该数的最大整数。',
        usage: 'FLOOR(表达式)',
        example: 'FLOOR([件数])',
        insertSnippet: 'FLOOR()',
      },
      {
        name: 'FIXED',
        description: '将数字格式化为固定小数位的字符串。',
        usage: 'FIXED(数值, 小数位数)',
        example: 'FIXED([金额], 2)',
        insertSnippet: 'FIXED(, 2)',
      },
      {
        name: 'INT',
        description: '向下取整到最接近的整数（与 Excel INT 一致）。',
        usage: 'INT(表达式)',
        example: 'INT([件数])',
        insertSnippet: 'INT()',
      },
      {
        name: 'LARGE',
        description: '返回参数中第 k 大的数；最后一个参数为 k（从 1 开始）。',
        usage: 'LARGE(数值1, 数值2, …, k)',
        example: 'LARGE([语文], [数学], [英语], 2)',
        insertSnippet: 'LARGE(, , 2)',
      },
      {
        name: 'LOG',
        description: '对数；单参数为以 10 为底；双参数为以第二个参数为底。',
        usage: 'LOG(数值) 或 LOG(数值, 底)',
        example: 'LOG(100)',
        insertSnippet: 'LOG()',
      },
      {
        name: 'MOD',
        description: '求余（Excel 风格，负数结果与除数符号一致）。',
        usage: 'MOD(被除数, 除数)',
        example: 'MOD([序号], 7)',
        insertSnippet: 'MOD(, )',
      },
      {
        name: 'MAX',
        description: '返回参数中的最大值。',
        usage: 'MAX(数值1, …)',
        example: 'MAX([成本], [运费])',
        insertSnippet: 'MAX(, )',
      },
      {
        name: 'MIN',
        description: '返回参数中的最小值。',
        usage: 'MIN(数值1, …)',
        example: 'MIN([库存], [安全库存])',
        insertSnippet: 'MIN(, )',
      },
      {
        name: 'POWER',
        description: '幂运算，返回 底数^指数。',
        usage: 'POWER(底数, 指数)',
        example: 'POWER([边长], 2)',
        insertSnippet: 'POWER(, )',
      },
      {
        name: 'PRODUCT',
        description: '返回所有参数的乘积（无参数时返回 0）。',
        usage: 'PRODUCT(数值1, …)',
        example: 'PRODUCT([单价], [数量])',
        insertSnippet: 'PRODUCT(, )',
      },
      {
        name: 'RADIANS',
        description: '角度转弧度。',
        usage: 'RADIANS(角度)',
        example: 'RADIANS(90)',
        insertSnippet: 'RADIANS()',
      },
      {
        name: 'RAND',
        description: '返回 0～1 之间的随机小数（每次求值可能不同）。',
        usage: 'RAND()',
        example: 'RAND()',
        insertSnippet: 'RAND()',
      },
      {
        name: 'ROUND',
        description: '四舍五入到指定小数位。',
        usage: 'ROUND(表达式, 小数位数)',
        example: 'ROUND(([语文]+[数学])/2, 2)',
        insertSnippet: 'ROUND(, 2)',
      },
      {
        name: 'SIN',
        description: '正弦，参数为弧度。',
        usage: 'SIN(弧度)',
        example: 'SIN(RADIANS([角度]))',
        insertSnippet: 'SIN()',
      },
      {
        name: 'SMALL',
        description: '返回参数中第 k 小的数；最后一个参数为 k（从 1 开始）。',
        usage: 'SMALL(数值1, 数值2, …, k)',
        example: 'SMALL([语文], [数学], [英语], 1)',
        insertSnippet: 'SMALL(, , 1)',
      },
      {
        name: 'SQRT',
        description: '平方根（负数返回 0）。',
        usage: 'SQRT(表达式)',
        example: 'SQRT([面积])',
        insertSnippet: 'SQRT()',
      },
      {
        name: 'SUM',
        description: '返回所有参数之和。',
        usage: 'SUM(数值1, …)',
        example: 'SUM([考勤扣款], [业绩提成], [加班补贴])',
        insertSnippet: 'SUM(, )',
      },
      {
        name: 'SUMIF',
        description: '若第一个参数满足条件，则返回第三个参数求值结果，否则 0。',
        usage: 'SUMIF(条件字段, "条件", 求和表达式)',
        example: 'SUMIF([类型], "销售", [金额])',
        insertSnippet: 'SUMIF(, "", )',
      },
      {
        name: 'ABS',
        description: '返回数值的绝对值。',
        usage: 'ABS(表达式)',
        example: 'ABS([金额])',
        insertSnippet: 'ABS()',
      },
      {
        name: 'CEIL',
        description: '向上取整为不小于该数的最小整数（与 CEILING(数值) 单参等价）。',
        usage: 'CEIL(表达式)',
        example: 'CEIL([件数])',
        insertSnippet: 'CEIL()',
      },
    ],
  },
  {
    id: 'text',
    title: '文本函数',
    items: [
      {
        name: 'ARRAYGET',
        description:
          '从 SPLIT 生成的 JSON 数组（或逗号分隔文本）中按序号取第 n 个值；序号从 1 起。',
        usage: 'ARRAYGET(SPLIT(文本, 分隔符), 序号)',
        example: 'ARRAYGET(SPLIT([标签], ","), 2)',
        insertSnippet: 'ARRAYGET(, 1)',
      },
      {
        name: 'CONCATENATE',
        description: '将多个文本合并为一个字符串（与 CONCAT 等价）。',
        usage: 'CONCATENATE(片段1, 片段2, …)',
        example: 'CONCATENATE([姓], [名])',
        insertSnippet: "CONCATENATE(, '')",
      },
      {
        name: 'LEFT',
        description: '从左侧起返回指定个数的字符；不足则返回全文。',
        usage: 'LEFT(文本, 个数)',
        example: 'LEFT([编码], 6)',
        insertSnippet: 'LEFT(, )',
      },
      {
        name: 'RIGHT',
        description: '从右侧起返回指定个数的字符。',
        usage: 'RIGHT(文本, 个数)',
        example: 'RIGHT([单号], 4)',
        insertSnippet: 'RIGHT(, )',
      },
      {
        name: 'LEN',
        description: '返回字符个数（支持 Unicode 码位计数）。',
        usage: 'LEN(文本)',
        example: 'LEN([备注])',
        insertSnippet: 'LEN()',
      },
      {
        name: 'LOWER',
        description: '将字母转为小写。',
        usage: 'LOWER(文本)',
        example: 'LOWER([邮箱])',
        insertSnippet: 'LOWER()',
      },
      {
        name: 'UPPER',
        description: '将字母转为大写。',
        usage: 'UPPER(文本)',
        example: 'UPPER([代码])',
        insertSnippet: 'UPPER()',
      },
      {
        name: 'MID',
        description: '从指定位置起截取指定长度；起始位置从 1 计（与 SUBSTRING 一致）。',
        usage: 'MID(文本, 起始, 长度)',
        example: 'MID([身份证], 7, 8)',
        insertSnippet: 'MID(, 1, )',
      },
      {
        name: 'PINYINHEADCHAR',
        description: '汉字首字母大写（内置常用字表，未收录字跳过）；拉丁字母取大写。',
        usage: 'PINYINHEADCHAR(文本)',
        example: 'PINYINHEADCHAR([姓名])',
        insertSnippet: 'PINYINHEADCHAR()',
      },
      {
        name: 'REPLACE',
        description: '从第 start 个字符起（1 起计），将连续 num 个字符替换为新文本。',
        usage: 'REPLACE(文本, start, num, 新文本)',
        example: "REPLACE([电话], 4, 4, '****')",
        insertSnippet: 'REPLACE(, 1, 1, "")',
      },
      {
        name: 'REPT',
        description: '将文本重复 n 次（上限 2000 次）。',
        usage: 'REPT(文本, 次数)',
        example: "REPT('*', 5)",
        insertSnippet: 'REPT(, 3)',
      },
      {
        name: 'RMBFORMAT',
        description: '将数字格式化为人民币货币样式（¥，两位小数）。',
        usage: 'RMBFORMAT(数值)',
        example: 'RMBFORMAT([金额])',
        insertSnippet: 'RMBFORMAT()',
      },
      {
        name: 'SEARCH',
        description:
          '不区分大小写查找子串，返回起始位置（从 1 起）；未找到返回 0。可选第 3 参为起始位置。',
        usage: 'SEARCH(查找, 被查找文本, [起始位置])',
        example: 'SEARCH("市", [地址])',
        insertSnippet: 'SEARCH("", )',
      },
      {
        name: 'SPLIT',
        description: '按分隔符拆分为 JSON 数组字符串，供 ARRAYGET 使用。',
        usage: 'SPLIT(文本, 分隔符)',
        example: 'SPLIT([标签], ",")',
        insertSnippet: 'SPLIT(, ",")',
      },
      {
        name: 'TEXT',
        description: '格式化为文本；单参为原样字符串；双参支持简单格式如 0.00、0、%。',
        usage: "TEXT(值) 或 TEXT(值, '0.00')",
        example: "TEXT([金额], '0.00')",
        insertSnippet: "TEXT(, '0.00')",
      },
      {
        name: 'TRIM',
        description: '去除首尾空白，保留中间空格。',
        usage: 'TRIM(文本)',
        example: 'TRIM([备注])',
        insertSnippet: 'TRIM()',
      },
      {
        name: 'UUID',
        description: '生成唯一 UUID 字符串。',
        usage: 'UUID()',
        example: 'UUID()',
        insertSnippet: 'UUID()',
      },
      {
        name: 'VALUE',
        description: '将文本转为数字（去除千分位逗号）；无法解析为 0。',
        usage: 'VALUE(文本)',
        example: 'VALUE([数量文本])',
        insertSnippet: 'VALUE()',
      },
      {
        name: 'CONCAT',
        description: '将多个字符串或字段拼接成一个字符串。',
        usage: 'CONCAT(片段1, 片段2, …)',
        example: "CONCAT([姓名], '-', [班级])",
        insertSnippet: "CONCAT(, '')",
      },
      {
        name: 'LENGTH',
        description: '与 LEN 相同，返回字符个数。',
        usage: 'LENGTH(表达式)',
        example: 'LENGTH([备注])',
        insertSnippet: 'LENGTH()',
      },
      {
        name: 'SUBSTRING',
        description: '截取子串；起始位置从 1 计。',
        usage: 'SUBSTRING(文本, 起始, 长度)',
        example: 'SUBSTRING([身份证], 1, 6)',
        insertSnippet: 'SUBSTRING(, 1, )',
      },
    ],
  },
  {
    id: 'date',
    title: '日期函数',
    items: [
      {
        name: 'CASCADEDATEINTERVAL',
        description: '日期区间起止相隔天数；双参为起、止日期，单参可为 JSON（含 start/end 等键）。',
        usage: 'CASCADEDATEINTERVAL(开始, 结束)',
        example: 'CASCADEDATEINTERVAL([开始],[结束])',
        insertSnippet: 'CASCADEDATEINTERVAL(, )',
      },
      {
        name: 'CASCADEDATEINTERVALV2',
        description: '与 CASCADEDATEINTERVAL 相同：两日期间绝对日历天数。',
        usage: 'CASCADEDATEINTERVALV2(开始, 结束)',
        example: 'CASCADEDATEINTERVALV2([开始],[结束])',
        insertSnippet: 'CASCADEDATEINTERVALV2(, )',
      },
      {
        name: 'DATE',
        description: '将时间戳或日期字符串规范为 Y-m-d 日期字符串。',
        usage: 'DATE(时间戳或日期)',
        example: 'DATE([创建时间])',
        insertSnippet: 'DATE()',
      },
      {
        name: 'DATEDIF',
        description:
          '两个日期相差几天、满几个月、满几年。单位 "D" 天、"M" 月、"Y" 年；结束早于开始得负数，有一项没填就留空。',
        usage: 'DATEDIF(开始, 结束, "单位")',
        example: 'DATEDIF([入职日期],[离职日期],"M")',
        insertSnippet: 'DATEDIF(, , "M")',
      },
      {
        name: 'DATEDELTA',
        description: '在指定日期上加减整数天，返回 Y-m-d H:i:s。',
        usage: 'DATEDELTA(日期, 天数)',
        example: 'DATEDELTA([订单日期], 7)',
        insertSnippet: 'DATEDELTA(, 0)',
      },
      {
        name: 'DAY',
        description: '返回某日期的「日」（1-31）。',
        usage: 'DAY(日期)',
        example: 'DAY([订单日期])',
        insertSnippet: 'DAY()',
      },
      {
        name: 'DAYBEGIN',
        description: '当天 00:00:00 的 Unix 时间戳（秒）。',
        usage: 'DAYBEGIN(日期)',
        example: 'DAYBEGIN([打卡时间])',
        insertSnippet: 'DAYBEGIN()',
      },
      {
        name: 'DAYEND',
        description: '当天 23:59:59 的 Unix 时间戳（秒）。',
        usage: 'DAYEND(日期)',
        example: 'DAYEND([打卡时间])',
        insertSnippet: 'DAYEND()',
      },
      {
        name: 'DAYS',
        description: '两日期间日历天数差（与 Excel DAYS 一致：第一参数减第二参数）。',
        usage: 'DAYS(结束日, 开始日)',
        example: 'DAYS([结束],[开始])',
        insertSnippet: 'DAYS(, )',
      },
      {
        name: 'DAYS360',
        description: '按 30/360（US NASD）规则计算两日期间相差天数。',
        usage: 'DAYS360(日期1, 日期2)',
        example: 'DAYS360([到期],[起息])',
        insertSnippet: 'DAYS360(, )',
      },
      {
        name: 'EDATE',
        description:
          '往后推几个月，负数往前推；目标月没有这一天就取当月最后一天。按年推写成 12*年数。日期或月数没填就留空。',
        usage: 'EDATE(日期, 月数)',
        example: 'EDATE([开始日期],[有效月数])',
        insertSnippet: 'EDATE(, )',
      },
      {
        name: 'HOUR',
        description: '返回某日期的时（0-23）。',
        usage: 'HOUR(日期时间)',
        example: 'HOUR([打卡时间])',
        insertSnippet: 'HOUR()',
      },
      {
        name: 'ISOWEEKNUM',
        description: '指定日期在当年的 ISO 周序号。',
        usage: 'ISOWEEKNUM(日期)',
        example: 'ISOWEEKNUM([订单日期])',
        insertSnippet: 'ISOWEEKNUM()',
      },
      {
        name: 'MINUTE',
        description: '返回某日期的分（0-59）。',
        usage: 'MINUTE(日期时间)',
        example: 'MINUTE([打卡时间])',
        insertSnippet: 'MINUTE()',
      },
      {
        name: 'MONTH',
        description: '取日期中的月份（1-12）。',
        usage: 'MONTH(日期表达式)',
        example: 'MONTH([订单日期])',
        insertSnippet: 'MONTH()',
      },
      {
        name: 'NETWORKDAYS',
        description:
          '两日期间工作日天数（默认排除周六日）；第三参数为假期列表（逗号分隔或 JSON 数组）。',
        usage: 'NETWORKDAYS(开始, 结束, 假期可选)',
        example: "NETWORKDAYS([开始],[结束],'2025-01-01,2025-01-02')",
        insertSnippet: 'NETWORKDAYS(, )',
      },
      {
        name: 'NOW',
        description: '当前日期时间字符串 Y-m-d H:i:s（与 TODAY、SYSTIME 一致）。',
        usage: 'NOW()',
        example: 'NOW()',
        insertSnippet: 'NOW()',
      },
      {
        name: 'SECOND',
        description: '返回某日期的秒（0-59）。',
        usage: 'SECOND(日期时间)',
        example: 'SECOND([打卡时间])',
        insertSnippet: 'SECOND()',
      },
      {
        name: 'SYSTIME',
        description: '当前服务器时间字符串，与 NOW 相同格式。',
        usage: 'SYSTIME()',
        example: 'SYSTIME()',
        insertSnippet: 'SYSTIME()',
      },
      {
        name: 'TIME',
        description: '由时、分、秒得到占一天的十进制小数（0-1）。',
        usage: 'TIME(时, 分, 秒)',
        example: 'TIME(12, 0, 0)',
        insertSnippet: 'TIME(0, 0, 0)',
      },
      {
        name: 'TIMESTAMP',
        description: '将日期时间转为 Unix 时间戳（秒），便于写入日期组件。',
        usage: 'TIMESTAMP(日期)',
        example: 'TIMESTAMP([创建时间])',
        insertSnippet: 'TIMESTAMP()',
      },
      {
        name: 'TODAY',
        description: '与 NOW 相同，返回当前 Y-m-d H:i:s。',
        usage: 'TODAY()',
        example: 'TODAY()',
        insertSnippet: 'TODAY()',
      },
      {
        name: 'WEEKNUM',
        description: '简化周序号：含 1 月 1 日的那一周为第 1 周，周日起算。',
        usage: 'WEEKNUM(日期)',
        example: 'WEEKNUM([订单日期])',
        insertSnippet: 'WEEKNUM()',
      },
      {
        name: 'WORKDAY',
        description: '从起始日算起第 N 个工作日后的日期时间；第三参数为假期列表（可选）。',
        usage: 'WORKDAY(起始日, 工作日数, 假期可选)',
        example: 'WORKDAY([开始], 5)',
        insertSnippet: 'WORKDAY(, 1)',
      },
      {
        name: 'YEAR',
        label: '取年份',
        description: '取日期中的年份。',
        usage: 'YEAR(日期表达式)',
        example: 'YEAR([出生日期])',
        template: 'YEAR()',
        insertSnippet: 'YEAR()',
      },
      {
        name: 'YEARBEGIN',
        description: '该日期所在年的第一天 Y-m-d。',
        usage: 'YEARBEGIN(日期)',
        example: 'YEARBEGIN([订单日期])',
        insertSnippet: 'YEARBEGIN()',
      },
      {
        name: 'YEAREND',
        description: '该日期所在年的最后一天 Y-m-d。',
        usage: 'YEAREND(日期)',
        example: 'YEAREND([订单日期])',
        insertSnippet: 'YEAREND()',
      },
      {
        name: 'DATE_FORMAT',
        description: '按格式输出日期字符串（支持 %Y/%m/%d 等占位符）。',
        usage: "DATE_FORMAT(日期表达式, '%Y-%m-%d')",
        example: "DATE_FORMAT([创建时间], '%Y-%m-%d')",
        insertSnippet: "DATE_FORMAT(, '%Y-%m-%d')",
      },
    ],
  },
  {
    id: 'logic',
    title: '逻辑函数',
    items: [
      {
        name: 'EQ',
        description: '判断两值是否相等（与 = 比较语义一致的宽松相等）。',
        usage: 'EQ(表达式1, 表达式2)',
        example: "EQ([状态], '完成')",
        insertSnippet: 'EQ(, )',
      },
      {
        name: 'NE',
        description: '判断两值是否不相等。',
        usage: 'NE(表达式1, 表达式2)',
        example: "NE([类型], '')",
        insertSnippet: 'NE(, )',
      },
      {
        name: 'GE',
        description: '大于等于：第一参数 ≥ 第二参数为真。',
        usage: 'GE(表达式1, 表达式2)',
        example: 'GE([分数], 60)',
        insertSnippet: 'GE(, )',
      },
      {
        name: 'GT',
        description: '大于：第一参数 > 第二参数为真。',
        usage: 'GT(表达式1, 表达式2)',
        example: 'GT([数量], 0)',
        insertSnippet: 'GT(, )',
      },
      {
        name: 'LT',
        description: '小于：第一参数 < 第二参数为真。',
        usage: 'LT(表达式1, 表达式2)',
        example: 'LT([库存], 10)',
        insertSnippet: 'LT(, )',
      },
      {
        name: 'ISEMPTY',
        description: '判断值是否为空：null、空串（含纯空白）、空数组等。',
        usage: 'ISEMPTY(表达式)',
        example: 'ISEMPTY([备注])',
        insertSnippet: 'ISEMPTY()',
      },
      {
        name: 'ISNULL',
        description: '判断是否为 null（PHP 侧无 undefined；空字符串不算 null）。',
        usage: 'ISNULL(表达式)',
        example: 'ISNULL([可选字段])',
        insertSnippet: 'ISNULL()',
      },
      {
        name: 'HASEMPTYTEXT',
        description: '判断数组或 JSON 数组字符串中是否含空字符串元素。',
        usage: 'HASEMPTYTEXT(数组或JSON数组)',
        example: 'HASEMPTYTEXT(\'["a","", "c"]\')',
        insertSnippet: 'HASEMPTYTEXT()',
      },
      {
        name: 'TIMECOMPARE',
        description: '比较两个日期时间，第一参数晚于第二参数为真。',
        usage: 'TIMECOMPARE(时间1, 时间2)',
        example: 'TIMECOMPARE([结束],[开始])',
        insertSnippet: 'TIMECOMPARE(, )',
      },
      {
        name: 'NUMBERCOMPARE',
        description: '按数值比较，第一参数大于第二参数为真。',
        usage: 'NUMBERCOMPARE(数1, 数2)',
        example: 'NUMBERCOMPARE([实付],[应付])',
        insertSnippet: 'NUMBERCOMPARE(, )',
      },
      {
        name: 'AND',
        description: '所有条件均为真时返回真，否则假；参数个数不限。',
        usage: 'AND(条件1, 条件2, …)',
        example: "AND([分数]>=60, [出勤]='全勤')",
        insertSnippet: 'AND(, )',
      },
      {
        name: 'FALSE',
        description: '返回逻辑假。',
        usage: 'FALSE()',
        example: 'FALSE()',
        insertSnippet: 'FALSE()',
      },
      {
        name: 'IF',
        description: '条件为真返回第二参数，否则第三参数。',
        usage: 'IF(条件, 真值, 假值)',
        example: "IF([分数]>=60, '及格', '不及格')",
        insertSnippet: 'IF(, , )',
      },
      {
        name: 'IFS',
        description: '按顺序判断多组「条件, 值」对，返回第一个条件为真时对应的值；参数须成对出现。',
        usage: 'IFS(条件1, 值1, 条件2, 值2, …)',
        example: "IFS([分数]>=90, '优', [分数]>=60, '及格', TRUE, '不及格')",
        insertSnippet: 'IFS(, , , )',
      },
      {
        name: 'NOT',
        description: '对条件取反。',
        usage: 'NOT(条件)',
        example: "NOT([状态]='关闭')",
        insertSnippet: 'NOT()',
      },
      {
        name: 'OR',
        description: '任一条件为真则返回真；参数个数不限。',
        usage: 'OR(条件1, 条件2, …)',
        example: "OR([类型]='A', [类型]='B')",
        insertSnippet: 'OR(, )',
      },
      {
        name: 'TRUE',
        description: '返回逻辑真。',
        usage: 'TRUE()',
        example: "IFS([金额]>0, '有', TRUE, '无')",
        insertSnippet: 'TRUE()',
      },
      {
        name: 'XOR',
        description: '异或：当参数中为「真」的个数为奇数时返回真（与 Excel 多参 XOR 语义一致）。',
        usage: 'XOR(条件1, 条件2, …)',
        example: 'XOR(TRUE(), FALSE())',
        insertSnippet: 'XOR(, )',
      },
    ],
  },
];

/**
 * jdy2-g6: 数据工厂后端（datafactory-service CleanFormulaEvaluator::SUPPORTED_FUNCTIONS）真能算的函数。
 * 数据工厂的函数面板只列这些；用了别的函数，保存时提示、发布拒绝，不再静默按 0 算。
 * 表单默认值公式在浏览器里算，仍用完整的 FORMULA_FUNCTION_CATALOG。改这里要同步后端清单。
 */
export const DATA_FACTORY_SERVER_FUNCTIONS: ReadonlySet<string> = new Set([
  'ABS',
  'AND',
  'AVERAGE',
  'CEIL',
  'CEILING',
  'CONCAT',
  'CONCATENATE',
  'COS',
  'COT',
  'COUNT',
  'COUNTIF',
  'DATE_FORMAT',
  'DAY',
  'FALSE',
  'FIXED',
  'FLOOR',
  'IF',
  'IFS',
  'INT',
  'ISEMPTY',
  'LARGE',
  'LEFT',
  'LEN',
  'LENGTH',
  'LOG',
  'LOWER',
  'MAX',
  'MID',
  'MIN',
  'MOD',
  'MONTH',
  'NOT',
  'NOW',
  'OR',
  'POWER',
  'PRODUCT',
  'RADIANS',
  'RAND',
  'RIGHT',
  'ROUND',
  'SIN',
  'SMALL',
  'SQRT',
  'SUBSTRING',
  'SUM',
  'SUMIF',
  'TODAY',
  'TRIM',
  'TRUE',
  'UPPER',
  'VALUE',
  'XOR',
  'YEAR',
]);

/** 数据工厂函数面板：只留后端算得了的 */
export const DATA_FACTORY_FUNCTION_CATALOG: FormulaFunctionCategory[] =
  FORMULA_FUNCTION_CATALOG.map((category) => ({
    ...category,
    items: category.items.filter((fn) => DATA_FACTORY_SERVER_FUNCTIONS.has(fn.name)),
  })).filter((category) => category.items.length > 0);

/** 公式里用到、但数据工厂后端算不了的函数名（大写、去重）；引号里的文字和 [字段] 不算 */
export function findUnsupportedDataFactoryFunctions(expression: string): string[] {
  const plain = String(expression ?? '')
    .replace(/\[[^\]]*\]/g, ' ')
    .replace(/"(?:[^"\\]|\\.)*"|'(?:[^'\\]|\\.)*'/g, ' ');
  const out: string[] = [];
  for (const match of plain.matchAll(
    /(?<![A-Za-z0-9_.\u4E00-\u9FFF])([A-Za-z_][A-Za-z0-9_.]*)\s*\(/g,
  )) {
    const name = String(match[1]).toUpperCase();
    if (!DATA_FACTORY_SERVER_FUNCTIONS.has(name) && !out.includes(name)) out.push(name);
  }
  return out;
}

/** 给用户看的提示；没有问题时返回空串 */
export function describeUnsupportedDataFactoryFunctions(expression: string): string {
  const plain = String(expression ?? '').replace(
    /\[[^\]]*\]|"(?:[^"\\]|\\.)*"|'(?:[^'\\]|\\.)*'/g,
    ' ',
  );
  if (plain.includes('&')) return '公式里不支持用 & 连接文字，请改用 CONCAT。';
  const names = findUnsupportedDataFactoryFunctions(expression);
  if (!names.length) return '';
  return `数据工厂暂不支持这些函数：${names.join('、')}，算出来会不对。请改用函数面板里列出的函数。`;
}

/**
 * 插入编辑器的模板字符串。
 * 优先级：template → insertSnippet → `NAME()`。
 */
export function getFormulaInsertTemplate(fn: FormulaFunctionDef): string {
  const t = (fn.template ?? fn.insertSnippet)?.trim();
  if (t) {
    return t;
  }

  return `${fn.name}()`;
}

/**
 * 插入片段后，光标在「纯文本公式」中的目标偏移（相对整段公式，非相对片段）。
 * 规则：有括号且括号内有占位时，落在第一个 `(` 之后；否则 `NAME()` 落在 `(` 与 `)` 之间。
 */
export function getCaretOffsetAfterInsert(insertAt: number, snippet: string): number {
  const template = snippet;
  let offset = insertAt + template.length;
  const leftParen = template.indexOf('(');
  const rightParen = template.lastIndexOf(')');
  if (leftParen !== -1 && rightParen > leftParen + 1) {
    offset = insertAt + leftParen + 1;
  } else if (template.endsWith('()')) {
    offset = insertAt + template.length - 1;
  }

  return offset;
}

/**
 * 函数列表第二行展示的短中文说明。
 * 优先使用 label；否则取 description 中到首个「。」为止的句子（无句号则全文）。
 */
export function getFormulaListSubtitle(fn: FormulaFunctionDef): string {
  if (fn.label?.trim()) {
    return fn.label.trim();
  }
  const d = fn.description.trim();
  const i = d.indexOf('。');

  return i >= 0 ? d.slice(0, i + 1) : d;
}

/**
 * 函数中英文搜索：匹配函数名、中文标题、说明、用法、示例、分类名及插入片段。
 */
export function matchesFormulaFunctionSearch(
  fn: FormulaFunctionDef,
  categoryTitle: string,
  rawQuery: string,
): boolean {
  const q = rawQuery.trim().toLowerCase();
  if (q === '') {
    return true;
  }
  const blob = [
    fn.name,
    fn.label,
    fn.description,
    fn.usage,
    fn.example,
    categoryTitle,
    fn.template,
    fn.insertSnippet,
  ]
    .filter((x): x is string => typeof x === 'string' && x.length > 0)
    .join('\n')
    .toLowerCase();

  return blob.includes(q);
}

/** 常用函数快捷插入（名称 -> 片段） */
export const FORMULA_COMMON_SNIPPETS: { label: string; snippet: string }[] = [
  { label: 'SUM', snippet: 'SUM(, )' },
  { label: 'AVERAGE', snippet: 'AVERAGE(, )' },
  { label: 'ROUND', snippet: 'ROUND(, 2)' },
  { label: 'IF', snippet: 'IF(, , )' },
  { label: 'EQ', snippet: 'EQ(, )' },
  { label: 'ISEMPTY', snippet: 'ISEMPTY()' },
  { label: 'IFS', snippet: 'IFS(, , , )' },
  { label: 'AND', snippet: 'AND(, )' },
  { label: 'OR', snippet: 'OR(, )' },
  { label: 'ABS', snippet: 'ABS()' },
  { label: 'CEILING', snippet: 'CEILING()' },
  { label: 'CEIL', snippet: 'CEIL()' },
  { label: 'FLOOR', snippet: 'FLOOR()' },
  { label: 'CONCAT', snippet: "CONCAT(, '')" },
  { label: 'LENGTH', snippet: 'LENGTH()' },
  { label: 'SUBSTRING', snippet: 'SUBSTRING(, 1, )' },
  { label: 'DATE_FORMAT', snippet: "DATE_FORMAT(, '%Y-%m-%d')" },
  { label: 'NETWORKDAYS', snippet: 'NETWORKDAYS(, )' },
  { label: 'WORKDAY', snippet: 'WORKDAY(, 1)' },
  { label: 'TIMESTAMP', snippet: 'TIMESTAMP()' },
  { label: 'YEAR', snippet: 'YEAR()' },
  { label: 'MONTH', snippet: 'MONTH()' },
  { label: 'DAY', snippet: 'DAY()' },
];
