/**
 * 99n-form-remind-repeat.mjs —— 企业「推送设置 → 表单日期提醒」的重复周期真正生效。
 *
 * 问题：这一类提醒不管选每天 / 每两周 / 每年，提交时都写成「不重复」，结束时间也没带上，实际只发一次。
 * 后台按周期排期在 server/crontab-patches（configs/jdy2_repeat.php）。
 *
 * 动了上游哪里（vueweb，src/views/message-service）：
 *   api/company-message-task.ts      提交带真实周期和结束时间；列表 / 复用读回结束时间
 *   shared/stop-ended-repeat-tasks.ts  表单日期提醒按结束时间判断是否已结束（原来按固定发送时间推算，最后几天会被提前停用）
 *   push-setting/push-message/detail-dialog.vue  表单日期提醒不再提示「按每周 / 每月调度」
 *   push-setting/push-message/add-dialog.vue     结束时间下面说明一条单据最多提前排 90 次
 */
export default function formRemindRepeat(ctx) {
  const { vueweb, path, patch, patchReplaceAll } = ctx;
  if (!vueweb) return;
  const msg = (p) => path.join(vueweb, 'src/views/message-service', p);

  const task = msg('api/company-message-task.ts');
  patch({
    file: task,
    marker: 'jdy2-repeat: real cycle',
    anchor: 'function resolveCrontabRepeatCycle(form: PushMessageForm): string {\n',
    insert: "  if (form.remindType === 'form_datetime') return form.repeatCycle; // jdy2-repeat: real cycle\n",
  });
  patch({
    file: task,
    marker: 'jdy2-repeat: end time',
    anchor: '  body.comparerate = form.businessTimeOffsetUnit;\n',
    insert:
      "  if (form.repeatCycle !== '不重复') body.repeatend = form.repeatEndDate; // jdy2-repeat: end time\n",
  });
  patch({
    file: task,
    marker: 'jdy2-repeat: list end time',
    anchor: '    ...repeatFields,\n',
    insert:
      '    // jdy2-repeat: list end time\n' +
      "    ...(remindType === 'form_datetime' && displayRepeat !== '不重复'\n" +
      "      ? { repeatEndDate: dto.repeatend || '', repeatEndWeek: '', repeatEndMonth: '' }\n" +
      '      : {}),\n',
  });
  patch({
    file: task,
    marker: 'jdy2-repeat: reuse end time',
    anchor: "  if (params.crontabRepeat === '每天' || params.crontabRepeat === '每两周') {\n",
    before: true,
    insert:
      '  // jdy2-repeat: reuse end time\n' +
      "  if (params.remindType === 'form_datetime') {\n" +
      "    return params.crontabRepeat === '不重复' ? '' : params.dtoRepeatEnd;\n" +
      '  }\n',
  });

  const ended = msg('shared/stop-ended-repeat-tasks.ts');
  patch({
    file: ended,
    marker: 'jdy2-repeat: import',
    anchor: "import { isTaskSendScheduleExpired } from './repeat-schedule';\n",
    insert: "import { isSendTimeInPast } from './send-time'; // jdy2-repeat: import\n",
  });
  patch({
    file: ended,
    marker: 'jdy2-repeat: remind type',
    anchor: '  taskStatus?: string;\n',
    insert: '  remindType?: string; // jdy2-repeat: remind type\n',
  });
  patch({
    file: ended,
    marker: 'jdy2-repeat: form date ends by end time',
    anchor: "  if (!isRepeatCycleActive(row.repeatCycle || '')) return false;\n",
    insert:
      '  // jdy2-repeat: form date ends by end time —— 发送时刻跟着单据日期走，不能按固定发送时间推算\n' +
      "  if (row.remindType === 'form_datetime') {\n" +
      "    return Boolean(row.repeatEndDate) && isSendTimeInPast(row.repeatEndDate);\n" +
      '  }\n',
  });

  patchReplaceAll({
    file: msg('push-setting/push-message/detail-dialog.vue'),
    marker: 'jdy2-repeat: no mapping hint',
    search: "  task.value ? describeCrontabRepeatMapping(task.value.repeatCycle) : '',\n",
    replacement:
      '  // jdy2-repeat: no mapping hint —— 表单日期提醒已按真实周期调度\n' +
      "  task.value && task.value.remindType !== 'form_datetime'\n" +
      '    ? describeCrontabRepeatMapping(task.value.repeatCycle)\n' +
      "    : '',\n",
    expect: 1,
  });
  patch({
    file: msg('push-setting/push-message/add-dialog.vue'),
    marker: 'jdy2-repeat: max hint',
    anchor:
      '                        placeholder="结束日期时间"\n' +
      '                        class="message-push-control-sm"\n' +
      '                      />\n',
    insert:
      '                      <!-- jdy2-repeat: max hint -->\n' +
      '                      <span class="message-push-business-schedule-card__timing-text">\n' +
      '                        每条单据最多提前安排 90 次提醒\n' +
      '                      </span>\n',
  });
}
