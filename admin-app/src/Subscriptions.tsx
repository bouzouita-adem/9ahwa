import {useEffect, useState, useRef} from 'react'
import type {FormEvent} from 'react'
import {api, errorText, money} from './api'

type Flags = Record<string, boolean>
type Plan = {id:number;slug:string;name:string;description:string|null;base_price_millimes:number|null;feature_flags:Flags;active:boolean|number}
type Restaurant = {
 id:number;name:string;slug:string;active:boolean|number;created_at:string;branch_count:number
 subscription_id:number|null;subscription_status:string|null;trial_ends_at:string|null;period_starts_at:string|null;period_ends_at:string|null;feature_overrides:Flags|null
 custom_price_millimes:number|null;plan_name:string|null;plan_slug:string|null;base_price_millimes:number|null
}
type Snapshot = {status_counts:Record<string,number>;restaurants:Restaurant[];feature_keys:string[]}
type Event = {id:number;target_type:string;event_type:string;created_at:string;actor_name:string|null}

const features:Record<string,string>={multi_branch:'Multi-succursale',thermal_printing:'Impression thermique',advanced_reporting:'Rapports avancés',offline_sync:'Synchronisation hors ligne',reservations:'Réservations',loyalty:'Fidélité',central_catalog:'Catalogue central',group_reporting:'Rapports de groupe'}
const statuses:Record<string,string>={trial:'Essai',active:'Actif',past_due:'Impayé',suspended:'Suspendu',cancelled:'Résilié',expired:'Expiré'}
const dateValue=(value:string|null)=>value?value.replace(' ','T').slice(0,16):''

function PlanEditor({plan,token,onSaved}:{plan:Plan;token:string;onSaved:()=>void}){
 const [draft,setDraft]=useState<Plan>(plan);const [error,setError]=useState('');const [busy,setBusy]=useState(false)
 function update<K extends keyof Plan>(key:K,value:Plan[K]){setDraft(current=>({...current,[key]:value}))}
 async function save(e:FormEvent<HTMLFormElement>){e.preventDefault();setBusy(true);setError('');try{await api(`/admin/saas/plans/${plan.id}`,'PATCH',{...draft,active:draft.active===true||draft.active===1,base_price_millimes:draft.base_price_millimes==null?null:Number(draft.base_price_millimes)},token);onSaved()}catch(e){setError(errorText(e))}finally{setBusy(false)}}
 return <form className="panel stack" onSubmit={save}>
  <div className="row"><h3>{plan.name} <small>({plan.slug})</small></h3><span className="pill">{draft.active===true||draft.active===1?'Disponible':'Désactivé'}</span></div>
  <div className="two"><label>Nom<input value={draft.name} required maxLength={80} onChange={e=>update('name',e.target.value)}/></label><label>Slug<input value={draft.slug} required maxLength={40} pattern="[A-Za-z0-9_-]+" onChange={e=>update('slug',e.target.value)}/></label></div>
  <label>Description<input value={draft.description??''} maxLength={255} onChange={e=>update('description',e.target.value||null)}/></label>
  <label>Tarif mensuel de base (millimes; vide = à définir)<input type="number" min="0" step="1" value={draft.base_price_millimes??''} onChange={e=>update('base_price_millimes',e.target.value===''?null:Number(e.target.value))}/></label>
  <div className="two">{Object.entries(features).map(([key,label])=><label className="row" key={key}>{label}<input style={{width:'auto'}} type="checkbox" checked={draft.feature_flags[key]===true} onChange={e=>update('feature_flags',{...draft.feature_flags,[key]:e.target.checked})}/></label>)}</div>
  <label className="row">Plan attribuable<input style={{width:'auto'}} type="checkbox" checked={draft.active===true||draft.active===1} onChange={e=>update('active',e.target.checked)}/></label>
  {error&&<div className="error" role="alert">{error}</div>}<button disabled={busy}>Enregistrer le plan</button>
 </form>
}

