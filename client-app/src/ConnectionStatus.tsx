import {useEffect, useState} from 'react'
import type {ReactNode} from 'react'
import {initialLocale, translate} from './i18n'
import type {Locale} from './i18n'

type State = 'checking' | 'available' | 'unavailable' | 'device-offline'

export default function ConnectionStatus({children}: {children: ReactNode}) {
  const [state, setState] = useState<State>('checking')
  const [locale, setLocale] = useState<Locale>(initialLocale)

  useEffect(() => {
    const syncLocale = () => {
      const value = document.documentElement.lang
      if (value === 'fr' || value === 'en' || value === 'ar') setLocale(value)
    }
    const observer = new MutationObserver(syncLocale)
    observer.observe(document.documentElement, {attributes: true, attributeFilter: ['lang']})
    return () => observer.disconnect()
  }, [])

  useEffect(() => {
    let disposed = false
    let controller: AbortController | null = null
    let probeId = 0

    const probe = async () => {
      if (!navigator.onLine) {
        probeId++
        controller?.abort()
        setState('device-offline')
        return
      }

      controller?.abort()
      const currentProbe = ++probeId
      const currentController = new AbortController()
      controller = currentController
      const timeout = window.setTimeout(() => currentController.abort(), 5000)
      try {
        const response = await fetch('/api/health', {
          method: 'GET', cache: 'no-store', credentials: 'same-origin',
          headers: {Accept: 'application/json'}, signal: currentController.signal,
        })
        const body = response.ok ? await response.json() as {status?: string} : null
        if (!disposed && currentProbe === probeId) setState(body?.status === 'ok' ? 'available' : 'unavailable')
      } catch {
        if (!disposed && currentProbe === probeId) setState(navigator.onLine ? 'unavailable' : 'device-offline')
      } finally {
        window.clearTimeout(timeout)
      }
    }

    const online = () => void probe()
    const offline = () => { probeId++; controller?.abort(); setState('device-offline') }
    void probe()
    const interval = window.setInterval(() => void probe(), 20000)
    window.addEventListener('online', online)
    window.addEventListener('offline', offline)
    return () => {
      disposed = true
      probeId++
      controller?.abort()
      window.clearInterval(interval)
      window.removeEventListener('online', online)
      window.removeEventListener('offline', offline)
    }
  }, [])

  const offline = state === 'unavailable' || state === 'device-offline'
  const message = translate(locale, state === 'available'
    ? 'connectionAvailable'
    : state === 'device-offline'
      ? 'connectionDeviceOffline'
      : state === 'unavailable'
        ? 'connectionUnavailable'
        : 'connectionChecking')

  return <>
    <aside role="status" aria-live="polite" style={{
      position: 'sticky', top: 0, zIndex: 1000, padding: '7px 14px', textAlign: 'center',
      fontSize: 13, background: offline ? '#fff4d6' : '#edf6ef',
      color: offline ? '#744d00' : '#28593a', borderBottom: '1px solid #d9e2da',
    }}>{message}</aside>
    {children}
  </>
}
