import { ElMessage, ElMessageBox } from 'element-plus';
import type { SurveyBrief } from '@/service/api/survey';
import { exportSurveyQuestions, surveyErrorInfo } from '@/service/api/survey';

/** 导出题目。考试问卷先问要不要带答案：默认不带，免得把试卷答案误发出去 */
export async function askExportQuestions(survey: Pick<SurveyBrief, 'id' | 'title'>, isExam: boolean) {
  let answers = false;
  if (isExam) {
    try {
      await ElMessageBox.confirm('这是考试问卷。带上答案的文件不要发给考生。', '导出题目', {
        confirmButtonText: '不带答案',
        cancelButtonText: '带上答案和解析',
        distinguishCancelAndClose: true,
      });
    } catch (action) {
      if (action !== 'cancel') return;
      answers = true;
    }
  }
  try {
    await exportSurveyQuestions(survey, answers);
  } catch (e) {
    ElMessage.error((await surveyErrorInfo(e, '导出失败')).message);
  }
}
