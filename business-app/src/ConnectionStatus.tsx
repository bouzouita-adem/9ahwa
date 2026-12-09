import {useEffect, useState} from 'react'
import type {ReactNode} from 'react'
import type {BusinessLocale} from './i18n'

type State = 'checking' | 'available' | 'unavailable' | 'device-offline'
const statusMessages:Record<BusinessLocale,Record<State,string>>={
  fr:{checking:'Vérification du serveur local…',available:'Serveur local disponible · les opérations restent enregistrées par le serveur.',unavailable:'Serveur RestoFlow indisponible · vérifiez le réseau avant toute nouvelle tentative; vérifiez le statut d’une opération déjà en cours.', 'device-offline':'Appareil hors réseau · aucune commande ou opération financière n’est mise en attente hors ligne.'},
  en:{checking:'Checking the local server…',available:'Local server is available · operations are recorded by the server.',unavailable:'RestoFlow is unavailable · check the network before retrying; verify the status of any operation already in progress.','device-offline':'Device is offline · orders and financial operations are not queued for offline submission.'},
  ar:{checking:'جارٍ التحقق من الخادم المحلي…',available:'الخادم المحلي متاح · يسجل الخادم العمليات كالمعتاد.',unavailable:'خدمة ريستو فلو غير متاحة · تحقق من الشبكة قبل إعادة المحاولة، وتحقق من حالة أي عملية قيد التنفيذ.','device-offline':'الجهاز غير متصل · لا توضع الطلبات أو العمليات المالية في قائمة انتظار دون اتصال.'},
}

function currentLocale():BusinessLocale{
  try{const saved=localStorage.getItem('restoflow-business-locale');if(saved==='fr'||saved==='en'||saved==='ar')return saved}catch{/* Use the document or browser language if storage is unavailable. */}
  const language=document.documentElement.lang.toLowerCase()||navigator.language.toLowerCase()
  return language.startsWith('ar')?'ar':language.startsWith('en')?'en':'fr'
}

export default function ConnectionStatus({children}: {children: ReactNode}) {
  const [state, setState] = useState<State>('checking')
  const [locale, setLocale] = useState<BusinessLocale>(currentLocale)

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
  const message = statusMessages[locale][state]

  return <>
    <aside role="status" aria-live="polite" style={{
      position: 'sticky', top: 0, zIndex: 1000, padding: '7px 14px', textAlign: 'center',
      fontSize: 13, background: offline ? '#fff4d6' : '#edf6ef',
      color: offline ? '#744d00' : '#28593a', borderBottom: '1px solid #d9e2da',
    }}>{message}</aside>
    {children}
  </>
}
