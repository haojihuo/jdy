import { ElMessageBox } from 'element-plus'

export function ask(title: string, message: string, inputValue?: string) {
  return ElMessageBox.prompt(message, title, {
    inputValue,
    inputPattern: /\S+/,
    inputErrorMessage: '内容不能为空',
  }).catch(() => null)
}

export async function confirmBox(message: string) {
  try {
    await ElMessageBox.confirm(message, '提示', { type: 'warning' })
    return true
  } catch {
    return false
  }
}
