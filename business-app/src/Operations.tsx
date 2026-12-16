import {useCallback,useEffect,useRef,useState} from 'react'
import type {FormEvent} from 'react'
import {api,errorText,money,secureUuidV4,statusLabel} from './api'
import CashLedgerView from './CashLedgerView'
import TakeawayView from './TakeawayView'
import DailySummary from './DailySummary'
import StaffOrderEntry from './StaffOrderEntry'
import {useBusinessLocale} from './locale-context'
import TableSessionActions from './TableSessionActions'
import {operationsAlertText} from './operationsAlertText'
import FoodDeclarationsDetails from './FoodDeclarationsDetails'
import type {DeclarationsSnapshot} from './FoodDeclarationsDetails'
import {countNewServiceActivity} from './operationsAlertTracking.mjs'

type Item={id:number;name:string;quantity:number;station:'bar'|'kitchen';prep_status:string;selected_options:{name:string;group_name?:string|null;price_delta_millimes:number}[];food_declarations_snapshot:DeclarationsSnapshot|null}
type Order={id:number;table_name:string;status:string;total_millimes:number;items:Item[]}
type Bill={id:number;name:string;total_millimes:number;paid_millimes:number;due_millimes:number}
type ServiceRequest={id:number;type:'call_server'|'request_bill';table_name:string;created_at:string}
type Table={id:number;name:string;branch_id:number|null;zone_id:number|null;visit_id:string|null;visit_expires_at:string|null}
type Snapshot={role:string;restaurant:string;orders:Order[];requests:ServiceRequest[];bills:Bill[];tables:Table[];table_session_mutations_enabled:boolean;cash_drawers:{id:number;name:string;is_default:boolean}[]}
type Employee={id:number;name:string;email:string;role:string;is_active:boolean|number}
type ManagerInvitation={id:number;user_id:number;name:string;email:string;status:'pending'|'accepted'|'expired'|'revoked';expires_at:string;created_at:string}
type Props={token:string;role:string;onLogout?:()=>void;lite?:boolean;active?:boolean;mode?:'all'|'service'|'cashier'|'employees'}

const roleMessageKeys:Record<string,string>={call_server:'role_call_server',request_bill:'role_request_bill',kitchen:'role_kitchen',bar:'role_bar',cash:'role_cash',card_terminal:'role_card_terminal',manager:'role_manager',owner:'role_owner',waiter:'role_waiter',cashier:'role_cashier',accountant:'role_accountant'}
const inviteStatusKeys:Record<ManagerInvitation['status'],string>={pending:'ops_invitation_pending',accepted:'ops_invitation_accepted',expired:'ops_invitation_expired',revoked:'ops_invitation_revoked'}
const orderStatusKeys:Record<string,string>={pending:'order_pending',accepted:'order_accepted',preparing:'order_preparing',ready:'order_ready',served:'order_served',rejected:'order_rejected'}

