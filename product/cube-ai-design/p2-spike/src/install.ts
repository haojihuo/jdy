/** 试验入口：main.ts 末尾加一行 import './p2-spike/install' 即可，不改任何设计器文件 */
import axios from 'axios';
import * as actions from './actions';
import * as cursor from './cursor';
import * as guard from './guard';
import * as hand from './hand';

axios.interceptors.response.use((res) => {
  if (res.config.method === 'post' && String(res.config.url).includes('/designer/definitions')) {
    actions.track.saves += 1;
  }
  return res;
});
guard.installGuard();
Object.assign(window, { __p2: { ...actions, cursor, guard, hand } });
