/**
 * 系统关闭与删除（契约 product/60 §9）· 只和第二期自动加减有关：目标表所在的系统关了或删了，不再往上加减。
 * 正式没上第二期时不带这个文件。减少（作废、删单时退回）照常放行：不然别的系统里的旧单改不动也删不掉。
 */
export default function sysCloseCounter({ newcube, path, patch }) {
  if (!newcube) return;
  patch({
    file: path.join(newcube, 'services/forms-service/app/Jdy2Counter/CounterBook.php'),
    marker: 'jdy2-close: counter target',
    anchor: '            $field = $fields[(int) $f];\n            $ok = array_flip(',
    before: true,
    insert:
      "            if (($shut = \\App\\Support\\Jdy2\\SystemState::shut($conn, [(int) $fields[(int) $f]->system_id])) !== []) { // jdy2-close: counter target\n                throw new CounterRejected(CounterRejected::TARGET_INVALID, '自动加减要更新的表所在的系统'.(in_array('gone', $shut, true) ? '已删除' : '已关闭').'，暂时不能提交，请联系管理员恢复该系统或停用这条规则');\n            }\n",
  });
}
