import {useEffect, useState} from 'react'
import type {FormEvent} from 'react'
import {api, errorText} from './api'
import Subscriptions from './Subscriptions'
import GroupsAdmin from './GroupsAdmin'
import CentralCatalogAdmin from './CentralCatalogAdmin'

type Restaurant={id:number;name:string;slug:string;active:boolean|number;created_at:string}
export default function App(){
 const [token,setToken]=useState('');const [restaurants,setRestaurants]=useState<Restaurant[]>([])
 const [error,setError]=useState('');const [info,setInfo]=useState('');const [busy,setBusy]=useState(false)
 const [view,setView]=useState<'overview'|'subscriptions'|'groups'|'catalog'>('overview')
 async function load(t=token){try{setRestaurants(await api<Restaurant[]>('/admin/restaurants','GET',undefined,t))}catch(e){setError(errorText(e))}}
 useEffect(()=>{if(!token)return;let live=true;api<Restaurant[]>('/admin/restaurants','GET',undefined,token).then(d=>{if(live)setRestaurants(d)}).catch(e=>{if(live)setError(errorText(e))});return()=>{live=false}},[token])
 async function login(e:FormEvent<HTMLFormElement>){e.preventDefault();const f=new FormData(e.currentTarget);setError('');setBusy(true);try{const d=await api<{token:string}>('/login/admin','POST',{email:f.get('email'),password:f.get('password')});setToken(d.token)}catch(e){setError(errorText(e))}finally{setBusy(false)}}
 async function create(e:FormEvent<HTMLFormElement>){e.preventDefault();const form=e.currentTarget;const f=new FormData(form);setBusy(true);setError('');setInfo('');try{await api('/admin/restaurants','POST',Object.fromEntries(f),token);form.reset();setInfo('Restaurant et compte patron créés.');await load()}catch(e){setError(errorText(e))}finally{setBusy(false)}}
 async function toggle(r:Restaurant){setBusy(true);setError('');try{await api('/admin/restaurants/'+r.id,'PATCH',{active:!r.active},token);await load()}catch(e){setError(errorText(e))}finally{setBusy(false)}}
 async function logout(){try{await api('/logout','POST',undefined,token)}catch{/* discard token locally */}setToken('');setRestaurants([]);setError('');setInfo('')}
 if(!token)return <main className="shell"><section className="panel login"><div className="eyebrow">RestoFlow · Administration privée</div><h1>Super Admin</h1><p>Gestion de la plateforme SaaS.</p>{error&&<div className="error">{error}</div>}<form className="stack" onSubmit={login}><label>Email</label><input name="email" type="email" autoComplete="username" required/><label>Mot de passe</label><input name="password" type="password" autoComplete="current-password" required/><button disabled={busy}>Connexion administrateur</button></form></section></main>
 return <main className="shell">
  <header className="top"><div><div className="eyebrow">RestoFlow · Super Admin</div><h1>{view==='overview'?'Vue d’ensemble':view==='subscriptions'?'Abonnements SaaS':view==='groups'?'Groupes d’établissements':'Catalogue central'}</h1><p>Administration manuelle de la plateforme; aucun prestataire de paiement n’est connecté.</p></div><button className="secondary" onClick={logout}>Déconnexion</button></header>
  {error&&<div className="error" role="alert">{error}</div>}{info&&<div className="success">{info}</div>}
  <nav className="tabs"><button className={view==='overview'?'active':''} onClick={()=>setView('overview')}>Établissements</button><button className={view==='subscriptions'?'active':''} onClick={()=>setView('subscriptions')}>Forfaits & abonnements</button><button className={view==='groups'?'active':''} onClick={()=>setView('groups')}>Groupes & rapports</button><button className={view==='catalog'?'active':''} onClick={()=>setView('catalog')}>Catalogue central</button></nav>
  {view==='subscriptions'?<Subscriptions token={token}/>:view==='groups'?<GroupsAdmin token={token}/>:view==='catalog'?<CentralCatalogAdmin token={token}/>:<>
   <div className="grid"><section className="panel"><small>Établissements</small><div className="metric">{restaurants.length}</div></section><section className="panel"><small>Actifs</small><div className="metric">{restaurants.filter(r=>Boolean(r.active)).length}</div></section><section className="panel"><small>Désactivés</small><div className="metric">{restaurants.filter(r=>!r.active).length}</div></section></div>
   <div className="split"><section className="panel"><h2>Créer un établissement</h2><form className="stack" onSubmit={create}><label>Nom</label><input name="name" required maxLength={100}/><label>Identifiant URL (slug)</label><input name="slug" required pattern="[A-Za-z0-9_-]+" maxLength={80}/><label>Email du patron</label><input name="email" required type="email"/><label>Mot de passe initial (12 caractères minimum)</label><input name="password" required type="password" minLength={12} maxLength={128} autoComplete="new-password"/><button disabled={busy}>Créer restaurant et compte</button></form></section>
    <section className="panel"><div className="row"><h2>Restaurants</h2><button className="secondary" onClick={()=>void load()}>Actualiser</button></div>{restaurants.map(r=><div className="row line" key={r.id}><div><strong>{r.name}</strong><p>{r.slug} · {r.active?'Actif':'Désactivé'}</p></div><button className={r.active?'danger':'secondary'} disabled={busy} onClick={()=>{if(!r.active||window.confirm('Désactiver ce restaurant ?'))void toggle(r)}}>{r.active?'Désactiver':'Activer'}</button></div>)}</section>
   </div>
  </>}
 </main>
}