function SubscriptionEditor({restaurant,plans,featureKeys,token,onSaved}:{restaurant:Restaurant;plans:Plan[];featureKeys:string[];token:string;onSaved:()=>void}){
 const [planId,setPlanId]=useState(String(restaurant.plan_slug?plans.find(p=>p.slug===restaurant.plan_slug)?.id??'':''))
 const [status,setStatus]=useState(restaurant.subscription_status??'trial')
 const [customPrice,setCustomPrice]=useState(restaurant.custom_price_millimes==null?'':String(restaurant.custom_price_millimes))
 const [trialEnd,setTrialEnd]=useState(dateValue(restaurant.trial_ends_at));const [periodStart,setPeriodStart]=useState(dateValue(restaurant.period_starts_at))
 const [periodEnd,setPeriodEnd]=useState(dateValue(restaurant.period_ends_at));const [overrides,setOverrides]=useState<Record<string,string>>(()=>Object.fromEntries(Object.entries(restaurant.feature_overrides??{}).map(([key,value])=>[key,value?'enabled':'disabled'])))
 const [events,setEvents]=useState<Event[]|null>(null);const [error,setError]=useState('');const [notice,setNotice]=useState('');const [busy,setBusy]=useState(false)
 const pending=useRef<{fingerprint:string;requestId:string}|null>(null)
 async function save(e:FormEvent<HTMLFormElement>){
  e.preventDefault();setBusy(true);setError('');setNotice('')
  const feature_overrides=Object.fromEntries(Object.entries(overrides).filter(([,value])=>value!=='inherit').map(([key,value])=>[key,value==='enabled']))
  const payload={plan_id:planId?Number(planId):null,custom_price_millimes:customPrice===''?null:Number(customPrice),feature_overrides,status,
   trial_ends_at:trialEnd||null,period_starts_at:periodStart||null,period_ends_at:periodEnd||null}
  const fingerprint=JSON.stringify(payload);const requestId=pending.current?.fingerprint===fingerprint?pending.current.requestId:crypto.randomUUID()
  pending.current={fingerprint,requestId}
  try{const result=await api<{duplicate:boolean}>(`/admin/saas/restaurants/${restaurant.id}/subscription`,'PUT',{...payload,request_id:requestId},token);pending.current=null;setNotice(result.duplicate?'Demande déjà enregistrée.':'Abonnement enregistré et audité.');onSaved()}
  catch(e){setError(errorText(e))}finally{setBusy(false)}
 }
 async function loadEvents(){setError('');try{setEvents(await api<Event[]>(`/admin/saas/restaurants/${restaurant.id}/events`,'GET',undefined,token))}catch(e){setError(errorText(e))}}
 const currentPrice=restaurant.custom_price_millimes??restaurant.base_price_millimes
 return <details className="panel">
  <summary className="row"><strong>{restaurant.name}</strong><span className="pill">{restaurant.subscription_status?statuses[restaurant.subscription_status]??restaurant.subscription_status:'Sans abonnement · accès actuel conservé'}</span><small>{restaurant.branch_count} succursale(s) · {restaurant.plan_name??'aucun forfait'} · {currentPrice==null?'tarif à définir':money(currentPrice)+'/mois'}</small></summary>
  <form className="stack" onSubmit={save} style={{marginTop:16}}>
   <div className="two"><label>Forfait<select value={planId} onChange={e=>setPlanId(e.target.value)}><option value="">Aucun forfait</option>{plans.filter(p=>Boolean(p.active)||p.id===Number(planId)).map(p=><option key={p.id} value={p.id}>{p.name} · {p.slug}</option>)}</select></label>
    <label>État<select value={status} onChange={e=>setStatus(e.target.value)}>{Object.entries(statuses).map(([key,label])=><option key={key} value={key}>{label}</option>)}</select></label></div>
   <label>Tarif personnalisé mensuel (millimes; vide = tarif du forfait)<input type="number" min="0" step="1" value={customPrice} onChange={e=>setCustomPrice(e.target.value)}/></label>
   <div className="two"><label>Fin de l’essai<input type="datetime-local" value={trialEnd} onChange={e=>setTrialEnd(e.target.value)}/></label><label>Début de période<input type="datetime-local" value={periodStart} onChange={e=>setPeriodStart(e.target.value)}/></label><label>Fin de période / licence<input type="datetime-local" value={periodEnd} onChange={e=>setPeriodEnd(e.target.value)}/></label></div>
   <h3>Dérogations de fonctions <small>— héritage du forfait par défaut</small></h3>
   <div className="two">{featureKeys.map(key=><label key={key}>{features[key]??key}<select value={overrides[key]??'inherit'} onChange={e=>setOverrides(current=>({...current,[key]:e.target.value}))}><option value="inherit">Hériter du forfait</option><option value="enabled">Activer</option><option value="disabled">Désactiver</option></select></label>)}</div>
   <p>Les changements d’état ou d’accès sont enregistrés dans le journal Super Admin. Aucun paiement n’est traité ici.</p>
   {error&&<div className="error" role="alert">{error}</div>}{notice&&<div className="success" role="status">{notice}</div>}
   <div className="row"><button disabled={busy}>Enregistrer l’abonnement</button><button type="button" className="secondary" onClick={()=>void loadEvents()}>Voir le journal</button></div>
   {events&&<ol>{events.map(event=><li key={event.id}>{event.event_type} · {event.actor_name??'Système'} · {new Date(event.created_at).toLocaleString('fr-TN')}</li>)}</ol>}
  </form>
 </details>
}