export default function Operations({token,role,onLogout,mode='all',lite=false,active=true}:Props){
 const {locale,t}=useBusinessLocale()
 const roleLabel=(value:string)=>roleMessageKeys[value]?t(roleMessageKeys[value]):value
 const dateLabel=(value:string)=>new Date(value).toLocaleString(locale==='fr'?'fr-TN':locale==='ar'?'ar-TN':'en-GB')
 const requestAge=(value:string)=>{
  const timestamp=Date.parse(value)
  if(!Number.isFinite(timestamp))return value
  if(!clockNow)return dateLabel(value)
  const delta=Math.floor((timestamp-clockNow)/1000)
  const absolute=Math.abs(delta)
  const unit=absolute<60?'second':absolute<3600?'minute':absolute<86400?'hour':'day'
  const divisor=unit==='second'?1:unit==='minute'?60:unit==='hour'?3600:86400
  return new Intl.RelativeTimeFormat(locale==='fr'?'fr-TN':locale==='ar'?'ar-TN':'en-GB',{numeric:'auto'}).format(Math.round(delta/divisor),unit)
 }
 const [data,setData]=useState<Snapshot|null>(null)
 const [orderTableId,setOrderTableId]=useState<number|null>(null)
 const [clockNow,setClockNow]=useState(0)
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
 const previousServiceIds=useRef<{orders:Set<number>;requests:Set<number>}|null>(null)
 const audioContext=useRef<AudioContext|null>(null)
 const [visualAlerts,setVisualAlerts]=useState(true)
 const [soundAlerts,setSoundAlerts]=useState(false)
 const [activityAlert,setActivityAlert]=useState('')
 const isOwner=role==='owner'
 const canCash=(isOwner||role==='cashier')&&(mode==='all'||mode==='cashier')
 const canService=(isOwner||role==='waiter'||role==='cashier')&&(mode==='all'||mode==='service')
 const canPrepare=(isOwner||role==='kitchen'||role==='bar'||(lite&&role==='waiter'))&&(mode==='all'||mode==='service')
 const staffRoles=lite?['waiter','cashier']:['waiter','kitchen','bar','cashier','accountant']
 const canWaiter=(isOwner||role==='waiter')&&(mode==='all'||mode==='service')
 const orderTable=data?.tables.find(table=>table.id===orderTableId)
 const visibleOrders=data?.orders.filter(order=>!['served','rejected'].includes(order.status)
  &&(!lite||!orderTable||order.table_name===orderTable.name))??[]

 async function refresh(){
  try{const d=await api<Snapshot>('/business/operations','GET',undefined,token);setData(d)}
  catch(e){setError(errorText(e))}
 }
 const refreshEmployees=useCallback(async()=>{
  if(!isOwner||mode!=='employees')return
  try{const [people,invites]=await Promise.all([api<Employee[]>('/business/employees','GET',undefined,token),lite?Promise.resolve([]):api<ManagerInvitation[]>('/business/manager-invitations','GET',undefined,token)]);setEmployees(people);setInvitations(invites)}catch(e){setError(errorText(e))}
 },[isOwner,lite,mode,token])
 useEffect(()=>{
  if(!active)return
  let live=true
  const reload=()=>api<Snapshot>('/business/operations','GET',undefined,token).then(d=>{if(live){
   const orderIds=new Set(d.orders.map(order=>order.id))
   const requestIds=new Set(d.requests.map(request=>request.id))
   const previous=previousServiceIds.current
   if(previous){
    const {orders:newOrders,requests:newRequests}=countNewServiceActivity(previous,{orders:orderIds,requests:requestIds})
    const count=newOrders+newRequests
    if(count>0){
     if(visualAlerts)setActivityAlert(operationsAlertText(locale,'newItems',{count}))
     if(soundAlerts&&audioContext.current){
      try{const context=audioContext.current;const oscillator=context.createOscillator();const gain=context.createGain();oscillator.frequency.value=880;gain.gain.value=0.08;oscillator.connect(gain);gain.connect(context.destination);oscillator.start();oscillator.stop(context.currentTime+0.16)}catch{/* Audio may be unavailable in this browser. */}
     }
    }
   }
   previousServiceIds.current={orders:orderIds,requests:requestIds}
   setData(d);setClockNow(Date.now())
  }}).catch(e=>{if(live)setError(errorText(e))})
  void reload();const timer=setInterval(reload,4000)
  return()=>{live=false;clearInterval(timer)}
 },[active,locale,soundAlerts,token,visualAlerts])
 useEffect(()=>{if(!active||mode!=='employees'||!isOwner)return;const timer=window.setTimeout(()=>void refreshEmployees(),0);return()=>window.clearTimeout(timer)},[active,isOwner,mode,refreshEmployees])
 async function perform(path:string, method:string, body?:unknown){
  setBusy(true);setError('');setNotice('')
  try{await api(path,method,body,token);await refresh();setNotice(t('ops_operation_saved'));return true}
  catch(e){setError(errorText(e));return false}finally{setBusy(false)}
 }
 async function enableSoundAlerts(){
  try{
   const context=audioContext.current??new AudioContext()
   await context.resume()
   audioContext.current=context
   setSoundAlerts(value=>!value)
  }catch{setError(operationsAlertText(locale,'soundOff'))}
 }
 async function saveOrderItems(order:Order){
  const items=order.items.map(item=>({item_id:item.id,quantity:Number(orderQuantities[order.id]?.[item.id]??item.quantity)}))
  if(await perform(`/business/operations/orders/${order.id}/items`,'PATCH',{items}))setOrderQuantities(current=>{const next={...current};delete next[order.id];return next})
 }
 async function pay(e:FormEvent<HTMLFormElement>,bill:Bill){
  e.preventDefault()
  const raw=amounts[bill.id]??(bill.due_millimes/1000).toFixed(3)
  const value=Number(raw)
  if(!Number.isFinite(value)||value<=0||Math.round(value*1000)>bill.due_millimes){setError(t('ops_invalid_amount'));return}
  const payload={amount_millimes:Math.round(value*1000),method:methods[bill.id]??'cash',
   ...((methods[bill.id]??'cash')==='cash' ? {cash_drawer_id:drawers[bill.id]??data?.cash_drawers?.[0]?.id} : {})}
  const fingerprint=JSON.stringify(payload)
  if(pendingPayments.current[bill.id]?.fingerprint!==fingerprint){
   pendingPayments.current[bill.id]={fingerprint,requestId:secureUuidV4()}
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
   setInvitationLink(link.toString());form.reset();await refreshEmployees();setNotice(t('ops_invitation_created'))
  }catch(e){setError(errorText(e))}finally{setBusy(false)}
 }
 async function copyInvitationLink(){
  try{await navigator.clipboard.writeText(invitationLink);setNotice(t('ops_link_copied'))}
  catch{setNotice(t('ops_manual_copy'))}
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
   setNotice(t('ops_password_reset_success'))
  }catch(e){setError(errorText(e))}finally{setBusy(false)}
 }
 return <div className="stack">
  {!isOwner&&<header className="top"><div><div className="eyebrow">RestoFlow · {t('ops_personnel')}</div><h1>{data?.restaurant??t('ops_workspace')}</h1><p>{t('ops_connected',{role:roleLabel(role)})}</p></div><button className="secondary" onClick={onLogout}>{t('ops_logout')}</button></header>}
  {error&&<div className="error" role="alert">{error}</div>}
  {notice&&<div className="success">{notice}</div>}
  {lite&&data&&(canWaiter||canPrepare)&&<div className="lite-order-filters" role="group" aria-label={t('liteOrderTableFilter')}>
   <button type="button" aria-pressed={!orderTable} onClick={()=>setOrderTableId(null)}>{t('liteAllOrders')}</button>
   {data.tables.map(table=><button type="button" key={table.id} aria-pressed={orderTable?.id===table.id}
    onClick={()=>setOrderTableId(table.id)}>{table.name}</button>)}
  </div>}
  {(canService||canPrepare)&&<section className="panel stack" aria-label={operationsAlertText(locale,'title')}>
   <div className="row"><strong>{operationsAlertText(locale,'title')}</strong>
    <button type="button" className="secondary" aria-pressed={visualAlerts} onClick={()=>setVisualAlerts(value=>!value)}>{operationsAlertText(locale,visualAlerts?'visualOn':'visualOff')}</button>
    <button type="button" className="secondary" aria-pressed={soundAlerts} onClick={()=>void enableSoundAlerts()}>{operationsAlertText(locale,soundAlerts?'soundOn':'soundOff')}</button>
   </div>
   {activityAlert&&visualAlerts&&<p className="success" role="status" aria-live="polite">{activityAlert}</p>}
  </section>}
  {!data?<div className="panel">{t('ops_loading')}</div>:<>
   {canService&&<section className="panel"><div className="row"><h2>{t('ops_requests')}</h2><span className="pill">{data.requests.length} {t('ops_waiting')}</span></div>
    <div className="grid">{data.requests.map(r=><div className="panel" key={r.id}><div className="eyebrow">{r.table_name}</div><h3>{roleLabel(r.type)}</h3><p><time dateTime={r.created_at} title={dateLabel(r.created_at)}>{requestAge(r.created_at)}</time></p><button disabled={busy} onClick={()=>void perform(`/business/operations/requests/${r.id}/resolve`,'POST')}>{t('ops_mark_resolved')}</button></div>)}</div>
    {!data.requests.length&&<p>{t('ops_no_requests')}</p>}
   </section>}
   {lite&&role==='cashier'&&mode==='all'&&<DailySummary token={token}/>}
   {lite&&(canWaiter||canCash)&&<StaffOrderEntry tables={data.tables} token={token} role={role} onSaved={refresh}/>}
   {!lite&&canWaiter&&data.tables.length>0&&<TableSessionActions tables={data.tables} token={token} enabled={data.table_session_mutations_enabled} onComplete={refresh}/>}
   {(canWaiter||canPrepare)&&<section className="panel"><div className="row"><h2>{t('ops_service_kitchen')}</h2><small>{t('ops_refresh_4s')}</small></div>
    <div className={lite?"grid lite-order-grid":"grid"}>{visibleOrders.map(o=><article className={lite?"panel stack lite-order-card":"panel stack"} key={o.id}>
     <div className="row"><h3>{o.table_name} · #{o.id}</h3><span className="pill">{orderStatusKeys[o.status]?t(orderStatusKeys[o.status]):statusLabel[o.status]??o.status}</span></div>
     {o.items.map(i=><div className={lite?"row line lite-order-item":"row line"} key={i.id}><div><strong>{i.quantity} × {i.name}</strong>{i.selected_options?.length>0&&<p>{t('ops_options')}: {i.selected_options.map(option=>`${option.group_name?`${option.group_name}: `:''}${option.name}`).join(', ')}</p>}{i.food_declarations_snapshot&&<FoodDeclarationsDetails lite={lite} compact={lite} snapshot={i.food_declarations_snapshot} options={i.selected_options} itemName={i.name}/>}<p>{roleLabel(i.station)} · {i.prep_status==='ready'?t('ops_ready'):t('ops_to_prepare')}</p></div>
      {!lite&&canWaiter&&['accepted','preparing'].includes(o.status)&&<input aria-label={t('ops_quantity_for',{item:i.name})} type="number" min="0" max="99" disabled={i.prep_status==='ready'} value={orderQuantities[o.id]?.[i.id]??String(i.quantity)} onChange={e=>setOrderQuantities(current=>({...current,[o.id]:{...current[o.id],[i.id]:e.target.value}}))}/>}
      {canPrepare&&(lite||isOwner||role===i.station)&&i.prep_status!=='ready'&&['accepted','preparing'].includes(o.status)&&<button disabled={busy} onClick={()=>void perform(`/business/operations/items/${i.id}/ready`,'POST')}>{t('ops_ready')}</button>}
     </div>)}
     <strong>{money(o.total_millimes,locale)}</strong>
     {!lite&&canWaiter&&['accepted','preparing'].includes(o.status)&&<button disabled={busy} onClick={()=>void saveOrderItems(o)}>{t('ops_save_quantities')}</button>}
     {canWaiter&&<div className="row">{(o.status==='pending'?['accepted','rejected']:o.status==='accepted'?['rejected']:o.status==='ready'?['served']:[]).map(s=><button key={s} disabled={busy} className={s==='rejected'?'danger':''} onClick={()=>void perform(`/business/operations/orders/${o.id}`,'PATCH',{status:s})}>{orderStatusKeys[s]?t(orderStatusKeys[s]):statusLabel[s]??s}</button>)}</div>}
    </article>)}</div>
    {!visibleOrders.length&&<p>{t('ops_nothing')}</p>}
   </section>}
   {canCash&&<section className="panel"><h2>{t('ops_cash_manual')}</h2><p>{t('ops_real_payment_notice')}</p>
    <div className="grid">{data.bills.map(b=><form key={b.id} className="panel stack" onSubmit={e=>void pay(e,b)}>
     <h3>{b.name}</h3><div className="row"><span>{t('ops_orders_total')}</span><strong>{money(b.total_millimes,locale)}</strong></div>
     <div className="row"><span>{t('ops_already_received')}</span><strong>{money(b.paid_millimes,locale)}</strong></div>
     <div className="row"><span>{t('ops_remaining')}</span><strong>{money(b.due_millimes,locale)}</strong></div>
     {b.due_millimes>0?<><label htmlFor={`ops-payment-amount-${b.id}`}>{t('ops_amount_received')}</label><input id={`ops-payment-amount-${b.id}`} type="number" step="0.001" min="0.001" max={(b.due_millimes/1000).toFixed(3)} required value={amounts[b.id]??(b.due_millimes/1000).toFixed(3)} onChange={e=>setAmounts(v=>({...v,[b.id]:e.target.value}))}/>
      <label htmlFor={`ops-payment-method-${b.id}`}>{t('ops_payment_method')}</label><select id={`ops-payment-method-${b.id}`} value={methods[b.id]??'cash'} onChange={e=>setMethods(v=>({...v,[b.id]:e.target.value}))}><option value="cash">{t('ops_cash_received')}</option><option value="card_terminal">{t('ops_card_confirmed')}</option></select>
      {(methods[b.id]??'cash')==='cash'&&<><label htmlFor={`ops-payment-drawer-${b.id}`}>{t('ops_target_drawer')}</label><select id={`ops-payment-drawer-${b.id}`} value={drawers[b.id]??data.cash_drawers?.[0]?.id??''} onChange={e=>setDrawers(v=>({...v,[b.id]:Number(e.target.value)}))}>{(data.cash_drawers??[]).map(d=><option key={d.id} value={d.id}>{d.name}</option>)}</select></>}
      <button disabled={busy}>{t('ops_save_payment')}</button></>:<div className="success">{t('ops_paid')}</div>}
    </form>)}</div>
    {!data.bills.length&&<p>{t('ops_no_active_table')}</p>}
   </section>}
   {!lite&&canCash&&mode==='all'&&<CashLedgerView token={token} role={role}/>}
  </>}
  {isOwner&&mode==='employees'&&<section className="panel stack"><h2>{t('ops_team_manage')}</h2>
   {!lite&&<section className="panel stack"><h3>{t('ops_invite_manager')}</h3><p>{t('ops_invite_intro')}</p>
    <form className="split" onSubmit={e=>void inviteManager(e)}><div className="stack"><label htmlFor="ops-manager-name">{t('ops_name')}</label><input id="ops-manager-name" name="manager_name" required maxLength={100}/><label htmlFor="ops-manager-email">{t('ops_email')}</label><input id="ops-manager-email" name="manager_email" type="email" required/></div><div className="stack"><label htmlFor="ops-manager-owner-password">{t('ops_owner_password')}</label><input id="ops-manager-owner-password" name="owner_password" type="password" required autoComplete="current-password"/><button disabled={busy}>{t('ops_create_invitation')}</button></div></form>
    {invitationLink&&<div className="success"><p>{t('ops_invitation_private')}</p><textarea aria-label={t('ops_invitation_private')} readOnly value={invitationLink} rows={3} onFocus={e=>e.currentTarget.select()}/><button type="button" className="secondary" onClick={()=>void copyInvitationLink()}>{t('ops_copy_link')}</button></div>}
    <div className="row"><h4>{t('ops_invitations')}</h4><button className="secondary" type="button" disabled={busy} onClick={()=>void refreshEmployees()}>{t('ops_refresh')}</button></div>{invitations.map(invite=><div className="row line" key={invite.id}><div><strong>{invite.name}</strong><p>{invite.email}</p><small>{t('ops_created')} {dateLabel(invite.created_at)} · {t('ops_expires')} {dateLabel(invite.expires_at)}</small></div><span className="pill">{t(inviteStatusKeys[invite.status])}</span></div>)}{!invitations.length&&<p>{t('ops_no_invitations')}</p>}
   </section>}
   <form className="split" onSubmit={e=>void createEmployee(e)}>
    <div className="stack"><h3>{t('ops_create_other_employee')}</h3><label htmlFor="ops-employee-name">{t('ops_name')}</label><input id="ops-employee-name" name="name" required maxLength={100}/><label htmlFor="ops-employee-email">{t('ops_email')}</label><input id="ops-employee-email" name="email" type="email" required/></div>
    <div className="stack"><label htmlFor="ops-employee-role">{t('ops_role')}</label><select id="ops-employee-role" name="role">{staffRoles.map(staffRole=><option key={staffRole} value={staffRole}>{roleLabel(staffRole)}</option>)}</select><label htmlFor="ops-employee-password">{t('ops_password_min')}</label><input id="ops-employee-password" name="password" type="password" minLength={12} required autoComplete="new-password"/><button disabled={busy}>{t('ops_create_employee')}</button></div>
   </form>
   {employees.map(emp=><div className="row line" key={emp.id}>
    <div><strong>{emp.name}</strong><p>{emp.email} · {roleLabel(emp.role)}</p></div>
    {emp.role==='owner'?<span className="pill">{roleLabel('owner')}</span>:<div className="row">
     <select aria-label={`${t('ops_role')} · ${emp.name}`} value={emp.role} disabled={busy} onChange={async e=>{if(await perform(`/business/employees/${emp.id}`,'PATCH',{role:e.target.value}))await refreshEmployees()}}>{staffRoles.map(staffRole=><option key={staffRole} value={staffRole}>{roleLabel(staffRole)}</option>)}{!lite&&<option value="manager" disabled={emp.role!=='manager'}>{t('ops_financial_manager')}</option>}</select>
     <button className="secondary" disabled={busy} onClick={async()=>{if(await perform(`/business/employees/${emp.id}`,'PATCH',{is_active:!emp.is_active}))await refreshEmployees()}}>{emp.is_active?t('ops_deactivate'):t('ops_reactivate')}</button>
     <button className="secondary" disabled={busy} onClick={()=>{setResetTarget(emp);setError('');setNotice('')}}>{t('ops_reset_password')}</button>
    </div>}
   </div>)}
   {resetTarget&&<form key={resetTarget.id} className="stack" onSubmit={e=>void resetEmployeePassword(e,resetTarget)}>
    <h3>{t('ops_reset_employee_title',{name:resetTarget.name})}</h3>
    <p>{t('ops_sessions_closed')}</p>
    <label>{t('ops_owner_password')}
     <input name="current_password" type="password" required maxLength={255} autoComplete="current-password"/>
    </label>
    <label>{t('ops_new_password_min')}
     <input name="password" type="password" required minLength={12} maxLength={128} autoComplete="new-password"/>
    </label>
    <div className="row">
     <button disabled={busy}>{t('ops_reset_password')}</button>
     <button className="secondary" type="button" disabled={busy} onClick={()=>setResetTarget(null)}>{t('ops_cancel')}</button>
    </div>
   </form>}
  </section>}
  {!isOwner&&<TakeawayView token={token} role={role} lite={lite}/>}
 </div>
}
