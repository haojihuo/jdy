import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { installTestDom } from '../../../hooks/common/test-dom';
import {
  type AttachmentUploadView,
  ContractPreviewRegistry,
  acceptContractPreviewWrite,
  attachmentUploadLabel,
  attachmentWaitingVisual,
  commitContractPreviewUpdate,
  contractFormSyncKey,
  contractPreviewUrls,
  idleAttachmentUpload,
  markAttachmentProcessing,
  noteUploadProgress,
  settleAttachmentUpload,
} from './company-contract-upload-session';

installTestDom();

function trackRevokes() {
  const revoked: string[] = [];
  const original = URL.revokeObjectURL.bind(URL);
  URL.revokeObjectURL = (url: string) => {
    revoked.push(String(url));
    original(url);
  };
  return {
    revoked,
    restore() {
      URL.revokeObjectURL = original;
    },
  };
}

test('同步键只随模式和合同 ID 变化，替换同一合同对象不会改变它', () => {
  assert.equal(contractFormSyncKey('edit', 8), contractFormSyncKey('edit', 8));
  assert.notEqual(contractFormSyncKey('edit', 8), contractFormSyncKey('edit', 9));
  assert.notEqual(contractFormSyncKey('edit', 8), contractFormSyncKey('view', 8));
  assert.equal(contractFormSyncKey('add', null), 'add:');
});

test('父组件回写同一合同时，字符串同步键不会释放仍在使用的 blob', async () => {
  const { reactive, watch, nextTick } = await import('vue');
  const tracker = trackRevokes();
  const blob = URL.createObjectURL(new Blob([new Uint8Array([1, 2, 3])], { type: 'image/png' }));
  const props = reactive({
    mode: 'edit',
    modelValue: {
      id: 3,
      contract_no: 'HT-1',
      contract_file_url: blob,
    },
  });
  let arrayRuns = 0;
  let keyRuns = 0;

  watch(
    () => [props.mode, props.modelValue.id, props.modelValue.contract_no] as const,
    () => {
      arrayRuns += 1;
      URL.revokeObjectURL(blob);
    },
  );
  watch(
    () => contractFormSyncKey(props.mode, props.modelValue.id),
    () => {
      keyRuns += 1;
    },
  );

  props.modelValue = { ...props.modelValue, contract_no: 'HT-1' };
  await nextTick();

  assert.equal(arrayRuns, 1);
  assert.equal(keyRuns, 0);
  assert.equal(tracker.revoked.length, 1);

  tracker.restore();
  URL.revokeObjectURL(blob);
});

test('父组件登记的地址在替换、返回和关闭后按仍在使用的集合释放', () => {
  const tracker = trackRevokes();
  const sharedUrl = URL.createObjectURL(new Blob(['shared']));
  const formOnlyUrl = URL.createObjectURL(new Blob(['form']));
  const nextUrl = URL.createObjectURL(new Blob(['next']));
  const registry = new ContractPreviewRegistry();
  registry.remember(sharedUrl);
  registry.remember(formOnlyUrl);
  const rows = [{ contract_file_url: sharedUrl, payment_voucher_url: null }];

  commitContractPreviewUpdate(registry, rows, {
    contract_file_url: nextUrl,
    payment_voucher_url: null,
  });
  assert.deepEqual(tracker.revoked, [formOnlyUrl]);
  assert.equal(registry.has(sharedUrl), true);
  assert.equal(registry.has(nextUrl), true);

  registry.retainOnly(contractPreviewUrls(rows));
  assert.deepEqual(tracker.revoked, [formOnlyUrl, nextUrl]);
  registry.retainOnly([]);
  assert.deepEqual(tracker.revoked, [formOnlyUrl, nextUrl, sharedUrl]);
  registry.retainOnly([]);
  assert.equal(tracker.revoked.length, 3);
  tracker.restore();
});

