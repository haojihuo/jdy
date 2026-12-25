import type { UploadFile, UploadFiles, UploadRawFile } from 'element-plus';
import { describe, expect, it } from 'vitest';
import type { RuntimeFileItem } from './types';
import { collectRuntimeUploadChanges, runtimeUidToElUid } from './utils/upload-file';

/**
 * 模拟 el-upload change 载荷：新选中的文件带 raw，
 * 已上传完成的历史条目只有 el uid（raw 在 file-list 回灌后丢失）。
 */
function makeUploadFile(uid: number, raw?: File): UploadFile {
  return {
    name: raw?.name ?? `f-${uid}`,
    size: raw?.size ?? 1,
    uid,
    status: 'ready',
    percentage: 0,
    raw: raw as UploadRawFile | undefined,
  } as UploadFile;
}

describe('collectRuntimeUploadChanges', () => {
  it('把一次多选的多个文件全部收成待上传项', () => {
    const fileA = new File(['a'], 'a.pdf');
    const fileB = new File(['b'], 'b.pdf');
    const uploadFiles: UploadFiles = [makeUploadFile(101, fileA), makeUploadFile(102, fileB)];

    const result = collectRuntimeUploadChanges(uploadFiles, [], {
      resolveHandledUid: () => undefined,
    });

    expect(result.items.map((item) => item.name)).toEqual(['a.pdf', 'b.pdf']);
    expect(result.items.every((item) => item.status === 'uploading')).toBe(true);
    expect(result.newRawFiles.map((entry) => entry.file)).toEqual([fileA, fileB]);
  });

  it('同一批 change 重复触发时按登记 uid 回捞，不丢条目也不重复上传', () => {
    const fileA = new File(['a'], 'a.pdf');
    const fileB = new File(['b'], 'b.pdf');
    const uploadFiles: UploadFiles = [makeUploadFile(101, fileA), makeUploadFile(102, fileB)];
    const handled = new Map<File, string>();
    const resolveHandledUid = (file: File) => handled.get(file);

    const first = collectRuntimeUploadChanges(uploadFiles, [], { resolveHandledUid });
    for (const entry of first.newRawFiles) handled.set(entry.file, entry.uid);

    // el-upload 一次多选会逐个文件发 change，后续几次载荷相同但 raw 已登记
    const second = collectRuntimeUploadChanges(uploadFiles, first.items, { resolveHandledUid });

    expect(second.newRawFiles).toEqual([]);
    expect(second.items).toEqual(first.items);
  });

  it('无 raw 的历史条目按 el uid 匹配沿用', () => {
    const persisted: RuntimeFileItem = {
      name: 'done.pdf',
      size: 20,
      type: 'application/pdf',
      uid: 'u_done_1',
      id: 7,
      url: 'https://example.com/done.pdf',
      status: 'success',
    };
    const uploadFiles: UploadFiles = [makeUploadFile(runtimeUidToElUid(persisted.uid))];

    const result = collectRuntimeUploadChanges(uploadFiles, [persisted], {
      resolveHandledUid: () => undefined,
    });

    expect(result.items).toEqual([persisted]);
    expect(result.newRawFiles).toEqual([]);
  });

  it('新增文件与历史条目混排时保持顺序', () => {
    const persisted: RuntimeFileItem = {
      name: 'done.pdf',
      size: 20,
      type: 'application/pdf',
      uid: 'u_done_1',
      id: 7,
      url: 'https://example.com/done.pdf',
      status: 'success',
    };
    const fileA = new File(['a'], 'a.pdf');
    const uploadFiles: UploadFiles = [
      makeUploadFile(runtimeUidToElUid(persisted.uid)),
      makeUploadFile(101, fileA),
    ];

    const result = collectRuntimeUploadChanges(uploadFiles, [persisted], {
      resolveHandledUid: () => undefined,
    });

    expect(result.items.map((item) => item.name)).toEqual(['done.pdf', 'a.pdf']);
    expect(result.newRawFiles).toHaveLength(1);
  });
});
