import {useEffect,useState} from 'react'
import {api,errorText,money} from './api'
import {useBusinessLocale} from './locale-context'

type Event={id:number;event_type:string;subject_type:string|null;subject_id:number|null;subject_name:string|null;amount_millimes:number|null;details:Record<string,unknown>;created_at:string;actor_name:string;approver_name:string|null}
type Page={data:Event[];current_page:number;last_page:number}
const labels:Record<string,string>={
 cash_movement:'eventCash',payment_recorded:'eventPayment',
 business_day_closed:'eventClosed',approval_pin_set:'eventPin',
 employee_role_changed:'eventRole',approval_policy_changed:'eventPolicy',
 employee_status_changed:'eventEmployee',closing_cutoff_changed:'eventCutoff',
 manager_invitation_created:'eventInviteCreated',manager_invitation_accepted:'eventInviteAccepted',
 manager_activated:'eventManager',pack05_financial_activated:'eventPack05',
 table_session_transferred:'eventTableTransferred',table_sessions_merged:'eventTablesMerged',
}
const movementLabels:Record<string,string>={deposit:'deposit',expense:'expense',withdrawal:'withdrawal',transfer:'transfer'}
const roleLabels:Record<string,string>={owner:'role_owner',manager:'role_manager',cashier:'role_cashier',waiter:'role_waiter',kitchen:'role_kitchen',bar:'role_bar'}
type Translator=(key:string,values?:Record<string,string|number>)=>string
function roleName(role:unknown,t:Translator):string{
 const value=typeof role==='string'?role:''
 return roleLabels[value]?t(roleLabels[value]):value
}
function description(event:Event,t:Translator,locale:'fr'|'en'|'ar'):string{
 const d=event.details
 switch(event.event_type){
  case 'cash_movement':return `${t(movementLabels[String(d.kind)]??'eventCash')}${d.category?` · ${t(String(d.category))}`:''}${event.subject_id?` · ${t('reference',{id:event.subject_id})}`:''}`
  case 'payment_recorded':{
   const context=d.takeaway_pickup_number?t('pickupRef',{id:String(d.takeaway_pickup_number)}):d.table_id?t('tableRef',{id:String(d.table_id)}):''
   return [context,d.method==='cash'?t('paymentCash'):t('paymentCard'),event.subject_id?t('reference',{id:event.subject_id}):''].filter(Boolean).join(' · ')
  }
  case 'business_day_closed':return `${String(d.business_date??'')} · ${d.has_discrepancy?t('discrepancy'):t('noDiscrepancy')}`
  case 'approval_pin_set':return event.subject_name??t('employee',{id:String(event.subject_id??'')})
  case 'employee_role_changed':return `${event.subject_name??t('employee',{id:String(d.employee_id??'')})} · ${roleName(d.from_role,t)||t('newRole')} → ${roleName(d.to_role,t)}`
  case 'employee_status_changed':return `${event.subject_name??t('employee',{id:String(d.employee_id??'')})} · ${d.is_active?t('enabled'):t('disabled')}`
  case 'approval_policy_changed':return `${money(Number(d.from_threshold_millimes??0),locale)} → ${money(Number(d.to_threshold_millimes??0),locale)}`
  case 'closing_cutoff_changed':return `${String(d.from??'')} → ${String(d.to??'')}`
  case 'manager_invitation_created':return `#${String(d.invitation_id??event.subject_id??'')} · ${String(d.expires_at??'')}`
  case 'manager_invitation_accepted':case 'manager_activated':return event.subject_name??t('employee',{id:String(d.manager_user_id??event.subject_id??'')})
  case 'pack05_financial_activated':return `#${String(d.restaurant_id??event.subject_id??'')}`
  case 'table_session_transferred':case 'table_sessions_merged':return `${t('tableRef',{id:String(d.source_table_id??'')})} → ${t('tableRef',{id:String(d.destination_table_id??'')})} · ${t('sessionMoveCounts',{orders:Number(d.affected_orders??0),payments:Number(d.affected_payments??0),requests:Number(d.affected_service_requests??0)})} · ${t('sessionMoveDue',{amount:money(Number(d.outstanding_millimes??0),locale)})}`
  default:return event.subject_id?t('reference',{id:event.subject_id}):''
 }
}

export default function FinancialAuditView({token,active=true}:{token:string;active?:boolean}){
 const {locale,t}=useBusinessLocale()
 const [page,setPage]=useState(1)
 const [result,setResult]=useState<Page|null>(null)
 const [error,setError]=useState('')
 useEffect(()=>{
  if(!active)return
  let live=true
  api<Page>(`/business/audit?page=${page}`,'GET',undefined,token)
   .then(value=>{if(live)setResult(value)})
   .catch(e=>{if(live)setError(errorText(e))})
  return()=>{live=false}
 },[active,page,token])
 return <section className="panel stack">
  <div><h2>{t('financialAuditTitle')}</h2><p>{t('financialAuditDescription')}</p></div>
  {error&&<div className="error" role="alert">{error}</div>}
  {!result&&!error&&<p>{t('loadingAudit')}</p>}
  {result?.data.map(event=><article className="line" key={event.id}>
   <div className="row"><strong>{t(labels[event.event_type]??event.event_type)}</strong>{event.amount_millimes!==null&&<strong>{money(event.amount_millimes,locale)}</strong>}</div>
   {description(event,t,locale)&&<p>{description(event,t,locale)}</p>}
   <small>{t('by')} {event.actor_name}{event.approver_name? ` · ${t('approvedBy')} ${event.approver_name}`:''} · {new Date(event.created_at).toLocaleString(locale==='fr'?'fr-TN':locale==='ar'?'ar-TN':'en-GB')}</small>
  </article>)}
  {result&&<div className="row">
   <button className="secondary" disabled={page<=1} onClick={()=>setPage(value=>value-1)}>{t('previous')}</button>
   <small>{t('page',{current:result.current_page,last:result.last_page})}</small>
   <button className="secondary" disabled={page>=result.last_page} onClick={()=>setPage(value=>value+1)}>{t('next')}</button>
  </div>}
 </section>
}
