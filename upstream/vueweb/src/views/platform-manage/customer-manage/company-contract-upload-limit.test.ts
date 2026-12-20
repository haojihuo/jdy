import { describe, expect, it } from 'vitest';
import {
  CONTRACT_ATTACHMENT_TYPE_MESSAGE,
  CONTRACT_MAX_FILE_SIZE,
  PAYMENT_VOUCHER_MAX_FILE_SIZE,
  contractAttachmentSizeError,
  contractAttachmentTypeError,
} from './company-contract-upload-limit';

const FIVE_MB = 5 * 1024 * 1024;
const FORTY_MB_PLUS = 40 * 1024 * 1024 + 1;
const CONTRACT_TOO_LARGE = '\u5408\u540C\u9644\u4EF6\u5927\u5C0F\u4E0D\u80FD\u8D85\u8FC7 20MB';
const VOUCHER_TOO_LARGE = '\u4ED8\u6B3E\u51ED\u8BC1\u5927\u5C0F\u4E0D\u80FD\u8D85\u8FC7 10MB';

describe('contractAttachmentSizeError', () => {
  it('allows a 5MB contract file', () => {
    expect(contractAttachmentSizeError('contract_file_url', FIVE_MB)).toBeNull();
  });

  it('allows a contract file at the 20MB boundary', () => {
    expect(contractAttachmentSizeError('contract_file_url', CONTRACT_MAX_FILE_SIZE)).toBeNull();
  });

  it('rejects a contract file over 20MB', () => {
    expect(contractAttachmentSizeError('contract_file_url', CONTRACT_MAX_FILE_SIZE + 1)).toBe(
      CONTRACT_TOO_LARGE,
    );
  });

  it('allows a 5MB payment voucher', () => {
    expect(contractAttachmentSizeError('payment_voucher_url', FIVE_MB)).toBeNull();
  });

  it('allows a payment voucher at the 10MB boundary', () => {
    expect(
      contractAttachmentSizeError('payment_voucher_url', PAYMENT_VOUCHER_MAX_FILE_SIZE),
    ).toBeNull();
  });

  it('rejects a payment voucher over 10MB', () => {
    expect(
      contractAttachmentSizeError('payment_voucher_url', PAYMENT_VOUCHER_MAX_FILE_SIZE + 1),
    ).toBe(VOUCHER_TOO_LARGE);
  });

  it('rejects files over 40MB for both fields', () => {
    expect(contractAttachmentSizeError('contract_file_url', FORTY_MB_PLUS)).toBe(
      CONTRACT_TOO_LARGE,
    );
    expect(contractAttachmentSizeError('payment_voucher_url', FORTY_MB_PLUS)).toBe(
      VOUCHER_TOO_LARGE,
    );
  });
});

const PDF = new Uint8Array([0x25, 0x50, 0x44, 0x46, 0x2d, 0x31, 0x2e, 0x34]);
const JPEG = new Uint8Array([0xff, 0xd8, 0xff, 0xe0]);
const PNG = new Uint8Array([0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a]);
const WEBP = new Uint8Array([
  0x52, 0x49, 0x46, 0x46, 0x24, 0x00, 0x00, 0x00, 0x57, 0x45, 0x42, 0x50,
]);
const EXE = new Uint8Array([0x4d, 0x5a, 0x90, 0x00]);
const TXT = new Uint8Array([0x68, 0x65, 0x6c, 0x6c, 0x6f]);

describe('contractAttachmentTypeError', () => {
  it('allows a real PDF, JPEG, PNG, and WEBP header', () => {
    expect(contractAttachmentTypeError('contract.pdf', PDF)).toBeNull();
    expect(contractAttachmentTypeError('photo.jpg', JPEG)).toBeNull();
    expect(contractAttachmentTypeError('photo.jpeg', JPEG)).toBeNull();
    expect(contractAttachmentTypeError('photo.png', PNG)).toBeNull();
    expect(contractAttachmentTypeError('photo.webp', WEBP)).toBeNull();
  });

  it('rejects an executable renamed to pdf, jpg, or png', () => {
    expect(contractAttachmentTypeError('test.pdf', EXE)).toBe(CONTRACT_ATTACHMENT_TYPE_MESSAGE);
    expect(contractAttachmentTypeError('test.jpg', EXE)).toBe(CONTRACT_ATTACHMENT_TYPE_MESSAGE);
    expect(contractAttachmentTypeError('test.png', EXE)).toBe(CONTRACT_ATTACHMENT_TYPE_MESSAGE);
  });

  it('rejects text renamed to pdf and an empty pdf', () => {
    expect(contractAttachmentTypeError('notes.pdf', TXT)).toBe(CONTRACT_ATTACHMENT_TYPE_MESSAGE);
    expect(contractAttachmentTypeError('empty.pdf', new Uint8Array())).toBe(
      CONTRACT_ATTACHMENT_TYPE_MESSAGE,
    );
  });
});
