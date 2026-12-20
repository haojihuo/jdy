/**
 * 99z-zz-cube-ai-late.mjs —— AI 鼠标搭建里必须最后打的标记（合流时加，product/37）。幂等。
 *
 * 动了上游哪里：vueweb/src/views/basic-settings/approval-flow-designer/index.vue  「新建版本」按钮 +1 处 data-ai-human
 * 放在最后：99z-walk-rt3.mjs 拿这个按钮的整行当锚点，99x 先加标记它就匹配不到。
 */
export default function cubeAiLatePatches(ctx) {
  const { vueweb, path, patch } = ctx;
  if (!vueweb) return;
  patch({
    file: path.join(vueweb, 'src/views/basic-settings/approval-flow-designer/index.vue'),
    marker: 'data-ai-human="approval.new-version"',
    anchor: '          <ElButton type="primary" :disabled="loading" @click="guardedAddVersion"',
    insert: ' data-ai-human="approval.new-version"',
  });
}
