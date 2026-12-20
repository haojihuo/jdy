/**
 * 99z-walk-fe.mjs —— 走查问题的电脑端补丁（product/fix-handoff/OB-走查问题.md）。
 *
 *   src/service/api/approval-runtime.ts                 3 处：记住审批单据上带的栏目名（网关 Jdy2ApprovalColumnNames 补的 column_name）
 *   src/views/approval-app/utils/form-display.ts        3 处：标题先用记住的栏目名，没有才去问搭建接口；问不到显示「审批单 + 编号」
 *   src/views/approval-app/{todo,done,cc,initiated}/index.vue、todo-detail/index.vue、components/readonly-detail.vue
 *                                                       兜底标题不再用表单内部编号
 *   src/views/basic-settings/approval-flow/index.vue    3 处：保存、发布时间按东八区显示（原来少 8 小时）
 *   src/views/cube/system-manage/pages/data-manage/table.vue  1 处：工具栏放不下就换行，搜索框不再压住按钮
 *
 * 依赖 70-frontend（approval-runtime.ts 分批）。和 99f-fd8-f1-forms、99v/99w/99x 有没有都能打；可重复执行。
 */
import path from 'node:path';

export default function ({ vueweb, patch, patchReplaceAll }) {
  if (!vueweb) return;
  const src = (p) => path.join(vueweb, 'src', p);

  const api = src('service/api/approval-runtime.ts');
  patch({
    file: api,
    marker: 'jdy2-walk: column names import',
    anchor: "import { getAuthorization } from '../request/shared';\n",
    insert: "import { rememberColumnNames } from '@/jdy2/approval/column-names'; // jdy2-walk: column names import\n",
  });
  patch({
    file: api,
    marker: 'jdy2-walk: remember task names',
    anchor: '  if (pages.length === 1) return pages[0].data?.items ?? [];\n',
    before: true,
    insert: '  pages.forEach((res) => rememberColumnNames(res.data?.items ?? [])); // jdy2-walk: remember task names\n',
  });
  patchReplaceAll({
    file: api,
    marker: 'jdy2-walk: remember instance names',
    search: "      status: input?.status ?? 'all',\n    },\n    headers: headers(),\n  });\n\n  return res.data?.items ?? [];",
    replacement:
      "      status: input?.status ?? 'all',\n    },\n    headers: headers(),\n  });\n\n  return rememberColumnNames(res.data?.items ?? []); // jdy2-walk: remember instance names",
    expect: 1,
  });
  patchReplaceAll({
    file: api,
    marker: 'jdy2-walk: remember detail name',
    search: 'task_id: taskId } : { system_id: sid },\n    headers: headers(),\n  });\n  return res.data;',
    replacement:
      'task_id: taskId } : { system_id: sid },\n    headers: headers(),\n  });\n  return rememberColumnNames(res.data); // jdy2-walk: remember detail name',
    expect: 1,
  });

  const display = src('views/approval-app/utils/form-display.ts');
  patch({
    file: display,
    marker: 'jdy2-walk: known names import',
    anchor: "import { fetchSystemColumnList } from '@/service/api/system-column';\n",
    insert: "import { knownColumnName } from '@/jdy2/approval/column-names'; // jdy2-walk: known names import\n",
  });
  patchReplaceAll({
    file: display,
    marker: 'jdy2-walk: ask only missing',
    search: '    ...new Set(pairs.map((p) => Number(p.systemId)).filter((id) => Number.isFinite(id) && id > 0)),',
    replacement:
      '    // jdy2-walk: ask only missing —— 单据自己带了名字的不再去问搭建接口（没权限的人会 403）\n    ...new Set(pairs.filter((p) => !knownColumnName(p.systemId, p.columnId)).map((p) => Number(p.systemId)).filter((id) => Number.isFinite(id) && id > 0)),',
    expect: 1,
  });
  patchReplaceAll({
    file: display,
    marker: 'jdy2-walk: known name first',
    search: '      const name = columnNameBySystem.get(systemId)?.get(columnId);',
    replacement: '      const name = knownColumnName(systemId, columnId) || columnNameBySystem.get(systemId)?.get(columnId); // jdy2-walk: known name first',
    expect: 1,
  });

  for (const [page, id] of [['todo', 't.instance_id'], ['done', 't.instance_id'], ['cc', 't.instance_id'], ['initiated', 'it.id']]) {
    const row = id.split('.')[0];
    patchReplaceAll({
      file: src(`views/approval-app/${page}/index.vue`),
      marker: `fallbackTitle: \`审批单 #\${${id}}\``,
      search: `fallbackTitle: ${row}.form_instance_id || \`审批 #\${${id}}\``,
      replacement: `fallbackTitle: \`审批单 #\${${id}}\``,
      expect: 2,
    });
  }
  for (const f of ['todo-detail/index.vue', 'components/readonly-detail.vue']) {
    patchReplaceAll({
      file: src(`views/approval-app/${f}`),
      marker: 'fallbackTitle: `审批单 #${',
      search: 'fallbackTitle:\n      instance.value?.form_instance_id || `审批 #${instance.value?.id || instanceId.value}`,',
      replacement: 'fallbackTitle: `审批单 #${instance.value?.id || instanceId.value}`,',
      expect: 1,
    });
  }

  const flow = src('views/basic-settings/approval-flow/index.vue');
  patch({
    file: flow,
    marker: 'jdy2-walk: flow time import',
    anchor: "import { fetchSystemAppList } from '@/service/api/system-app';\n",
    insert: "import { formatApprovalDateTime } from '@/views/approval-app/utils/datetime'; // jdy2-walk: flow time import\n",
  });
  patchReplaceAll({
    file: flow,
    marker: 'jdy2-walk: flow saved at',
    search: "value: dash(v?.updated_at) },",
    replacement: "value: v?.updated_at ? formatApprovalDateTime(v.updated_at) : '—' }, // jdy2-walk: flow saved at",
    expect: 1,
  });
  patchReplaceAll({
    file: flow,
    marker: 'jdy2-walk: flow published at',
    search: "value: dash(v?.published_at) },",
    replacement: "value: v?.published_at ? formatApprovalDateTime(v.published_at) : '—' }, // jdy2-walk: flow published at",
    expect: 1,
  });

  patch({
    file: src('views/cube/system-manage/pages/data-manage/table.vue'),
    marker: 'jdy2-walk: toolbar wraps',
    anchor: '@media (max-width: 720px) {\n  .dynamic-table-toolbar {\n',
    before: true,
    insert:
      '/* jdy2-walk: toolbar wraps —— 1280 宽时一行放不下就换行，搜索框不再压住「批量 AI」「高级搜索」 */\n' +
      '.dynamic-table-toolbar {\n  flex-wrap: wrap;\n  row-gap: 8px;\n  overflow: visible;\n}\n\n' +
      '.dynamic-table-toolbar__left {\n  flex: 0 1 auto;\n  flex-wrap: wrap;\n  row-gap: 8px;\n}\n\n' +
      '.dynamic-table-toolbar__right {\n  flex: 0 0 auto;\n  margin-left: auto;\n}\n\n' +
      '.dynamic-table-toolbar__search {\n  flex: 0 0 200px;\n}\n\n',
  });
}
