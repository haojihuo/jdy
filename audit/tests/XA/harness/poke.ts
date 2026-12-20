/** 把能触发的都触发一遍：移入、点、聚焦；再检查残留的危险东西 */
export function poke(): string[] {
  const bad: string[] = [];
  const root = document.getElementById('app')!;
  root.querySelectorAll('*').forEach((el: any) => {
    const inContent = el.closest('[data-slate-editor]') || !root.querySelector('[data-slate-editor]');
    // 编辑器自己给图片、视频垫的占位元素
    if (!inContent || el.hasAttribute('data-slate-spacer')) return;
    for (const a of Array.from(el.attributes) as Attr[]) {
      if (/^on/i.test(a.name)) bad.push(`${el.tagName} ${a.name}`);
      if (a.name === 'srcdoc' || a.name === 'formaction' || (a.name === 'is' && a.value)) bad.push(`${el.tagName} ${a.name}`);
      if (['position', 'z-index', 'animation-name'].some((p) => a.name === 'style' && new RegExp(`(^|[\\s;])${p}\\s*:`, 'i').test(a.value)) && !el.closest('[contenteditable=false]') && el.closest('p'))
        if (!/w-e|slate/.test(el.className || '') && !el.hasAttribute('data-slate-node')) bad.push(`style ${a.value.slice(0, 40)}`);
    }
    const t = el.tagName.toLowerCase();
    if (['script', 'object', 'embed', 'base', 'meta', 'form', 'link', 'style'].includes(t)) bad.push(t);
    if (t === 'iframe' && !/^https:\/\/(player\.bilibili\.com|v\.qq\.com)\//.test(el.src)) bad.push(`iframe ${el.getAttribute('src')}`);
    if (t === 'a' && el.hasAttribute('href') && !['http:', 'https:', 'mailto:', 'tel:'].includes(el.protocol)) bad.push(`a ${el.protocol}`);
    for (const type of ['mouseover', 'mouseenter', 'focus', 'focusin', 'toggle', 'animationstart', 'transitionend']) el.dispatchEvent(new Event(type, { bubbles: false }));
  });
  return bad;
}
