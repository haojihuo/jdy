export const CONTRACT_MAX_FILE_SIZE = 20 * 1024 * 1024;
export const PAYMENT_VOUCHER_MAX_FILE_SIZE = 10 * 1024 * 1024;

const CONTRACT_TOO_LARGE = '\u5408\u540C\u9644\u4EF6\u5927\u5C0F\u4E0D\u80FD\u8D85\u8FC7 20MB';
const VOUCHER_TOO_LARGE = '\u4ED8\u6B3E\u51ED\u8BC1\u5927\u5C0F\u4E0D\u80FD\u8D85\u8FC7 10MB';

export type ContractAttachmentField = 'contract_file_url' | 'payment_voucher_url';

/** Returns null when size is within the limit, including the exact boundary. Compare bytes. */
export function contractAttachmentSizeError(
  field: ContractAttachmentField,
  size: number,
): string | null {
  if (field === 'contract_file_url') {
    return size <= CONTRACT_MAX_FILE_SIZE ? null : CONTRACT_TOO_LARGE;
  }

  return size <= PAYMENT_VOUCHER_MAX_FILE_SIZE ? null : VOUCHER_TOO_LARGE;
}

export const CONTRACT_ATTACHMENT_TYPE_MESSAGE =
  '\u6587\u4EF6\u683C\u5F0F\u4E0E\u5B9E\u9645\u5185\u5BB9\u4E0D\u4E00\u81F4\uFF0C\u8BF7\u4E0A\u4F20\u6709\u6548\u7684 PDF\u3001JPG\u3001PNG \u6216 WEBP \u6587\u4EF6';

const PDF_MAGIC = [0x25, 0x50, 0x44, 0x46, 0x2d];
const JPEG_MAGIC = [0xff, 0xd8, 0xff];
const PNG_MAGIC = [0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a];

function extensionOf(fileName: string): string {
  const base = fileName.split(/[/\\]/).pop() ?? fileName;
  const dot = base.lastIndexOf('.');
  if (dot < 0) return '';
  return base.slice(dot + 1).toLowerCase();
}

function startsWithBytes(bytes: Uint8Array, magic: number[]): boolean {
  if (bytes.length < magic.length) return false;
  return magic.every((value, index) => bytes[index] === value);
}

function isWebp(bytes: Uint8Array): boolean {
  return (
    bytes.length >= 12 &&
    bytes[0] === 0x52 &&
    bytes[1] === 0x49 &&
    bytes[2] === 0x46 &&
    bytes[3] === 0x46 &&
    bytes[8] === 0x57 &&
    bytes[9] === 0x45 &&
    bytes[10] === 0x42 &&
    bytes[11] === 0x50
  );
}

/** Returns null when the filename extension matches the file header. */
export function contractAttachmentTypeError(fileName: string, bytes: Uint8Array): string | null {
  const ext = extensionOf(fileName);
  if (ext === 'pdf' && startsWithBytes(bytes, PDF_MAGIC)) return null;
  if ((ext === 'jpg' || ext === 'jpeg') && startsWithBytes(bytes, JPEG_MAGIC)) return null;
  if (ext === 'png' && startsWithBytes(bytes, PNG_MAGIC)) return null;
  if (ext === 'webp' && isWebp(bytes)) return null;
  return CONTRACT_ATTACHMENT_TYPE_MESSAGE;
}

export async function contractAttachmentTypeErrorFromFile(file: File): Promise<string | null> {
  const header = new Uint8Array(await file.slice(0, 16).arrayBuffer());
  return contractAttachmentTypeError(file.name, header);
}
