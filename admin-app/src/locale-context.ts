import {createContext,useContext} from 'react'
import type {AdminLocale} from './admin-locale'
export type AdminLocaleContextValue={locale:AdminLocale;setLocale:(locale:AdminLocale)=>void;t:(key:string)=>string}
export const AdminLocaleContext=createContext<AdminLocaleContextValue|null>(null)
export function useAdminLocale(){const value=useContext(AdminLocaleContext);if(!value)throw new Error('AdminLocaleProvider is missing');return value}
