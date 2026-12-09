import {createContext,useContext} from 'react'
import type {BusinessLocale} from './i18n'

export type LocaleVars=Record<string,string|number>
export type LocaleContextValue={locale:BusinessLocale;setLocale:(locale:BusinessLocale)=>void;t:(key:string,values?:LocaleVars)=>string}
export const BusinessLocaleContext=createContext<LocaleContextValue|null>(null)

export function useBusinessLocale(){
 const value=useContext(BusinessLocaleContext)
 if(!value)throw new Error('BusinessLocaleProvider is missing')
 return value
}