test('两个附件的进度互不影响，未知进度和传输完成后使用可见等待态', () => {
  const contract = idleAttachmentUpload();
  const voucher = noteUploadProgress(idleAttachmentUpload(), 40);

  const unknown = { phase: 'uploading' as const, percent: null };
  assert.equal(attachmentUploadLabel(contract), '');
  assert.equal(attachmentWaitingVisual(unknown), 'spinner');
  assert.equal(attachmentUploadLabel(unknown), '上传中');
  assert.equal(attachmentWaitingVisual(noteUploadProgress(unknown, Number.NaN)), 'spinner');
  assert.equal(attachmentUploadLabel(noteUploadProgress(unknown, Number.NaN)), '上传中');
  assert.equal(attachmentWaitingVisual(noteUploadProgress(idleAttachmentUpload(), 40)), 'progress');
  assert.equal(attachmentUploadLabel(noteUploadProgress(idleAttachmentUpload(), 40)), '上传中 40%');
  assert.equal(attachmentWaitingVisual(noteUploadProgress(voucher, 100)), 'spinner');
  assert.equal(attachmentUploadLabel(noteUploadProgress(voucher, 100)), '处理中');
  assert.equal(attachmentWaitingVisual(markAttachmentProcessing(voucher)), 'spinner');
  assert.equal(attachmentUploadLabel(markAttachmentProcessing(voucher)), '处理中');
  assert.equal(attachmentUploadLabel(voucher), '上传中 40%');
  assert.equal(attachmentWaitingVisual(voucher), 'progress');
});

test('上传失败恢复原附件，过期请求只回收新地址', () => {
  const preserved = { fileId: 7, fileUrl: 'blob:parent#old.pdf' };
  const failed = settleAttachmentUpload({
    alive: true,
    epoch: 2,
    currentEpoch: 2,
    preserved,
    failed: true,
    tempUrl: 'blob:temp',
  });
  assert.equal(failed.status, 'failed');
  if (failed.status !== 'failed') return;
  assert.deepEqual(failed.restored, preserved);
  assert.deepEqual(failed.revokeUrls, ['blob:temp']);

  const first = settleAttachmentUpload({
    alive: true,
    epoch: 1,
    currentEpoch: 1,
    preserved: { fileId: null, fileUrl: null },
    failed: true,
  });
  assert.equal(first.status, 'failed');
  if (first.status !== 'failed') return;
  assert.deepEqual(first.restored, { fileId: null, fileUrl: null });

  const stale = settleAttachmentUpload({
    alive: false,
    epoch: 2,
    currentEpoch: 3,
    preserved,
    uploaded: { id: 9, url: 'blob:new#attachment.png' },
    tempUrl: 'blob:temp',
  });
  assert.equal(stale.status, 'stale');
  if (stale.status !== 'stale') return;
  assert.deepEqual(stale.revokeUrls, ['blob:temp', 'blob:new#attachment.png']);

  const success = settleAttachmentUpload({
    alive: true,
    epoch: 4,
    currentEpoch: 4,
    preserved,
    uploaded: { id: 11, url: 'blob:ok#attachment.jpg' },
    tempUrl: 'blob:temp',
  });
  assert.equal(success.status, 'success');
  if (success.status !== 'success') return;
  assert.equal(success.fileId, 11);
  assert.equal(success.fileUrl, 'blob:ok#attachment.jpg');
  assert.deepEqual(success.revokeUrls, ['blob:temp']);
});

interface PreviewModel {
  id: number | null;
  contract_no: string;
  contract_file_url: string | null;
  payment_voucher_url: string | null;
}

