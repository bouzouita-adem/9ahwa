import type {Locale} from './i18n'
import {currentApiErrorLocale,safeApiErrorMessage} from './apiErrors'

export class ApiError extends Error{
  readonly status:number
  constructor(message:string,status:number){super(message);this.name='ApiError';this.status=status}
}
export async function api<T>(path:string, method='GET', data?:unknown, token?:string):Promise<T>{
  const body=data!==undefined?JSON.stringify(data):undefined
  const controller=new AbortController()
  const timeout=window.setTimeout(()=>controller.abort(),30000)
  try{
    let res:Response
    try{
      res=await fetch('/api'+path,{method,cache:'no-store',signal:controller.signal,headers:{Accept:'application/json','Content-Type':'application/json',...(token?{Authorization:'Bearer '+token}:{})},...(body!==undefined?{body}:{})})
    }catch(error){
      if(controller.signal.aborted)throw new ApiError('request-timeout',0)
      if(error instanceof TypeError)throw new ApiError('request-network-failure',0)
      throw error
    }
    if(!res.ok){
      if(res.status>=500&&res.status<=599)throw new ApiError(safeApiErrorMessage(res.status,'',currentApiErrorLocale()),res.status)
      let body:{message?:string;errors?:Record<string,string[]>}={};try{body=await res.json()}catch{/* non-JSON */}
      const detail=Object.values(body.errors??{}).flat().join(' · ')||body.message||`Erreur HTTP ${res.status}`
      throw new ApiError(safeApiErrorMessage(res.status,detail,currentApiErrorLocale()),res.status)
    }
    return (res.status===204?undefined:await res.json()) as T
  }catch(error){if(controller.signal.aborted)throw new ApiError('request-timeout',0);throw error}
  finally{window.clearTimeout(timeout)}
}
export { secureUuidV4 } from './secureUuid'
export const money=(n:number,locale:Locale='fr')=>`${new Intl.NumberFormat(locale==='ar'?'ar-TN':locale==='en'?'en-TN':'fr-TN',{minimumFractionDigits:3,maximumFractionDigits:3}).format(n/1000)} ${locale==='ar'?'د.ت':'DT'}`
export const errorText=(e:unknown)=>e instanceof Error?e.message:String(e)
export const statusLabel:Record<string,string>={pending:'En attente',accepted:'Acceptée',preparing:'En préparation',ready:'Prête',served:'Servie',rejected:'Refusée'}