export default function Subscriptions({token}:{token:string}){
 const [snapshot,setSnapshot]=useState<Snapshot|null>(null);const [plans,setPlans]=useState<Plan[]>([]);const [error,setError]=useState('');const [busy,setBusy]=useState(false)
 async function refresh(){setError('');try{const [dashboard,planRows]=await Promise.all([api<Snapshot>('/admin/saas/dashboard','GET',undefined,token),api<Plan[]>('/admin/saas/plans','GET',undefined,token)]);setSnapshot(dashboard);setPlans(planRows)}catch(e){setError(errorText(e))}}
 useEffect(()=>{let live=true;Promise.all([api<Snapshot>('/admin/saas/dashboard','GET',undefined,token),api<Plan[]>('/admin/saas/plans','GET',undefined,token)]).then(([dashboard,planRows])=>{if(live){setSnapshot(dashboard);setPlans(planRows)}}).catch(e=>{if(live)setError(errorText(e))});return()=>{live=false}},[token])
 async function createPlan(e:FormEvent<HTMLFormElement>){e.preventDefault();const form=e.currentTarget;const data=new FormData(form);const feature_flags=Object.fromEntries(Object.keys(features).map(key=>[key,data.get(`feature-${key}`)==='on']));setBusy(true);setError('');try{await api('/admin/saas/plans','POST',{name:data.get('name'),slug:data.get('slug'),description:data.get('description')||null,base_price_millimes:data.get('price')?Number(data.get('price')):null,feature_flags,active:true},token);form.reset();await refresh()}catch(e){setError(errorText(e))}finally{setBusy(false)}}
 if(!snapshot)return <section className="panel">{error||'Chargement de la gestion SaaS…'}</section>
 return <section className="stack">
  <header className="row"><div><h2>Forfaits et abonnements</h2><p>Tarifs configurables manuellement; aucun paiement automatique ni engagement n’est créé.</p></div><button type="button" className="secondary" onClick={()=>void refresh()}>Actualiser</button></header>
  {error&&<div className="error" role="alert">{error}</div>}
  <div className="grid">{Object.entries(snapshot.status_counts).map(([key,count])=><article className="panel" key={key}><small>{key==='legacy'?'Sans abonnement attribué':statuses[key]??key}</small><div className="metric">{count}</div></article>)}</div>
  <details className="panel"><summary><strong>Créer un forfait</strong></summary><form className="stack" onSubmit={createPlan} style={{marginTop:16}}><div className="two"><label>Nom<input name="name" required maxLength={80}/></label><label>Identifiant<input name="slug" required maxLength={40} pattern="[A-Za-z0-9_-]+"/></label></div><label>Description<input name="description" maxLength={255}/></label><label>Tarif mensuel en millimes (facultatif)<input name="price" type="number" min="0" step="1"/></label><div className="two">{Object.entries(features).map(([key,label])=><label className="row" key={key}>{label}<input name={`feature-${key}`} style={{width:'auto'}} type="checkbox"/></label>)}</div><button disabled={busy}>Créer le forfait</button></form></details>
  <h3>Catalogue des forfaits</h3>{plans.map(plan=><PlanEditor key={`${plan.id}:${plan.name}:${plan.slug}:${plan.base_price_millimes}:${JSON.stringify(plan.feature_flags)}:${plan.active}`} plan={plan} token={token} onSaved={()=>void refresh()}/>)}
  <h3>Établissements</h3>{snapshot.restaurants.map(restaurant=><SubscriptionEditor key={`${restaurant.id}:${restaurant.subscription_id}:${restaurant.subscription_status}:${restaurant.plan_slug}:${restaurant.custom_price_millimes}:${restaurant.trial_ends_at}:${restaurant.period_ends_at}:${JSON.stringify(restaurant.feature_overrides)}`} restaurant={restaurant} plans={plans} featureKeys={snapshot.feature_keys} token={token} onSaved={()=>void refresh()}/>)}
 </section>
}
