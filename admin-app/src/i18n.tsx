import {useEffect,useMemo,useState} from 'react'
import type {ReactNode} from 'react'
import {AdminLocaleContext} from './locale-context'
import type {AdminLocaleContextValue} from './locale-context'
import {useAdminLocale} from './locale-context'
import {translateAdmin} from './admin-locale'
import type {AdminLocale} from './admin-locale'

function detectLocale():AdminLocale{
 try{const value=localStorage.getItem('restoflow-admin-locale');if(value==='fr'||value==='en'||value==='ar')return value}catch{/* Locale selection remains available without storage. */}
 const language=typeof navigator==='undefined'?'fr':navigator.language.toLowerCase()
 return language.startsWith('ar')?'ar':language.startsWith('en')?'en':'fr'
}
export function AdminLocaleProvider({children}:{children:ReactNode}){
 const [locale,setLocaleState]=useState<AdminLocale>(detectLocale)
 const setLocale=(value:AdminLocale)=>{setLocaleState(value);try{localStorage.setItem('restoflow-admin-locale',value)}catch{/* Keep the selection for this page view. */}}
 useEffect(()=>{document.documentElement.lang=locale;document.documentElement.dir=locale==='ar'?'rtl':'ltr'},[locale])
 const value=useMemo<AdminLocaleContextValue>(()=>({locale,setLocale,t:(key)=>translateAdmin(locale,key)}),[locale])
 return <AdminLocaleContext.Provider value={value}>{children}</AdminLocaleContext.Provider>
}
export function AdminLanguagePicker(){const context=useAdminLocale();return <label className="language-picker"><span>{context.t('language')}</span><select aria-label={context.t('language')} value={context.locale} onChange={event=>context.setLocale(event.target.value as AdminLocale)}><option value="fr">{context.t('french')}</option><option value="en">{context.t('english')}</option><option value="ar">{context.t('arabic')}</option></select></label>}
