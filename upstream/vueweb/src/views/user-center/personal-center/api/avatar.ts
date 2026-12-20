import axios from 'axios';
import { getAuthorization } from '@/service/request/shared';
import { getServiceBaseURL } from '@/utils/service';

const avatarHttp = axios.create({
  baseURL: getServiceBaseURL(),
  headers: {
    Accept: 'application/json',
  },
});

avatarHttp.interceptors.request.use((config) => {
  const auth = getAuthorization();
  if (auth) {
    config.headers.Authorization = auth;
  }

  if (config.data instanceof FormData) {
    delete config.headers['Content-Type'];
  }

  return config;
});

interface UploadAvatarResponse {
  file_id: number;
  url: string;
}

/** 上传裁剪后的头像 Blob，接口返回可访问 url */
export async function uploadAvatar(blob: Blob): Promise<string> {
  const form = new FormData();
  form.append('file', blob, 'avatar.jpg');

  try {
    const { data } = await avatarHttp.post<{ data: UploadAvatarResponse }>(
      '/api/v1/user/avatar',
      form,
    );

    const url = data?.data?.url;
    if (!url) {
      throw new Error('\u4E0A\u4F20\u6210\u529F\u4F46\u672A\u8FD4\u56DE\u5934\u50CF\u5730\u5740');
    }

    return url;
  } catch (error) {
    if (import.meta.env.DEV) {
      await new Promise<void>((resolve) => {
        setTimeout(resolve, 400);
      });
      return URL.createObjectURL(blob);
    }

    throw error;
  }
}