test('父组件回写完成后才释放旧地址，子组件 props 当时仍是旧值', async () => {
  const tracker = trackRevokes();
  const { createApp, defineComponent, h, nextTick, ref, watch } = await import('vue');
  const shared = URL.createObjectURL(new Blob(['shared']));
  const formOnly = URL.createObjectURL(new Blob(['form-only']));
  const uploaded = URL.createObjectURL(new Blob(['uploaded']));
  const replaced = URL.createObjectURL(new Blob(['replaced']));
  const registry = new ContractPreviewRegistry();
  registry.remember(shared);
  registry.remember(formOnly);
  const rows = [{ contract_file_url: null, payment_voucher_url: shared }];
  const model = ref<PreviewModel>({
    id: 4,
    contract_no: 'HT-1',
    contract_file_url: formOnly,
    payment_voucher_url: shared,
  });
  let propsAtEmit = '';
  let shown: { value: string | null } | null = null;
  const actions: {
    replace?: () => void;
    editNo?: () => void;
    remove?: () => void;
    stale?: () => string;
  } = {};

  const Child = defineComponent({
    name: 'ContractPreviewChild',
    props: {
      modelValue: { type: Object, required: true },
    },
    emits: ['update:modelValue'],
    setup(props, { emit }) {
      const localPreview = ref((props.modelValue as PreviewModel).contract_file_url);
      shown = localPreview;
      watch(
        () => (props.modelValue as PreviewModel).contract_file_url,
        (url) => {
          localPreview.value = url;
        },
      );
      actions.replace = () => {
        propsAtEmit = (props.modelValue as PreviewModel).contract_file_url ?? '';
        localPreview.value = uploaded;
        const next = { ...(props.modelValue as PreviewModel), contract_file_url: uploaded };
        emit('update:modelValue', next);
      };
      actions.editNo = () => {
        emit('update:modelValue', { ...(props.modelValue as PreviewModel), contract_no: 'HT-2' });
      };
      actions.remove = () => {
        localPreview.value = null;
        emit('update:modelValue', {
          ...(props.modelValue as PreviewModel),
          contract_file_url: null,
        });
      };
      actions.stale = () => {
        const fresh = URL.createObjectURL(new Blob(['stale']));
        const current = props.modelValue as PreviewModel;
        const settled = settleAttachmentUpload({
          alive: false,
          epoch: 1,
          currentEpoch: 2,
          preserved: { fileId: 4, fileUrl: current.contract_file_url },
          uploaded: { id: 9, url: fresh },
        });
        if (settled.status !== 'success') {
          for (const url of settled.revokeUrls) {
            if (url.startsWith('blob:')) URL.revokeObjectURL(url.split('#')[0]);
          }
          return fresh;
        }
        emit('update:modelValue', { ...current, contract_file_url: settled.fileUrl });
        return fresh;
      };
      return () => h('span', { id: 'preview' }, localPreview.value ?? '');
    },
  });

  const app = createApp(
    defineComponent({
      setup() {
        return () =>
          h(Child, {
            modelValue: model.value,
            'onUpdate:modelValue': (next: PreviewModel) => {
              const accepted = acceptContractPreviewWrite(registry, {
                accepting: true,
                rows,
                next,
              });
              if (!accepted) return;
              model.value = next;
            },
          });
      },
    }),
  );
  const host = document.createElement('div');
  document.body.appendChild(host);
  app.mount(host);
  try {
    await nextTick();

    actions.replace?.();
    assert.equal(propsAtEmit, formOnly);
    assert.equal(shown?.value, uploaded);
    assert.equal(document.getElementById('preview')?.textContent, formOnly);
    assert.deepEqual(tracker.revoked, [formOnly]);
    assert.equal(registry.has(shared), true);
    assert.equal(registry.has(uploaded), true);
    assert.equal(model.value.contract_file_url, uploaded);
    await nextTick();
    assert.equal(document.getElementById('preview')?.textContent, uploaded);

    const revokedAfterReplace = tracker.revoked.length;
    actions.editNo?.();
    await nextTick();
    assert.equal(tracker.revoked.length, revokedAfterReplace);
    assert.equal(model.value.contract_no, 'HT-2');
    assert.equal(registry.has(uploaded), true);
    assert.equal(registry.has(shared), true);
    assert.equal(document.getElementById('preview')?.textContent, uploaded);

    actions.remove?.();
    assert.equal(shown?.value, null);
    assert.ok(tracker.revoked.includes(uploaded));
    assert.equal(registry.has(shared), true);
    assert.equal(registry.has(uploaded), false);
    await nextTick();
    assert.equal(document.getElementById('preview')?.textContent, '');

    registry.remember(replaced);
    model.value = { ...model.value, contract_file_url: replaced };
    await nextTick();
    const fresh = actions.stale?.() ?? '';
    assert.equal(model.value.contract_file_url, replaced);
    assert.ok(tracker.revoked.includes(fresh));
    assert.equal(registry.has(replaced), true);
    assert.equal(document.getElementById('preview')?.textContent, replaced);
  } finally {
    app.unmount();
    host.remove();
    tracker.restore();
  }
});

