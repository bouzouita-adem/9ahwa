type OptionGroup = {
  selection_mode: 'single' | 'multiple'
  min_selections: number
  max_selections: number | null
  options: readonly { id: number }[]
}

export type CartLine = {
  key: string
  product_id: number
  product_name: string
  quantity: number
  option_ids: number[]
}

const maxProductQuantity = 20
const maxCartLines = 30

export function isSingleChoice(group: OptionGroup): boolean {
  return group.selection_mode === 'single' || group.max_selections === 1
}

export function clearGroupSelection(selected: number[], group: OptionGroup): number[] {
  return selected.filter(id => !group.options.some(option => option.id === id))
}

export function toggleOptionSelection(selected: number[], optionId: number, group?: OptionGroup): number[] {
  if (selected.includes(optionId)) {
    if (group && isSingleChoice(group) && group.min_selections > 0) return selected
    return selected.filter(id => id !== optionId)
  }

  if (group && isSingleChoice(group)) {
    return [...clearGroupSelection(selected, group), optionId]
  }

  if (group?.max_selections != null) {
    const count = group.options.filter(option => selected.includes(option.id)).length
    if (count >= group.max_selections) return selected
  }

  return [...selected, optionId]
}

function configurationKey(productId: number, optionIds: readonly number[]): string {
  return [productId, ...[...optionIds].sort((a, b) => a - b)].join(':')
}

export function canAddConfiguration(cart: CartLine[], productId: number, optionIds: number[]): boolean {
  const quantity = cart.reduce((total, line) => total + (line.product_id === productId ? line.quantity : 0), 0)
  const key = configurationKey(productId, optionIds)
  return quantity < maxProductQuantity && (cart.length < maxCartLines || cart.some(line => line.key === key))
}

export function changeLineQuantity(cart: CartLine[], key: string, delta: 1 | -1): CartLine[] {
  const line = cart.find(item => item.key === key)
  if (!line || (delta === 1 && !canAddConfiguration(cart, line.product_id, line.option_ids))) return cart

  const quantity = line.quantity + delta
  if (quantity === 0) return cart.filter(item => item.key !== key)
  return cart.map(item => item.key === key ? { ...item, quantity } : item)
}

export function addConfiguration(cart: CartLine[], product: { id: number; name: string }, optionIds: number[]): CartLine[] {
  if (!canAddConfiguration(cart, product.id, optionIds)) return cart
  const key = configurationKey(product.id, optionIds)
  if (cart.some(item => item.key === key)) return changeLineQuantity(cart, key, 1)

  return [...cart, {
    key,
    product_id: product.id,
    product_name: product.name,
    quantity: 1,
    option_ids: [...optionIds].sort((a, b) => a - b),
  }]
}

export function orderItems(cart: CartLine[]) {
  return cart.map(({ product_id, quantity, option_ids }) => ({ product_id, quantity, option_ids }))
}

export function configuredUnitPrice(
  product: { price_millimes: number; options: readonly { id: number; price_delta_millimes: number }[] },
  selected: readonly number[],
): number {
  return product.options.reduce((total, option) =>
    total + (selected.includes(option.id) ? option.price_delta_millimes : 0), product.price_millimes)
}
