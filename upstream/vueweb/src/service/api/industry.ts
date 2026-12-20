import axios from 'axios';
import { getServiceBaseURL } from '@/utils/service';
import { getAuthorization } from '../request/shared';

export interface IndustryCascaderNodeDto {
  value: string;
  label: string;
  children?: IndustryCascaderNodeDto[];
}

function authHeaders(): Record<string, string> {
  const headers: Record<string, string> = {
    Accept: 'application/json',
  };
  const Authorization = getAuthorization();
  if (Authorization) headers.Authorization = Authorization;
  return headers;
}

function industryUrl(path = '') {
  return `${getServiceBaseURL()}/api/v1/industries${path}`;
}

let cascaderOptionsCache: IndustryCascaderNodeDto[] | null = null;
let cascaderOptionsPromise: Promise<IndustryCascaderNodeDto[]> | null = null;

export async function fetchIndustryCascaderOptions(): Promise<IndustryCascaderNodeDto[]> {
  if (cascaderOptionsCache) return cascaderOptionsCache;
  if (!cascaderOptionsPromise) {
    cascaderOptionsPromise = axios
      .get<{ items: IndustryCascaderNodeDto[] }>(industryUrl('/cascader/options'), {
        headers: authHeaders(),
      })
      .then((res) => {
        cascaderOptionsCache = res.data.items ?? [];
        return cascaderOptionsCache;
      })
      .finally(() => {
        cascaderOptionsPromise = null;
      });
  }
  return cascaderOptionsPromise;
}

export function clearIndustryCascaderOptionsCache() {
  cascaderOptionsCache = null;
}