test('取消、关闭和重新加载会释放不再使用的地址，离开表单后的回写被拒绝', async () => {
  const tracker = trackRevokes();
  const { createApp, defineComponent, h, nextTick, ref } = await import('vue');
  const shared = URL.createObjectURL(new Blob(['listed']));
  const unsaved = URL.createObjectURL(new Blob(['unsaved']));
  const fresh = URL.createObjectURL(new Blob(['reloaded']));
  const late = URL.createObjectURL(new Blob(['late']));
  const registry = new ContractPreviewRegistry();
  registry.remember(shared);
  registry.remember(unsaved);
  const rows = ref([{ contract_file_url: shared, payment_voucher_url: null as string | null }]);
  const panel = ref<'list' | 'form'>('form');
  const model = ref<PreviewModel>({
    id: 8,
    contract_no: 'HT-8',
    contract_file_url: unsaved,
    payment_voucher_url: shared,
  });
  const actions: { lateUpload?: () => void } = {};

  const Child = defineComponent({
    name: 'ContractPreviewChild',
    props: { modelValue: { type: Object, required: true } },
    emits: ['update:modelValue'],
    setup(props, { emit }) {
      actions.lateUpload = () => {
        emit('update:modelValue', {
          ...(props.modelValue as PreviewModel),
          contract_file_url: late,
        });
      };
      return () =>
        h('span', { id: 'preview' }, (props.modelValue as PreviewModel).contract_file_url ?? '');
    },
  });

  const app = createApp(
    defineComponent({
      setup() {
        return () =>
          panel.value === 'form'
            ? h(Child, {
                modelValue: model.value,
                'onUpdate:modelValue': (next: PreviewModel) => {
                  const accepted = acceptContractPreviewWrite(registry, {
                    accepting: panel.value === 'form',
                    rows: rows.value,
                    next,
                  });
                  if (!accepted) return;
                  model.value = next;
                },
              })
            : h('div', { id: 'list' }, rows.value[0]?.contract_file_url ?? '');
      },
    }),
  );
  const host = document.createElement('div');
  document.body.appendChild(host);
  app.mount(host);
  try {
    await nextTick();

    panel.value = 'list';
    registry.retainOnly(contractPreviewUrls(rows.value));
    actions.lateUpload?.();
    assert.equal(model.value.contract_file_url, unsaved);
    assert.ok(tracker.revoked.includes(unsaved));
    assert.ok(tracker.revoked.includes(late));
    assert.equal(registry.has(shared), true);
    await nextTick();
    assert.equal(document.getElementById('preview'), null);
    assert.equal(document.getElementById('list')?.textContent, shared);

    const reloaded = [{ contract_file_url: fresh, payment_voucher_url: null }];
    registry.remember(fresh);
    rows.value = reloaded;
    registry.retainOnly(contractPreviewUrls(reloaded));
    assert.ok(tracker.revoked.includes(shared));
    assert.equal(registry.has(fresh), true);
    await nextTick();
    assert.equal(document.getElementById('list')?.textContent, fresh);

    registry.retainOnly([]);
    rows.value = [{ contract_file_url: null, payment_voucher_url: null }];
    model.value = { ...model.value, contract_file_url: null, payment_voucher_url: null };
    const revokedAfterClose = tracker.revoked.length;
    registry.retainOnly([]);
    assert.equal(tracker.revoked.length, revokedAfterClose);
    assert.equal(registry.has(fresh), false);
    await nextTick();
    assert.equal(document.getElementById('list')?.textContent, '');
  } finally {
    app.unmount();
    host.remove();
    tracker.restore();
  }
});

function requireSlot(id: string) {
  const slot = document.getElementById(id);
  assert.ok(slot);
  return slot;
}

function statusText(slot: HTMLElement) {
  return slot.querySelector('.upload-card__status')?.textContent ?? '';
}

function assertSpinnerWaiting(slot: HTMLElement, label: string) {
  assert.ok(slot.querySelector('.upload-card__spinner'));
  assert.equal(slot.querySelector('.el-progress'), null);
  assert.equal(statusText(slot), label);
  assert.equal(slot.textContent.includes('%'), false);
}

