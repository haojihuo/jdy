import { ElNotification } from 'element-plus';
import type { MessageItem } from '../../types/message';

export function showNotification(message: MessageItem): void {
  ElNotification({
    title: message.title,
    message: message.content,
    duration: 5000,
  });
}
