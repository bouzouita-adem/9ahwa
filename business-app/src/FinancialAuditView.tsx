import {useEffect,useState} from 'react'
import {api,errorText,money} from './api'

type Event={id:number;event_type:string;subject_type:string|null;subject_id:number|null;subject_name:string|null;amount_millimes:number|null;details:Record<string,unknown>;created_at:string;actor_name:string;approver_name:string|null}
type Page={data:Event[];current_page:number;last_page:number}
const labels:Record<string,string>={
 cash_movement:'Mouvement de caisse',payment_recorded:'Paiement enregistré',
 business_day_closed:'Clôture journalière',approval_pin_set:'PIN manager configuré',
 employee_role_changed:'Permission employé modifiée',approval_policy_changed:'Seuil d’approbation modifié',
 employee_status_changed:'Statut employé modifié',closing_cutoff_changed:'Horaire de clôture modifié',
 manager_invitation_created:'Invitation manager créée',manager_invitation_accepted:'Invitation manager acceptée',
 manager_activated:'Manager activé',pack05_financial_activated:'Pack 05 activé',
}
const movementLabels:Record<string,string>={deposit:'Apport de fonds',expense:'Dépense',withdrawal:'Retrait',transfer:'Transfert'}
function description(event:Event):string{
 const d=event.details
 switch(event.event_type){
  case 'cash_movement':return `${movementLabels[String(d.kind)]??'Mouvement'}${d.category?` · ${String(d.category)}`:''}${event.subject_id?` · Réf. #${event.subject_id}`:''}`
  case 'payment_recorded':{
   const context=d.takeaway_pickup_number?`Retrait #${String(d.takeaway_pickup_number)}`:d.table_id?`Table #${String(d.table_id)}`:''
   return [context,d.method==='cash'?'Espèces':'Terminal bancaire',event.subject_id?`Paiement #${event.subject_id}`:''].filter(Boolean).join(' · ')
  }
  case 'business_day_closed':return `Journée ${String(d.business_date??'')} · ${d.has_discrepancy?'écart déclaré':'sans écart'}`
  case 'approval_pin_set':return `PIN d’approbation configuré${event.subject_name?` pour ${event.subject_name}`:''}`
  case 'employee_role_changed':return `${event.subject_name??`Employé #${String(d.employee_id??'')}`} · ${String(d.from_role??'nouveau')} → ${String(d.to_role??'')}`
  case 'employee_status_changed':return `${event.subject_name??`Employé #${String(d.employee_id??'')}`} · ${d.is_active?'activé':'désactivé'}`
  case 'approval_policy_changed':return `${money(Number(d.from_threshold_millimes??0))} → ${money(Number(d.to_threshold_millimes??0))}`
  case 'closing_cutoff_changed':return `${String(d.from??'')} → ${String(d.to??'')}`
  case 'manager_invitation_created':return `Invitation #${String(d.invitation_id??event.subject_id??'')} · expire ${String(d.expires_at??'')}`
  case 'manager_invitation_accepted':case 'manager_activated':return event.subject_name??`Manager #${String(d.manager_user_id??event.subject_id??'')}`
  case 'pack05_financial_activated':return `Restaurant #${String(d.restaurant_id??event.subject_id??'')} · approbations désormais obligatoires selon le seuil`
  default:return event.subject_id?`Réf. #${event.subject_id}`:''
 }
}

export default function FinancialAuditView({token}:{token:string}){
 const [page,setPage]=useState(1)
 const [result,setResult]=useState<Page|null>(null)
 const [error,setError]=useState('')
 useEffect(()=>{let active=true
  api<Page>(`/business/audit?page=${page}`,'GET',undefined,token)
   .then(value=>{if(active)setResult(value)})
   .catch(e=>{if(active)setError(errorText(e))})
  return()=>{active=false}
 },[page,token])
 return <section className="panel stack">
  <div><h2>Journal financier</h2><p>Historique en lecture seule des opérations et autorisations financières.</p></div>
  {error&&<div className="error" role="alert">{error}</div>}
  {!result&&!error&&<p>Chargement du journal…</p>}
  {result?.data.map(event=><article className="line" key={event.id}>
   <div className="row"><strong>{labels[event.event_type]??event.event_type}</strong>{event.amount_millimes!==null&&<strong>{money(event.amount_millimes)}</strong>}</div>
   {description(event)&&<p>{description(event)}</p>}
   <small>Par {event.actor_name}{event.approver_name? ` · Approuvé par ${event.approver_name}`:''} · {new Date(event.created_at).toLocaleString('fr-TN')}</small>
  </article>)}
  {result&&<div className="row">
   <button className="secondary" disabled={page<=1} onClick={()=>setPage(value=>value-1)}>Précédent</button>
   <small>Page {result.current_page} sur {result.last_page}</small>
   <button className="secondary" disabled={page>=result.last_page} onClick={()=>setPage(value=>value+1)}>Suivant</button>
  </div>}
 </section>
}
