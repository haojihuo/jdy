/**
 * 99z-zzzzzzz-e5-df-external.mjs —— 数据工厂选数据源：连接外部数据库、上传文件「基础版起可用」。
 * 免费版左侧两项标出来，右侧说明原因、新建按钮点不了；已经建好的照常能选。真正的拦截在 datafactory-service（f_df_external）。
 * 查不到（老后端、网络错误）按可用处理。改的是上游文件；重复跑结果不变，锚点对不上就记失败、不写文件。
 */
import fs from 'node:fs';

const NOTE = '<p v-if="externalLocked" class="file-import-entry__error">连接外部数据库、上传文件建数据集，企业基础版起可用。已经建好的可以继续使用。</p>';

export default function dfExternalPatches(ctx) {
  const { vueweb, path } = ctx;
  if (!vueweb) return;
  const dir = 'views/basic-settings/data-factory/components';
  const jobs = [
    [`${dir}/SourceTypeMenu.vue`, [
      ["defineProps<{\n  activeKey?: string;\n}>();", "defineProps<{\n  activeKey?: string;\n  /** 当前套餐不能新建外部数据源 */\n  externalLocked?: boolean;\n}>();"],
      ['        {{ item.label }}\n', "        {{ item.label }}\n        <small v-if=\"externalLocked && item.key !== 'cube'\" class=\"menu__lock\">基础版起可用</small>\n"],
      ['.menu__item:last-child {', '.menu__lock {\n  display: block;\n  margin-top: 2px;\n  font-size: 11px;\n  font-weight: 400;\n  color: var(--df-text-tertiary);\n}\n\n.menu__item:last-child {'],
    ]],
    [`${dir}/SourceSelectModal.vue`, [
      ["const cubeWizardVisible = ref(false);\n", "const cubeWizardVisible = ref(false);\n/** 当前套餐不能新建外部数据源（基础版起可用）；查不到按可用处理，服务端还会再拦 */\nconst externalLocked = ref(false);\n\nasync function loadExternalAccess(): Promise<void> {\n  try {\n    const { data } = await http.get('/api/v1/connections/access');\n    externalLocked.value = data?.data?.allowed === false;\n  } catch {\n    externalLocked.value = false;\n  }\n}\n"],
      ["    cubeWizardVisible.value = false;\n    void loadFileSources();", "    cubeWizardVisible.value = false;\n    void loadExternalAccess();\n    void loadFileSources();"],
      ['<SourceTypeMenu :active-key="sourceType" ', '<SourceTypeMenu :active-key="sourceType" :external-locked="externalLocked" '],
      ['<button type="button" class="btn btn--primary" @click="dbWizardVisible = true">', '<button type="button" class="btn btn--primary" :disabled="externalLocked" @click="dbWizardVisible = true">'],
      ['<button type="button" class="btn btn--primary" @click="drawerVisible = true">', '<button type="button" class="btn btn--primary" :disabled="externalLocked" @click="drawerVisible = true">'],
      ['              <p class="file-import-entry__desc">\n                选择已有数据库数据集', `              ${NOTE}\n              <p class="file-import-entry__desc">\n                选择已有数据库数据集`],
      ['              <p class="file-import-entry__desc">\n                导入后可在下方', `              ${NOTE}\n              <p class="file-import-entry__desc">\n                导入后可在下方`],
    ]],
  ];
  for (const [rel, pairs] of jobs) {
    const file = path.join(vueweb, 'src', rel);
    const before = fs.readFileSync(file, 'utf8');
    let s = before;
    let bad = false;
    for (const [from, to] of pairs) {
      if (s.includes(to)) continue;
      if (s.split(from).length !== 2) {
        console.error(`[e5-df-external] 锚点对不上：${rel}：${from.slice(0, 50)}`);
        process.exitCode = 1;
        bad = true;
        continue;
      }
      s = s.replace(from, () => to);
    }
    if (!bad && s !== before) fs.writeFileSync(file, s);
    console.log(`[e5-df-external] ${bad ? '没改' : s !== before ? '已改' : '已是新的'}：${rel}`);
  }
}
