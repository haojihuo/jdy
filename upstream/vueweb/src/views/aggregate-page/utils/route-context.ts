import type { LocationQuery } from 'vue-router';
import type { AggregateScope } from '../types/schema';

export interface AggregateRouteContext {
  systemAppId: number;
  /** 栏目主键，业务主键 */
  columnId: number;
  /** 仅前端栏目树上下文，不作为后端主键 */
  nodeId: string;
  nodeName: string;
}

function readQueryText(query: LocationQuery, key: string): string {
  const raw = query[key];
  const text = Array.isArray(raw) ? raw[0] : raw;
  return typeof text === 'string' ? text : '';
}

function readQueryNumber(query: LocationQuery, key: string): number {
  const n = Number(readQueryText(query, key));
  return Number.isFinite(n) && n > 0 ? Math.trunc(n) : 0;
}

export function readAggregateRouteContext(query: LocationQuery): AggregateRouteContext {
  return {
    systemAppId: readQueryNumber(query, 'systemAppId'),
    columnId: readQueryNumber(query, 'columnId'),
    nodeId: readQueryText(query, 'nodeId'),
    nodeName: readQueryText(query, 'nodeName'),
  };
}

export function isValidAggregateScope(ctx: AggregateScope): boolean {
  return ctx.systemAppId > 0 && ctx.columnId > 0;
}
