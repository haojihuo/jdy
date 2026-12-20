/**
 * 教程问答的事件流解析（纯函数，node 可测：ai-guide-sse.test.ts）。
 * 一帧 = 若干行 + 空行；冒号开头的是填充注释。网络分块可能切在任意位置，包括 \r\n 中间。
 */
export interface SseFrame {
  event: string;
  data: unknown;
}

function parseFrame(block: string): SseFrame | null {
  let event = 'message';
  const data: string[] = [];
  block.split('\n').forEach((line) => {
    if (!line || line.startsWith(':')) return;
    const at = line.indexOf(':');
    const field = at < 0 ? line : line.slice(0, at);
    const value = at < 0 ? '' : line.slice(at + 1).replace(/^ /, '');
    if (field === 'event') event = value.trim();
    else if (field === 'data') data.push(value);
  });
  if (!data.length) return null;
  try {
    return { event, data: JSON.parse(data.join('\n')) };
  } catch {
    // 半截帧（连接断在中间），丢掉，由调用方去查最终结果
    return null;
  }
}

export interface SseParser {
  push: (chunk: string) => SseFrame[];
  /** 流结束时把缓冲里最后一帧取出来 */
  flush: () => SseFrame[];
}

export function createSseParser(): SseParser {
  let buffer = '';

  const take = (final: boolean): SseFrame[] => {
    // 末尾单独一个 \r 先留着，等下一块看是不是 \r\n
    const held = !final && buffer.endsWith('\r') ? '\r' : '';
    const text = (held ? buffer.slice(0, -1) : buffer).replace(/\r\n?/g, '\n');
    const blocks = text.split('\n\n');
    buffer = final ? '' : (blocks.pop() ?? '') + held;
    return blocks.map(parseFrame).filter((f): f is SseFrame => f !== null);
  };

  return {
    push(chunk) {
      buffer += chunk;
      return take(false);
    },
    flush() {
      return take(true);
    },
  };
}
