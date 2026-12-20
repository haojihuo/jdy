import { createSSRApp, h } from 'vue';
/* eslint-disable @typescript-eslint/no-require-imports */
import { describe, expect, it, vi } from 'vitest';
import { renderToString } from 'vue/server-renderer';
import FieldDescriptionTip from './field-description-tip.vue';

const tooltipProbe = vi.hoisted(() => ({ trigger: undefined as unknown }));

vi.mock('element-plus', async (importOriginal) => {
  const actual = await importOriginal<typeof import('element-plus')>();
  const vue = require('vue') as typeof import('vue');
  return {
    ...actual,
    ElTooltip: vue.defineComponent({
      name: 'ElTooltip',
      props: { trigger: { type: [String, Array], default: 'hover' } },
      setup(props, { slots }) {
        tooltipProbe.trigger = props.trigger;
        return () =>
          vue.h('div', { class: 'tooltip-stub' }, [
            vue.h('div', { class: 'tooltip-stub__content' }, slots.content?.()),
            slots.default?.(),
          ]);
      },
    }),
  };
});

async function render(description?: string): Promise<string> {
  tooltipProbe.trigger = undefined;
  return renderToString(createSSRApp({ render: () => h(FieldDescriptionTip, { description }) }));
}

describe('FieldDescriptionTip', () => {
  it('renders an icon with the trimmed description as tooltip content', async () => {
    const html = await render('  数量按箱填写  ');
    expect(html).toContain('form-runtime-field-description-tip');
    expect(html).toContain('>数量按箱填写<');
  });

  it('opens on both hover and click so touch devices can read it', async () => {
    await render('单价不含税');
    expect(tooltipProbe.trigger).toEqual(['hover', 'click']);
  });

  it.each([undefined, '', '   '])('renders nothing for empty description %#', async (value) => {
    const html = await render(value);
    expect(html).not.toContain('form-runtime-field-description-tip');
  });
});