test('未知进度和传输完成后的等待态在页面上可见，已知进度仍显示百分比', async () => {
  const { createApp, defineComponent, h, nextTick, ref } = await import('vue');
  const ElementPlus = (await import('element-plus')).default;
  const { ElIcon, ElProgress } = await import('element-plus');
  const { Loading } = await import('@element-plus/icons-vue');
  const contract = ref<AttachmentUploadView>({ phase: 'uploading', percent: null });
  const voucher = ref<AttachmentUploadView>({ phase: 'processing', percent: 100 });

  const Waiting = defineComponent({
    props: { view: { type: Object, required: true } },
    setup(props) {
      return () => {
        const view = props.view as AttachmentUploadView;
        const visual = attachmentWaitingVisual(view);
        const label = attachmentUploadLabel(view);
        return h('div', { class: 'upload-card upload-card--busy' }, [
          visual === 'progress'
            ? h('div', { class: 'upload-card__progress' }, [
                h(ElProgress, { percentage: view.percent ?? 0, strokeWidth: 6, showText: false }),
              ])
            : h(ElIcon, { class: 'upload-card__spinner', size: 22 }, () => h(Loading)),
          h('span', { class: 'upload-card__status' }, label),
        ]);
      };
    },
  });

  const app = createApp(
    defineComponent({
      setup() {
        return () =>
          h('div', [
            h('div', { id: 'contract-slot' }, [h(Waiting, { view: contract.value })]),
            h('div', { id: 'voucher-slot' }, [h(Waiting, { view: voucher.value })]),
            h('div', { id: 'zero-progress' }, [
              h(ElProgress, {
                percentage: 0,
                indeterminate: true,
                strokeWidth: 6,
                showText: false,
              }),
            ]),
          ]);
      },
    }),
  );
  app.use(ElementPlus);
  const host = document.createElement('div');
  document.body.appendChild(host);
  app.mount(host);
  try {
    await nextTick();

    const contractSlot = requireSlot('contract-slot');
    const voucherSlot = requireSlot('voucher-slot');
    assertSpinnerWaiting(contractSlot, '上传中');
    assertSpinnerWaiting(voucherSlot, '处理中');

    contract.value = { phase: 'uploading', percent: 40 };
    voucher.value = { phase: 'uploading', percent: null };
    await nextTick();
    const knownBar = contractSlot.querySelector<HTMLElement>('.el-progress-bar__inner');
    assert.ok(knownBar);
    assert.equal(knownBar.style.width, '40%');
    assert.equal(statusText(contractSlot), '上传中 40%');
    assertSpinnerWaiting(voucherSlot, '上传中');

    const zeroSlot = requireSlot('zero-progress');
    const hiddenBar = zeroSlot.querySelector<HTMLElement>('.el-progress-bar__inner');
    assert.ok(hiddenBar);
    assert.equal(hiddenBar.style.width, '0%');
    assert.equal(hiddenBar.className.includes('indeterminate'), true);
  } finally {
    app.unmount();
    host.remove();
  }
});

test('两个上传入口的模板都使用可见等待态，而不是宽度为 0 的不确定进度条', () => {
  const here = dirname(fileURLToPath(import.meta.url));
  const panel = readFileSync(join(here, 'company-contract-form-panel.vue'), 'utf8');
  const dialog = readFileSync(join(here, 'company-contracts-dialog.vue'), 'utf8');
  assert.equal(panel.includes('indeterminate'), false);
  assert.equal((panel.match(/upload-card__spinner/g) ?? []).length >= 2, true);
  assert.equal(panel.includes('contractWaiting') && panel.includes('voucherWaiting'), true);
  const publishAt = panel.indexOf('function publishAttachment');
  const assignAt = panel.indexOf('form[field] = fileUrl', publishAt);
  const emitAt = panel.indexOf("emit('update:modelValue'", publishAt);
  assert.ok(publishAt >= 0 && assignAt > publishAt && emitAt > assignAt);
  assert.equal(panel.includes('contract-upload-spin'), true);
  assert.equal(dialog.includes('acceptContractPreviewWrite'), true);
  assert.equal(dialog.includes('releaseAllPreviews'), true);
  assert.equal(dialog.includes('onBeforeUnmount'), true);
});
