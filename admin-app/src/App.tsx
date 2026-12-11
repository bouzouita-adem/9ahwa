import {useEffect, useState} from 'react'
import type {FormEvent} from 'react'
import {api, errorText} from './api'
import Subscriptions from './Subscriptions'
import GroupsAdmin from './GroupsAdmin'
import CentralCatalogAdmin from './CentralCatalogAdmin'
import GroupOwnerSync from './GroupOwnerSync'
import {AdminLocaleProvider,AdminLanguagePicker} from './i18n'
import {useAdminLocale} from './locale-context'

type Restaurant={id:number;name:string;slug:string;active:boolean|number;created_at:string}
const onboardingSubscriptionNotice={
 fr:'Le forfait par défaut configuré est attribué. Aucun essai n’est accordé par défaut; les modules restent désactivés jusqu’à l’attribution de conditions actives. Aucun paiement n’est lancé.',
 en:'The configured default plan is assigned. No trial is granted by default; modules remain disabled until active terms are assigned. No payment is initiated.',
 ar:'يُعيّن الاشتراك الافتراضي المكوّن. لا تُمنح فترة تجريبية افتراضياً؛ تبقى الوحدات معطلة حتى تعيين شروط نشطة. لا تبدأ أي عملية دفع.',
} as const
function AppContent(){
 const {t,locale}=useAdminLocale()
 const [token,setToken]=useState('');const [restaurants,setRestaurants]=useState<Restaurant[]>([])
 const [role,setRole]=useState<string|null>(null)
 const [error,setError]=useState('');const [info,setInfo]=useState('');const [busy,setBusy]=useState(false)
 const [view,setView]=useState<'overview'|'subscriptions'|'groups'|'catalog'>('overview')
 async function load(t=token){try{setRestaurants(await api<Restaurant[]>('/admin/restaurants','GET',undefined,t))}catch(e){setError(errorText(e))}}
 useEffect(()=>{if(!token||role!=='super_admin')return;let live=true;api<Restaurant[]>('/admin/restaurants','GET',undefined,token).then(d=>{if(live)setRestaurants(d)}).catch(e=>{if(live)setError(errorText(e))});return()=>{live=false}},[token,role])
 async function login(e:FormEvent<HTMLFormElement>){e.preventDefault();const f=new FormData(e.currentTarget);setError('');setBusy(true);try{const d=await api<{token:string;user:{role:string}}>('/login/admin','POST',{email:f.get('email'),password:f.get('password')});setToken(d.token);setRole(d.user.role)}catch(e){setError(errorText(e))}finally{setBusy(false)}}
 async function create(e:FormEvent<HTMLFormElement>){e.preventDefault();const form=e.currentTarget;const f=new FormData(form);setBusy(true);setError('');setInfo('');try{await api('/admin/restaurants','POST',Object.fromEntries(f),token);form.reset();setInfo(t('created'));await load()}catch(e){setError(errorText(e))}finally{setBusy(false)}}
 async function toggle(r:Restaurant){setBusy(true);setError('');try{await api('/admin/restaurants/'+r.id,'PATCH',{active:!r.active},token);await load()}catch(e){setError(errorText(e))}finally{setBusy(false)}}
 async function logout(){try{await api('/logout','POST',undefined,token)}catch{/* discard token locally */}setToken('');setRole(null);setRestaurants([]);setError('');setInfo('')}
 if(!token)return <main className="shell"><section className="panel login"><div className="row"><div className="eyebrow">{t('privateAdmin')}</div><AdminLanguagePicker/></div><h1>{t('superAdmin')}</h1><p>{t('platformSubtitle')}</p>{error&&<div className="error">{error}</div>}<form className="stack" onSubmit={login}><label htmlFor="admin-login-email">{t('email')}</label><input id="admin-login-email" name="email" type="email" autoComplete="username" required/><label htmlFor="admin-login-password">{t('password')}</label><input id="admin-login-password" name="password" type="password" autoComplete="current-password" required/><button disabled={busy}>{t('adminLogin')}</button></form></section></main>
 if(role==='group_owner')return <main className="shell">
  <header className="top"><div><div className="eyebrow">{t('privateAdmin')}</div><h1>Group Owner</h1><p>Central branch synchronization and price conflict review.</p></div><div className="row"><AdminLanguagePicker/><button className="secondary" onClick={logout}>{t('logout')}</button></div></header>
  <GroupOwnerSync token={token}/>
 </main>
 if(role!=='super_admin')return <main className="shell"><section className="panel"><h1>Access unavailable</h1><p>Your account does not have a supported administration role.</p><button onClick={logout}>{t('logout')}</button></section></main>
 return <main className="shell">
  <header className="top"><div><div className="eyebrow">{t('privateAdmin')}</div><h1>{t(view)}</h1><p>{t('platformNotice')}</p></div><div className="row"><AdminLanguagePicker/><button className="secondary" onClick={logout}>{t('logout')}</button></div></header>
  {error&&<div className="error" role="alert">{error}</div>}{info&&<div className="success">{info}</div>}
  <nav className="tabs"><button className={view==='overview'?'active':''} onClick={()=>setView('overview')}>{t('restaurants')}</button><button className={view==='subscriptions'?'active':''} onClick={()=>setView('subscriptions')}>{t('plansSubscriptions')}</button><button className={view==='groups'?'active':''} onClick={()=>setView('groups')}>{t('groupsReports')}</button><button className={view==='catalog'?'active':''} onClick={()=>setView('catalog')}>{t('centralCatalog')}</button></nav>
  {view==='subscriptions'?<Subscriptions token={token}/>:view==='groups'?<GroupsAdmin token={token}/>:view==='catalog'?<CentralCatalogAdmin token={token}/>:<>
   <div className="grid"><section className="panel"><small>{t('restaurants')}</small><div className="metric">{restaurants.length}</div></section><section className="panel"><small>{t('active')}</small><div className="metric">{restaurants.filter(r=>Boolean(r.active)).length}</div></section><section className="panel"><small>{t('disabled')}</small><div className="metric">{restaurants.filter(r=>!r.active).length}</div></section></div>
   <div className="split"><section className="panel"><h2>{t('createRestaurant')}</h2><p className="muted" role="note">{onboardingSubscriptionNotice[locale]}</p><form className="stack" onSubmit={create}><label htmlFor="admin-new-restaurant-name">{t('name')}</label><input id="admin-new-restaurant-name" name="name" required maxLength={100}/><label htmlFor="admin-new-restaurant-slug">{t('slug')}</label><input id="admin-new-restaurant-slug" name="slug" required pattern="[A-Za-z0-9_-]+" maxLength={80}/><label htmlFor="admin-new-owner-email">{t('ownerEmail')}</label><input id="admin-new-owner-email" name="email" required type="email"/><label htmlFor="admin-new-owner-password">{t('initialPassword')}</label><input id="admin-new-owner-password" name="password" required type="password" minLength={12} maxLength={128} autoComplete="new-password"/><button disabled={busy}>{t('createRestaurantAccount')}</button></form></section>
    <section className="panel"><div className="row"><h2>{t('restaurants')}</h2><button className="secondary" onClick={()=>void load()}>{t('refresh')}</button></div>{restaurants.map(r=><div className="row line" key={r.id}><div><strong>{r.name}</strong><p>{r.slug} · {r.active?t('activeStatus'):t('disabledStatus')}</p></div><button className={r.active?'danger':'secondary'} disabled={busy} onClick={()=>{if(!r.active||window.confirm(t('deactivateConfirm')))void toggle(r)}}>{r.active?t('deactivate'):t('activate')}</button></div>)}</section>
   </div>
  </>}
 </main>
}

export default function App(){return <AdminLocaleProvider><AppContent/></AdminLocaleProvider>}
