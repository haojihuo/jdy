// 系统模板已迁移到后端，本地模板仅保留为历史备份。
import type { AiFormDsl } from './types';

export interface AiFormTemplate {
  templateCode: string;
  templateName: string;
  keywords: string[];
  dsl: AiFormDsl;
}

export const aiFormTemplates: AiFormTemplate[] = [
  {
    templateCode: 'security_hidden_danger',
    templateName: '隐患上报单',
    keywords: ['隐患', '隐患上报', '安全隐患', '隐患整改', '隐患上报单'],
    dsl: {
      formName: '隐患上报单',
      layout: 'double',
      fields: [
        { label: '隐患标题', component: 'input_text', required: true },
        {
          label: '隐患等级',
          component: 'select',
          required: true,
          options: ['一般隐患', '较大隐患', '重大隐患'],
        },
        {
          label: '隐患类型',
          component: 'select',
          required: true,
          options: ['消防安全', '用电安全', '设备设施', '高处作业', '环境安全'],
        },
        { label: '发现时间', component: 'date_time', required: true },
        { label: '发现人', component: 'member_picker', required: true },
        { label: '所属部门', component: 'department_picker', required: true },
        { label: '隐患位置', component: 'input_text', required: true },
        { label: '隐患描述', component: 'textarea', required: true },
        { label: '现场照片', component: 'image_upload', required: false },
        { label: '整改负责人', component: 'member_picker', required: true },
        { label: '整改期限', component: 'date_time', required: true },
        { label: '附件', component: 'attachment', required: false },
      ],
    },
  },
  {
    templateCode: 'security_inspection',
    templateName: '安全巡检表',
    keywords: ['安全巡检', '巡检', '安全检查', '巡查', '安全巡检表'],
    dsl: {
      formName: '安全巡检表',
      layout: 'double',
      fields: [
        { label: '巡检编号', component: 'serial_number', required: true },
        {
          label: '巡检区域',
          component: 'select',
          required: true,
          options: ['生产车间', '仓库', '办公区', '配电室', '施工现场'],
        },
        { label: '巡检人员', component: 'member_picker', required: true },
        { label: '巡检时间', component: 'date_time', required: true },
        {
          label: '巡检结果',
          component: 'select',
          required: true,
          options: ['正常', '异常', '需整改'],
        },
        {
          label: '是否发现异常',
          component: 'radio',
          required: true,
          options: ['是', '否'],
        },
        { label: '异常描述', component: 'textarea', required: false },
        { label: '现场照片', component: 'image_upload', required: false },
      ],
    },
  },
  {
    templateCode: 'dangerous_work_permit',
    templateName: '危险作业申请单',
    keywords: ['危险作业', '作业申请', '高危作业', '动火作业', '危险作业申请单'],
    dsl: {
      formName: '危险作业申请单',
      layout: 'double',
      fields: [
        { label: '作业名称', component: 'input_text', required: true },
        {
          label: '作业类型',
          component: 'select',
          required: true,
          options: ['动火作业', '高处作业', '受限空间作业', '临时用电作业'],
        },
        { label: '作业区域', component: 'input_text', required: true },
        { label: '作业时间', component: 'date_range', required: true },
        { label: '作业负责人', component: 'member_picker', required: true },
        { label: '作业人数', component: 'number', required: true },
        {
          label: '风险等级',
          component: 'select',
          required: true,
          options: ['低风险', '中风险', '高风险'],
        },
        { label: '安全措施', component: 'textarea', required: true },
        { label: '监护人', component: 'member_picker', required: true },
        { label: '作业附件', component: 'attachment', required: false },
      ],
    },
  },
];
