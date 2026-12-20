 

/**
 * 日期处理工具
 * @param {Date|string} date - 将时间数组转成字符串
 * @param {format|string} format - 格式
 * 使用示例
 * console.log(formatDate(['2025', '09', '18'])); // '2025', '09', '18'
 */
function formatDate(date, format) {
  // 处理数组输入
  if (Array.isArray(date)) {
    const replacements = {
      'yyyy': date[0],
      'MM': date[1]?date[1].toString().padStart(2, '0'):'',
      'DD': date[2]?date[2].toString().padStart(2, '0'):'',
      'HH': date[3] || "00",
      'mm': date[4] || "00",
      'ss': date[5] || "00",
    };
    return format.replace(/yyyy|MM|DD|HH|mm|ss/g, match => replacements[match]);
  }

  // 处理日期对象输入
  if (!(date instanceof Date) || isNaN(date)) {
    date = new Date();
  }

  const padZero = num => num.toString().padStart(2, '0');

  const replacements = {
    'yyyy': date.getFullYear(),
    'MM': padZero(date.getMonth() + 1),
    'DD': padZero(date.getDate()),
    'HH': padZero(date.getHours()),
    'mm': padZero(date.getMinutes()),
    'ss': padZero(date.getSeconds())
  };

  return format.replace(/yyyy|MM|DD|HH|mm|ss/g, match => replacements[match]);
}
 


/**
 * 通用日期数组生成器
 * @param {Date|string|number} date - 支持Date对象/ISO字符串/时间戳
 * @param {string} format - 输出格式模板
 * @returns {Array} 根据格式返回的日期部分数组
 * // 示例用法
    console.log(formatArryDate(new Date(), 'yyyy-MM-dd')); // [2025, "09", "19"]
    console.log(formatArryDate('2025-12-25 15:30:00', 'HH:mm')); // ["15", "30"]
    console.log(formatArryDate(Date.now(), 'yyyy-MM')); // [2025, "09"]
 */
function formatArryDate(date, format = 'yyyy-MM-DD') {
  const d = new Date(
    typeof date === 'string' && date.includes('T') ? date :
    typeof date === 'string' && date.includes(' ') ? date.replace(' ', 'T') :
    typeof date === 'number' ? date :
    date instanceof Date ? date : new Date()
  );

  if (isNaN(d.getTime())) throw new Error('Invalid date input');

  const pad = n => n.toString().padStart(2, '0');
  const parts = {
    yyyy: d.getFullYear(),
    MM: pad(d.getMonth() + 1),
    DD: pad(d.getDate()),
    HH: pad(d.getHours()),
    mm: pad(d.getMinutes()),
    ss: pad(d.getSeconds())
  };

  // 根据格式提取对应部分
  const formatParts = format.match(/yyyy|MM|DD|HH|mm|ss/g) || [];
  return formatParts.map(part => parts[part]);
}


