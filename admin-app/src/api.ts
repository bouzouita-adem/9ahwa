import type {AdminLocale} from './admin-locale'

export async function api<T>(path:string, method='GET', data?:unknown, token?:string):Promise<T>{
  const res=await fetch('/api'+path,{method,cache:'no-store',headers:{Accept:'application/json','Content-Type':'application/json',...(token?{Authorization:'Bearer '+token}:{})},...(data!==undefined?{body:JSON.stringify(data)}:{})})
  if(!res.ok){let body:{message?:string;errors?:Record<string,string[]>}={};try{body=await res.json()}catch{/* non-JSON */}throw new Error(Object.values(body.errors??{}).flat().join(' · ')||body.message||`Erreur HTTP ${res.status}`)}
  return (res.status===204?undefined:await res.json()) as T
}
export { secureUuidV4 } from './secureUuid'
export const money=(n:number,locale:AdminLocale='fr')=>new Intl.NumberFormat(locale==='ar'?'ar-TN':locale==='en'?'en-TN':'fr-TN',{minimumFractionDigits:3,maximumFractionDigits:3}).format(n/1000)+' DT'
export const errorText=(e:unknown)=>e instanceof Error?e.message:String(e)
export const statusLabel:Record<string,string>={pending:'En attente',accepted:'Acceptée',preparing:'En préparation',ready:'Prête',served:'Servie',rejected:'Refusée'}
