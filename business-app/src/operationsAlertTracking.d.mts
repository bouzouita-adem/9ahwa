export type ServiceAlertIds = {orders: Set<number>; requests: Set<number>}
export function countNewServiceActivity(previous: ServiceAlertIds|null, current: ServiceAlertIds): {orders:number;requests:number}
