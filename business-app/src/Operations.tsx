import {useEffect,useRef,useState} from 'react'
import type {FormEvent} from 'react'
import {api,errorText,money,statusLabel} from './api'
import CashLedgerView from './CashLedgerView'
import TakeawayView from './TakeawayView'

type Item={id:number;name:string;quantity:number;station:'bar'|'kitchen';prep_status:string;selected_options:{name:string;group_name?:string|null;price_delta_millimes:number}[]}
type Order={id:number;table_name:string;status:string;total_millimes:number;items:Item[]}
type Bill={id:number;name:string;total_millimes:number;paid_millimes:number;due_millimes:number}
type ServiceRequest={id:number;type:'call_server'|'request_bill';table_name:string;created_at:string}
type Snapshot={role:string;restaurant:string;orders:Order[];requests:ServiceRequest[];bills:Bill[];cash_drawers:{id:number;name:string;is_default:boolean}[]}
type Employee={id:number;name:string;email:string;role:string;is_active:boolean|number}
type ManagerInvitation={id:number;user_id:number;name:string;email:string;status:'pending'|'accepted'|'expired'|'revoked';expires_at:string;created_at:string}
type Props={token:string;role:string;onLogout?:()=>void;mode?:'all'|'service'|'cashier'|'employees'}

const label:Record<string,string>={call_server:'Appel serveur',request_bill:"Demande d’addition",kitchen:'Cuisine',bar:'Bar',cash:'Espèces',card_terminal:'TPE confirmé',manager:'Manager'}

