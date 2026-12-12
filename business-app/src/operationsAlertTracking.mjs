/** @typedef {{orders: Set<number>, requests: Set<number>}} ServiceAlertIds */

/** @param {ServiceAlertIds|null} previous @param {ServiceAlertIds} current */
export function countNewServiceActivity(previous, current) {
  if (previous === null) return { orders: 0, requests: 0 };

  return {
    orders: [...current.orders].filter((id) => !previous.orders.has(id)).length,
    requests: [...current.requests].filter((id) => !previous.requests.has(id)).length,
  };
}
