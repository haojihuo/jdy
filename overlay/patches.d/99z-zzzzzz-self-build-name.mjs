/**
 * 分文件补丁 · CUBE 系统设置：从空白自己建系统的入口改名「自主搭建系统」，加一行小字说明（2026-12-24）
 *   vueweb/src/views/basic-settings/cube-system/system-config/list.vue    按钮文字 + 说明
 *   vueweb/src/views/basic-settings/cube-system/system-config/dialog.vue  弹窗标题
 * 只改文字，不改权限和建系统的逻辑。跑几遍结果一样。
 */
const OPS = [
  [
    'list.vue',
    `              <Plus />
            </ElIcon>
            新建系统
          </ElButton>
        </div>
      </div>
`,
    `              <Plus />
            </ElIcon>
            自主搭建系统
          </ElButton>
        </div>
      </div>
      <p class="m-0 mt-6px text-right text-12px text-[var(--el-text-color-secondary)]">
        自主搭建系统：从空白开始，自己添加表单、流程和报表
      </p>
`
  ],
  ['dialog.vue', "formMode.value === 'create' ? '新建系统' : '修改系统'", "formMode.value === 'create' ? '自主搭建系统' : '修改系统'"]
];

export default function selfBuildName({ vueweb, path, patchReplaceAll }) {
  if (!vueweb) return;
  for (const [file, search, replacement] of OPS) {
    patchReplaceAll({ file: path.join(vueweb, 'src/views/basic-settings/cube-system/system-config', file), marker: replacement, search, replacement, expect: 1 });
  }
}
