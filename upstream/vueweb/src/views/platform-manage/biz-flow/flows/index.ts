import type { BizFlow } from '../flow-types';
import { enterpriseFlows } from './enterprise';
import { overviewFlows } from './overview';
import { partnerFlows } from './partner';
import { platformFlows } from './platform';

/** 全部流程，顺序 = 左侧栏目顺序 */
export const bizFlows: BizFlow[] = [...overviewFlows, ...enterpriseFlows, ...partnerFlows, ...platformFlows];
