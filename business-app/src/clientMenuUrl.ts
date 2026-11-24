const localClientUrl = 'http://127.0.0.1:5173/'
const configuredUrl = import.meta.env.VITE_CLIENT_APP_URL?.trim()

function httpUrl(address: string): URL | null {
  try {
    const url = new URL(address)
    return ['http:', 'https:'].includes(url.protocol) && !url.username && !url.password ? url : null
  } catch {
    return null
  }
}

export const clientAppUrl = (configuredUrl && httpUrl(configuredUrl)?.href) || localClientUrl

export function menuUrl(address: string, tableToken: string): URL {
  const url = httpUrl(address)
  if (!url) throw new Error('Adresse du menu invalide.')
  url.searchParams.set('t', tableToken)
  return url
}
