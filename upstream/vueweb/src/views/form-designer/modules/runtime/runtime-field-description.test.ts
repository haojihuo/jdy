import { createSSRApp, h } from 'vue';
import { describe, expect, it } from 'vitest';
import { renderToString } from 'vue/server-renderer';
import RuntimeFieldDescription from './runtime-field-description.vue';

async function render(description?: string): Promise<string> {
  return renderToString(
    createSSRApp({ render: () => h(RuntimeFieldDescription, { description }) }),
  );
}

describe('RuntimeFieldDescription', () => {
  it('renders trimmed description text', async () => {
    const html = await render('  多行文本的描述信息  ');
    expect(html).toContain('form-runtime-field-description');
    expect(html).toContain('>多行文本的描述信息<');
  });

  it('keeps line breaks for multi-line descriptions', async () => {
    const html = await render('第一行\n第二行');
    expect(html).toContain('第一行\n第二行');
  });

  it.each([undefined, '', '   '])('renders nothing for empty description %#', async (value) => {
    const html = await render(value);
    expect(html).not.toContain('form-runtime-field-description');
  });

  it('escapes html in description', async () => {
    const html = await render('<b>粗体</b>');
    expect(html).not.toContain('<b>');
    expect(html).toContain('&lt;b&gt;');
  });
});