export default function Operations({token,role,onLogout,mode='all'}:Props){
 const [data,setData]=useState<Snapshot|null>(null)
 const [employees,setEmployees]=useState<Employee[]>([])
 const [invitations,setInvitations]=useState<ManagerInvitation[]>([])
 const [invitationLink,setInvitationLink]=useState('')
 const [resetTarget,setResetTarget]=useState<Employee|null>(null)
 const [error,setError]=useState('')
 const [notice,setNotice]=useState('')
 const [busy,setBusy]=useState(false)
 const [amounts,setAmounts]=useState<Record<number,string>>({})
 const [methods,setMethods]=useState<Record<number,string>>({})
 const [drawers,setDrawers]=useState<Record<number,number>>({})
 const [orderQuantities,setOrderQuantities]=useState<Record<number,Record<number,string>>>({})
 const pendingPayments=useRef<Record<number,{fingerprint:string;requestId:string}>>({})
 const isOwner=role==='owner'
 const canCash=(isOwner||role==='cashier')&&(mode==='all'||mode==='cashier')
 const canService=(isOwner||role==='waiter'||role==='cashier')&&(mode==='all'||mode==='service')
 const canPrepare=(isOwner||role==='kitchen'||role==='bar')&&(mode==='all'||mode==='service')
 const canWaiter=(isOwner||role==='waiter')&&(mode==='all'||mode==='service')

 async function refresh(){
  try{const d=await api<Snapshot>('/business/operations','GET',undefined,token);setData(d)}
  catch(e){setError(errorText(e))}
 }
 async function refreshEmployees(){
  if(!isOwner||mode!=='employees')return
  try{const [people,invites]=await Promise.all([api<Employee[]>('/business/employees','GET',undefined,token),api<ManagerInvitation[]>('/business/manager-invitations','GET',undefined,token)]);setEmployees(people);setInvitations(invites)}catch(e){setError(errorText(e))}
 }
 useEffect(()=>{let live=true
  const reload=()=>api<Snapshot>('/business/operations','GET',undefined,token).then(d=>{if(live)setData(d)}).catch(e=>{if(live)setError(errorText(e))})
  void reload();const timer=setInterval(reload,4000)
  return()=>{live=false;clearInterval(timer)}
 },[token])
 useEffect(()=>{if(mode==='employees'&&isOwner)void refreshEmployees()},[token,isOwner,mode])
 async function perform(path:string, method:string, body?:unknown){
  setBusy(true);setError('');setNotice('')
  try{await api(path,method,body,token);await refresh();setNotice('Opération enregistrée.');return true}
  catch(e){setError(errorText(e));return false}finally{setBusy(false)}
 }
 async function saveOrderItems(order:Order){
  const items=order.items.map(item=>({item_id:item.id,quantity:Number(orderQuantities[order.id]?.[item.id]??item.quantity)}))
  if(await perform(`/business/operations/orders/${order.id}/items`,'PATCH',{items}))setOrderQuantities(current=>{const next={...current};delete next[order.id];return next})
 }
 async function pay(e:FormEvent<HTMLFormElement>,bill:Bill){
  e.preventDefault()
  const raw=amounts[bill.id]??(bill.due_millimes/1000).toFixed(3)
  const value=Number(raw)
  if(!Number.isFinite(value)||value<=0||Math.round(value*1000)>bill.due_millimes){setError('Montant invalide.');return}
  const payload={amount_millimes:Math.round(value*1000),method:methods[bill.id]??'cash',
   ...((methods[bill.id]??'cash')==='cash' ? {cash_drawer_id:drawers[bill.id]??data?.cash_drawers?.[0]?.id} : {})}
  const fingerprint=JSON.stringify(payload)
  if(pendingPayments.current[bill.id]?.fingerprint!==fingerprint){
   pendingPayments.current[bill.id]={fingerprint,requestId:crypto.randomUUID()}
  }
  const ok=await perform(`/business/operations/tables/${bill.id}/payments`,'POST',{
   ...payload,request_id:pendingPayments.current[bill.id].requestId
  })
  if(ok){delete pendingPayments.current[bill.id];setAmounts(v=>{const copy={...v};delete copy[bill.id];return copy})}
 }
 async function createEmployee(e:FormEvent<HTMLFormElement>){
  e.preventDefault();const form=e.currentTarget;const fd=new FormData(form)
  const ok=await perform('/business/employees','POST',{name:fd.get('name'),email:fd.get('email'),password:fd.get('password'),role:fd.get('role')})
  if(ok){form.reset();await refreshEmployees()}
 }
 async function inviteManager(e:FormEvent<HTMLFormElement>){
  e.preventDefault();const form=e.currentTarget;const fd=new FormData(form);setBusy(true);setError('');setNotice('');setInvitationLink('')
  try{
   const result=await api<{invitation_token:string}>('/business/manager-invitations','POST',{
    name:fd.get('manager_name'),email:fd.get('manager_email'),current_password:fd.get('owner_password')
   },token)
   const link=new URL(window.location.pathname,window.location.origin);link.hash=new URLSearchParams({'manager-invitation':result.invitation_token}).toString()
   setInvitationLink(link.toString());form.reset();await refreshEmployees();setNotice('Invitation créée. Le lien privé est affiché une seule fois.')
  }catch(e){setError(errorText(e))}finally{setBusy(false)}
 }
 async function copyInvitationLink(){
  try{await navigator.clipboard.writeText(invitationLink);setNotice('Lien copié. Transmettez-le uniquement au manager invité.')}
  catch{setNotice('La copie automatique est indisponible. Sélectionnez le lien pour le copier manuellement.')}
 }
 async function resetEmployeePassword(e:FormEvent<HTMLFormElement>, employee:Employee){
  e.preventDefault()
  const form=e.currentTarget
  const fields=new FormData(form)
  form.reset()
  setBusy(true);setError('');setNotice('')
  try{
   await api(`/business/employees/${employee.id}/reset-password`,'POST',{
    current_password:fields.get('current_password'),password:fields.get('password'),
   },token)
   setResetTarget(null)
   setNotice('Mot de passe réinitialisé. Les sessions de cet employé ont été révoquées.')
  }catch(e){setError(errorText(e))}finally{setBusy(false)}
 }
 return <div className="stack">
  {!isOwner&&<header className="top"><div><div className="eyebrow">RestoFlow · Personnel</div><h1>{data?.restaurant??'Espace de travail'}</h1><p>Connecté en tant que {label[role]??role}</p></div><button className="secondary" onClick={onLogout}>Déconnexion</button></header>}
  {error&&<div className="error" role="alert">{error}</div>}
  {notice&&<div className="success">{notice}</div>}
  {!data?<div className="panel">Chargement du service…</div>:<>
   {canService&&<section className="panel"><div className="row"><h2>Demandes des clients</h2><span className="pill">{data.requests.length} en attente</span></div>
    <div className="grid">{data.requests.map(r=><div className="panel" key={r.id}><div className="eyebrow">{r.table_name}</div><h3>{label[r.type]}</h3><p>{new Date(r.created_at).toLocaleString('fr-TN')}</p><button disabled={busy} onClick={()=>void perform(`/business/operations/requests/${r.id}/resolve`,'POST')}>Marquer traitée</button></div>)}</div>
    {!data.requests.length&&<p>Aucune demande pour le moment.</p>}
   </section>}
   {(canWaiter||canPrepare)&&<section className="panel"><div className="row"><h2>Service · Cuisine · Bar</h2><small>Actualisation toutes les 4 s</small></div>
    <div className="grid">{data.orders.filter(o=>!['served','rejected'].includes(o.status)).map(o=><article className="panel stack" key={o.id}>
     <div className="row"><h3>{o.table_name} · #{o.id}</h3><span className="pill">{statusLabel[o.status]??o.status}</span></div>
     {o.items.map(i=><div className="row line" key={i.id}><div><strong>{i.quantity} × {i.name}</strong>{i.selected_options?.length>0&&<p>Options : {i.selected_options.map(option=>`${option.group_name?`${option.group_name}: `:''}${option.name}`).join(', ')}</p>}<p>{label[i.station]} · {i.prep_status==='ready'?'Prêt':'À préparer'}</p></div>
      {canWaiter&&['accepted','preparing'].includes(o.status)&&<input aria-label={`Quantité ${i.name}`} type="number" min="0" max="99" disabled={i.prep_status==='ready'} value={orderQuantities[o.id]?.[i.id]??String(i.quantity)} onChange={e=>setOrderQuantities(current=>({...current,[o.id]:{...current[o.id],[i.id]:e.target.value}}))}/>}
      {canPrepare&&(isOwner||role===i.station)&&i.prep_status!=='ready'&&['accepted','preparing'].includes(o.status)&&<button disabled={busy} onClick={()=>void perform(`/business/operations/items/${i.id}/ready`,'POST')}>Prêt</button>}
     </div>)}
     <strong>{money(o.total_millimes)}</strong>
     {canWaiter&&['accepted','preparing'].includes(o.status)&&<button disabled={busy} onClick={()=>void saveOrderItems(o)}>Enregistrer les quantités</button>}
     {canWaiter&&<div className="row">{(o.status==='pending'?['accepted','rejected']:o.status==='accepted'?['rejected']:o.status==='ready'?['served']:[]).map(s=><button key={s} disabled={busy} className={s==='rejected'?'danger':''} onClick={()=>void perform(`/business/operations/orders/${o.id}`,'PATCH',{status:s})}>{statusLabel[s]}</button>)}</div>}
    </article>)}</div>
    {!data.orders.some(o=>!['served','rejected'].includes(o.status))&&<p>Rien à préparer pour le moment.</p>}
   </section>}
   {canCash&&<section className="panel"><h2>Caisse — Règlements manuels</h2><p>Enregistrer uniquement un paiement réellement reçu en espèces ou confirmé sur le terminal bancaire du restaurant. Pas de paiement en ligne ici.</p>
    <div className="grid">{data.bills.map(b=><form key={b.id} className="panel stack" onSubmit={e=>void pay(e,b)}>
     <h3>{b.name}</h3><div className="row"><span>Total des commandes</span><strong>{money(b.total_millimes)}</strong></div>
     <div className="row"><span>Déjà encaissé</span><strong>{money(b.paid_millimes)}</strong></div>
     <div className="row"><span>Reste à encaisser</span><strong>{money(b.due_millimes)}</strong></div>
     {b.due_millimes>0?<><label>Montant reçu (DT)</label><input type="number" step="0.001" min="0.001" max={(b.due_millimes/1000).toFixed(3)} required value={amounts[b.id]??(b.due_millimes/1000).toFixed(3)} onChange={e=>setAmounts(v=>({...v,[b.id]:e.target.value}))}/>
      <label>Moyen de paiement</label><select value={methods[b.id]??'cash'} onChange={e=>setMethods(v=>({...v,[b.id]:e.target.value}))}><option value="cash">Espèces reçues</option><option value="card_terminal">TPE — paiement confirmé</option></select>
      {(methods[b.id]??'cash')==='cash'&&<><label>Caisse destinataire</label><select value={drawers[b.id]??data.cash_drawers?.[0]?.id??''} onChange={e=>setDrawers(v=>({...v,[b.id]:Number(e.target.value)}))}>{(data.cash_drawers??[]).map(d=><option key={d.id} value={d.id}>{d.name}</option>)}</select></>}
      <button disabled={busy}>Enregistrer le règlement</button></>:<div className="success">Addition entièrement réglée</div>}
    </form>)}</div>
    {!data.bills.length&&<p>Aucune table active.</p>}
   </section>}
   {canCash&&mode==='all'&&<CashLedgerView token={token} role={role}/>}
  </>}
  {isOwner&&mode==='employees'&&<section className="panel stack"><h2>Gestion des employés</h2>
   <section className="panel stack"><h3>Inviter un manager financier</h3><p>Le manager choisira son mot de passe et son PIN. Le lien expire après 48 heures et ne peut être utilisé qu’une fois.</p>
    <form className="split" onSubmit={e=>void inviteManager(e)}><div className="stack"><label>Nom</label><input name="manager_name" required maxLength={100}/><label>Email</label><input name="manager_email" type="email" required/></div><div className="stack"><label>Votre mot de passe propriétaire</label><input name="owner_password" type="password" required autoComplete="current-password"/><button disabled={busy}>Créer une invitation</button></div></form>
    {invitationLink&&<div className="success"><p>Lien à transmettre au manager. Gardez-le privé :</p><textarea readOnly value={invitationLink} rows={3} onFocus={e=>e.currentTarget.select()}/><button type="button" className="secondary" onClick={()=>void copyInvitationLink()}>Copier le lien</button></div>}
    <div className="row"><h4>Invitations</h4><button className="secondary" type="button" disabled={busy} onClick={()=>void refreshEmployees()}>Actualiser</button></div>{invitations.map(invite=><div className="row line" key={invite.id}><div><strong>{invite.name}</strong><p>{invite.email}</p><small>Créée {new Date(invite.created_at).toLocaleString('fr-TN')} · expiration {new Date(invite.expires_at).toLocaleString('fr-TN')}</small></div><span className="pill">{{pending:'En attente',accepted:'Acceptée',expired:'Expirée',revoked:'Révoquée'}[invite.status]}</span></div>)}{!invitations.length&&<p>Aucune invitation manager.</p>}
   </section>
   <form className="split" onSubmit={e=>void createEmployee(e)}>
    <div className="stack"><h3>Créer un autre employé</h3><label>Nom</label><input name="name" required maxLength={100}/><label>Email</label><input name="email" type="email" required/></div>
    <div className="stack"><label>Rôle</label><select name="role"><option value="waiter">Serveur</option><option value="kitchen">Cuisine</option><option value="bar">Bar</option><option value="cashier">Caissier</option></select><label>Mot de passe (12 caractères minimum)</label><input name="password" type="password" minLength={12} required autoComplete="new-password"/><button disabled={busy}>Créer le compte employé</button></div>
   </form>
   {employees.map(emp=><div className="row line" key={emp.id}>
    <div><strong>{emp.name}</strong><p>{emp.email} · {label[emp.role]??emp.role}</p></div>
    {emp.role==='owner'?<span className="pill">Patron</span>:<div className="row">
     <select aria-label={`Rôle de ${emp.name}`} value={emp.role} disabled={busy} onChange={async e=>{if(await perform(`/business/employees/${emp.id}`,'PATCH',{role:e.target.value}))await refreshEmployees()}}><option value="waiter">Serveur</option><option value="kitchen">Cuisine</option><option value="bar">Bar</option><option value="cashier">Caissier</option><option value="manager" disabled={emp.role!=='manager'}>Manager financier (invitation requise)</option></select>
     <button className="secondary" disabled={busy} onClick={async()=>{if(await perform(`/business/employees/${emp.id}`,'PATCH',{is_active:!Boolean(emp.is_active)}))await refreshEmployees()}}>{emp.is_active?'Désactiver':'Réactiver'}</button>
     <button className="secondary" disabled={busy} onClick={()=>{setResetTarget(emp);setError('');setNotice('')}}>Réinitialiser le mot de passe</button>
    </div>}
   </div>)}
   {resetTarget&&<form key={resetTarget.id} className="stack" onSubmit={e=>void resetEmployeePassword(e,resetTarget)}>
    <h3>Réinitialiser le mot de passe de {resetTarget.name}</h3>
    <p>Les sessions de cet employé seront fermées.</p>
    <label>Votre mot de passe propriétaire
     <input name="current_password" type="password" required maxLength={255} autoComplete="current-password"/>
    </label>
    <label>Nouveau mot de passe (12 caractères minimum)
     <input name="password" type="password" required minLength={12} maxLength={128} autoComplete="new-password"/>
    </label>
    <div className="row">
     <button disabled={busy}>Réinitialiser</button>
     <button className="secondary" type="button" disabled={busy} onClick={()=>setResetTarget(null)}>Annuler</button>
    </div>
   </form>}
  </section>}
  {!isOwner&&<TakeawayView token={token} role={role}/>}
 </div>
}
