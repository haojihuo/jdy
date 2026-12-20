/**
 * 99n-chunk-upload.mjs —— 超过 8MB 的文件改走分片上传（正式站前面的 CDN / 防火墙会拦十几 MB 以上的请求）。
 *
 * 动了上游哪里（vueweb）：
 *   src/service/api/oss.ts                              uploadOssFile：表单附件、聊天、合作伙伴等所有页面都用它
 *   src/views/basic-settings/data-factory/api/oss.ts    数据工厂文件导入
 *   src/service/api/company-cert.ts                     企业认证营业执照
 *   src/views/form-designer/modules/runtime/composables/use-runtime-file-upload.ts  失败时显示服务端给的原因（额度不足、类型不允许）
 * 分片逻辑在 overlay 新增的 src/service/api/oss-chunk.ts；后端在网关和 oss-service 的 Jdy2ChunkUploadController。
 */
export default function chunkUpload(ctx) {
  const { vueweb, path, patch, patchReplaceAll } = ctx;
  if (!vueweb) return;
  const src = (p) => path.join(vueweb, 'src', p);

  const oss = src('service/api/oss.ts');
  patch({
    file: oss,
    marker: 'jdy2-chunk: import',
    anchor: "import { getAuthorization } from '../request/shared';\n",
    insert: "import { CHUNK_THRESHOLD, uploadFileInChunks } from './oss-chunk'; // jdy2-chunk: import\n",
  });
  patchReplaceAll({
    file: oss,
    marker: 'jdy2-chunk: large file',
    search: '): Promise<OssFileRecord> {\n  const form = new FormData();\n',
    replacement:
      '): Promise<OssFileRecord> {\n' +
      '  // jdy2-chunk: large file\n' +
      '  if (file.size > CHUNK_THRESHOLD) {\n' +
      '    const record = await uploadFileInChunks<OssFileRecord>(file, {\n' +
      '      baseUrl: getServiceBaseURL(),\n' +
      '      headers: ossAuthHeaders,\n' +
      '      bizDomain,\n' +
      '      ...options,\n' +
      '    });\n' +
      "    if (!record?.id) throw new Error('OSS 上传成功但未返回文件 ID');\n" +
      '    return record;\n' +
      '  }\n' +
      '  const form = new FormData();\n',
    expect: 1,
  });

  const df = src('views/basic-settings/data-factory/api/oss.ts');
  patch({
    file: df,
    marker: 'jdy2-chunk: import',
    anchor: "import { getAuthorization } from '@/service/request/shared';\n",
    insert: "import { CHUNK_THRESHOLD, uploadFileInChunks } from '@/service/api/oss-chunk'; // jdy2-chunk: import\n",
  });
  patchReplaceAll({
    file: df,
    marker: 'jdy2-chunk: large file',
    // 连下一行一起匹配：插入后两行不再相邻，重复执行不会再插一段
    search: 'export async function uploadOssFile(file: File): Promise<OssFileRecord> {\n  const form = new FormData();\n',
    replacement:
      'export async function uploadOssFile(file: File): Promise<OssFileRecord> {\n' +
      '  // jdy2-chunk: large file\n' +
      '  if (file.size > CHUNK_THRESHOLD) {\n' +
      '    const record = await uploadFileInChunks<OssFileRecord>(file, {\n' +
      '      baseUrl: baseURL,\n' +
      '      headers: () => {\n' +
      "        const auth = getAuthorization();\n" +
      "        return { Accept: 'application/json', ...(auth ? { Authorization: auth } : {}) };\n" +
      '      },\n' +
      "      bizDomain: 'data-factory',\n" +
      '    });\n' +
      "    if (!record?.id) throw new Error('OSS 上传成功但未返回文件 ID');\n" +
      '    return record;\n' +
      '  }\n  const form = new FormData();\n',
    expect: 1,
  });

  const cert = src('service/api/company-cert.ts');
  patchReplaceAll({
    file: cert,
    marker: 'jdy2-chunk: large file',
    search:
      "  headers['X-Company-Id'] = String(companyId);\n\n  const { data } = await axios.post<CompanyCertLicenseFileDto>(\n    `${getServiceBaseURL()}/api/v1/oss/files`,\n    form,\n    { headers },\n  );\n",
    replacement:
      "  headers['X-Company-Id'] = String(companyId);\n\n" +
      '  // jdy2-chunk: large file\n' +
      '  const data =\n' +
      '    file.size > CHUNK_THRESHOLD\n' +
      '      ? await uploadFileInChunks<CompanyCertLicenseFileDto>(file, {\n' +
      '          baseUrl: getServiceBaseURL(),\n' +
      '          headers: () => headers,\n' +
      '          bizDomain: COMPANY_CERT_BIZ_DOMAIN,\n' +
      '        })\n' +
      '      : (\n' +
      '          await axios.post<CompanyCertLicenseFileDto>(`${getServiceBaseURL()}/api/v1/oss/files`, form, {\n' +
      '            headers,\n' +
      '          })\n' +
      '        ).data;\n',
    expect: 1,
  });
  patch({
    file: cert,
    marker: 'jdy2-chunk: import',
    anchor: "import axios from 'axios';\n",
    insert: "import { CHUNK_THRESHOLD, uploadFileInChunks } from './oss-chunk'; // jdy2-chunk: import\n",
  });

  patchReplaceAll({
    file: src('views/form-designer/modules/runtime/composables/use-runtime-file-upload.ts'),
    marker: 'jdy2-chunk: reason',
    search: '    } catch {\n      removeItem(uid);\n      ElMessage.error(`「${file.name}」上传失败，请重试`);\n',
    replacement:
      '    } catch (error) {\n' +
      '      removeItem(uid);\n' +
      '      // jdy2-chunk: reason\n' +
      '      const reason = (error as { response?: { data?: { message?: unknown } } })?.response?.data?.message;\n' +
      "      ElMessage.error(`「${file.name}」上传失败：${typeof reason === 'string' && reason ? reason : '请重试'}`);\n",
    expect: 1,
  });
}
