import {useEffect, useState} from 'react'
import type {FormEvent} from 'react'
import {api, errorText, money} from './api'

type Restaurant={id:number;name:string;slug:string;active:boolean|number}
type Member=Restaurant
type Group={id:number;name:string;slug:string;member_count:number;members:Member[]}
type MethodTotal={payment_count:number;amount_millimes:number}
type ReportRestaurant={id:number;name:string;slug:string;payment_count:number;amount_millimes:number;methods:Record<string,MethodTotal>}
type Report={group:{id:number;name:string;slug:string};from:string;to:string;basis:'recorded_payments';payment_count:number;amount_millimes:number;restaurants:ReportRestaurant[]}
const methodNames:Record<string,string>={cash:'Espèces',card_terminal:'Terminal',other:'Autre'}

function GroupCard({group,restaurants,token,onSaved}:{group:Group;restaurants:Restaurant[];token:string;onSaved:()=>void}){
 const [selected,setSelected]=useState<number[]>(group.members.map(member=>member.id))
 const [from,setFrom]=useState('');const [to,setTo]=useState('');const [report,setReport]=useState<Report|null>(null)
 const [error,setError]=useState('');const [busy,setBusy]=useState(false)
 async function saveMembers(){setBusy(true);setError('');try{await api(`/admin/saas/groups/${group.id}/members`,'PUT',{restaurant_ids:selected},token);onSaved()}catch(e){setError(errorText(e))}finally{setBusy(false)}}
 async function loadReport(){setBusy(true);setError('');try{const query=new URLSearchParams();if(from)query.set('from',from);if(to)query.set('to',to);setReport(await api<Report>(`/admin/saas/groups/${group.id}/report${query.size?`?${query}`:''}`,'GET',undefined,token))}catch(e){setError(errorText(e))}finally{setBusy(false)}}
 return <article className="panel stack">
  <header className="row"><div><h3>{group.name}</h3><small>{group.slug} · {group.member_count} établissement(s)</small></div></header>
  <section className="stack" aria-label={`Établissements du groupe ${group.name}`}>
   <strong>Établissements membres</strong>
   {restaurants.length===0?<p>Aucun établissement disponible.</p>:restaurants.map(restaurant=><label className="row line" key={restaurant.id}>
    <span>{restaurant.name} <small>({restaurant.slug}) · {restaurant.active===true||restaurant.active===1?'Actif':'Désactivé'}</small></span>
    <input style={{width:'auto'}} type="checkbox" checked={selected.includes(restaurant.id)} disabled={busy}
      onChange={event=>setSelected(current=>event.target.checked?[...current,restaurant.id]:current.filter(id=>id!==restaurant.id))}/>
   </label>)}
   <div><button disabled={busy} onClick={()=>void saveMembers()}>Enregistrer les membres</button></div>
  </section>
  <section className="stack">
   <strong>Rapport de paiements enregistrés</strong>
   <p>Sommes des paiements enregistrés sur les établissements membres; ce rapport ne représente pas le solde des tiroirs ni les dépenses.</p>
   <div className="two"><label>Du<input type="date" value={from} onChange={event=>setFrom(event.target.value)}/></label><label>Au<input type="date" value={to} onChange={event=>setTo(event.target.value)}/></label></div>
   <div><button className="secondary" disabled={busy} onClick={()=>void loadReport()}>Afficher le rapport</button></div>
   {report&&<div className="stack" aria-live="polite">
    <div className="grid"><div className="panel"><small>Paiements enregistrés</small><div className="metric">{report.payment_count}</div></div><div className="panel"><small>Montant total</small><div className="metric">{money(report.amount_millimes)}</div></div></div>
    {report.restaurants.map(row=><section className="line" key={row.id}><div className="row"><strong>{row.name}</strong><span>{row.payment_count} paiement(s) · {money(row.amount_millimes)}</span></div>
     <ul>{Object.entries(row.methods).map(([method,total])=><li key={method}>{methodNames[method]??method}: {total.payment_count} · {money(total.amount_millimes)}</li>)}</ul>
    </section>)}
   </div>}
  </section>
  {error&&<div className="error" role="alert">{error}</div>}
 </article>
}

export default function GroupsAdmin({token}:{token:string}){
 const [groups,setGroups]=useState<Group[]>([]);const [restaurants,setRestaurants]=useState<Restaurant[]>([])
 const [error,setError]=useState('');const [busy,setBusy]=useState(false)
 async function refresh(){setError('');try{const [groupRows,restaurantRows]=await Promise.all([api<Group[]>('/admin/saas/groups','GET',undefined,token),api<Restaurant[]>('/admin/restaurants','GET',undefined,token)]);setGroups(groupRows);setRestaurants(restaurantRows)}catch(e){setError(errorText(e))}}
 useEffect(()=>{let live=true;Promise.all([api<Group[]>('/admin/saas/groups','GET',undefined,token),api<Restaurant[]>('/admin/restaurants','GET',undefined,token)]).then(([groupRows,restaurantRows])=>{if(live){setGroups(groupRows);setRestaurants(restaurantRows)}}).catch(e=>{if(live)setError(errorText(e))});return()=>{live=false}},[token])
 async function createGroup(event:FormEvent<HTMLFormElement>){event.preventDefault();const form=event.currentTarget;const data=new FormData(form);setBusy(true);setError('');try{await api('/admin/saas/groups','POST',{name:data.get('name'),slug:data.get('slug')},token);form.reset();await refresh()}catch(e){setError(errorText(e))}finally{setBusy(false)}}
 return <section className="stack">
  <header className="row"><div><h2>Groupes d’établissements</h2><p>Gestion de rattachement SaaS et agrégats de paiements enregistrés.</p></div><button className="secondary" onClick={()=>void refresh()}>Actualiser</button></header>
  {error&&<div className="error" role="alert">{error}</div>}
  <form className="panel stack" onSubmit={createGroup}><h3>Créer un groupe</h3><div className="two"><label>Nom<input name="name" required maxLength={120}/></label><label>Identifiant<input name="slug" required maxLength={80} pattern="[A-Za-z0-9_-]+"/></label></div><div><button disabled={busy}>Créer le groupe</button></div></form>
  {groups.length===0?<div className="panel">Aucun groupe configuré.</div>:groups.map(group=><GroupCard key={`${group.id}:${group.members.map(member=>member.id).join(',')}`} group={group} restaurants={restaurants} token={token} onSaved={()=>void refresh()}/>)}
 </section>
}
