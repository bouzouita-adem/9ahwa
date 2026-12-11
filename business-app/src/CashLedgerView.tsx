import {useCallback,useEffect,useRef,useState} from 'react'
import type {FormEvent} from 'react'
import {api,errorText,money,secureUuidV4} from './api'
import {useBusinessLocale} from './locale-context'

type Drawer={id:number;name:string;is_default:boolean|number;active:boolean|number;balance_millimes:number;branch_id:number|null;branch_name:string|null}
type Branch={id:number;name:string}
type Movement={id:number;kind:string;amount_millimes:number;category:string|null;reason:string;created_at:string;employee:string;approver:string|null;source:string|null;target:string|null}
type Approver={id:number;name:string;role:string}
type Overview={drawers:Drawer[];branches:Branch[];movements:Movement[];approvers:Approver[];approval_threshold_millimes:number;pack05_financial_active:boolean|number;eligible_manager_count:number}
type Props={token:string;role:string}
const categories:Record<string,string>={supplies:'supplies',maintenance:'maintenance',utilities:'utilities',other:'other'}
function toMillimes(raw:string):number|null{
 const normalized=raw.trim().replace(',','.')
 if(!/^\d+(?:\.\d{1,3})?$/.test(normalized))return null
 const [dinars,part='']=normalized.split('.')
 const value=Number(dinars)*1000+Number(part.padEnd(3,'0'))
 return Number.isSafeInteger(value)&&value>=1&&value<=100_000_000?value:null
}
export default function CashLedgerView({token,role}:Props){
 const {t,locale}=useBusinessLocale()
 const [data,setData]=useState<Overview|null>(null)
 const [error,setError]=useState('')
 const [notice,setNotice]=useState('')
 const [busy,setBusy]=useState(false)
 const [kind,setKind]=useState('expense')
 const [source,setSource]=useState('')
 const [target,setTarget]=useState('')
 const [amount,setAmount]=useState('')
 const [category,setCategory]=useState('supplies')
 const [reason,setReason]=useState('')
 const [newDrawer,setNewDrawer]=useState('')
 const [newDrawerBranch,setNewDrawerBranch]=useState('')
 const [newDrawerPassword,setNewDrawerPassword]=useState('')
 const [approverId,setApproverId]=useState('')
 const [approvalPin,setApprovalPin]=useState('')
 const [pinPassword,setPinPassword]=useState('')
 const [newPin,setNewPin]=useState('')
 const [threshold,setThreshold]=useState('')
 const [activationPassword,setActivationPassword]=useState('')
 const pending=useRef<{fingerprint:string;id:string}|null>(null)
 const isOwner=role==='owner'
 const canInitiate=['owner','cashier','manager'].includes(role)
 const refresh=useCallback(async()=>{
  try{const result=await api<Overview>('/business/cash/overview','GET',undefined,token);setData(result);setThreshold(current=>current===''?String(result.approval_threshold_millimes/1000).replace('.',','):current)}
  catch(e){setError(errorText(e))}
 },[token])
 useEffect(()=>{const initial=window.setTimeout(()=>void refresh(),0);const timer=setInterval(()=>void refresh(),10000);return()=>{window.clearTimeout(initial);clearInterval(timer)}},[refresh])
 const drawers=data?.drawers.filter(d=>Boolean(d.active))??[]
 const src=Number(source)||drawers[0]?.id||0
 const possibleTargets=kind==='transfer'?drawers.filter(d=>d.id!==src):drawers
 const dst=Number(target)||possibleTargets[0]?.id||0
 const parsedAmount=toMillimes(amount)
 const needsApproval=Boolean(data?.pack05_financial_active)&&kind!=='deposit'&&parsedAmount!==null&&parsedAmount>=Number(data?.approval_threshold_millimes??0)
 async function setMyApprovalPin(e:FormEvent<HTMLFormElement>){
  e.preventDefault();setBusy(true);setError('');setNotice('')
  try{await api('/business/cash/approval-pin','POST',{current_password:pinPassword,approval_pin:newPin},token)
   setPinPassword('');setNewPin('');await refresh();setNotice(t('pinConfigured'))
  }catch(e){setError(errorText(e))}finally{setBusy(false)}
 }
 async function saveApprovalPolicy(e:FormEvent<HTMLFormElement>){
  e.preventDefault();const millimes=toMillimes(threshold)
  if(millimes===null&&threshold.trim()!=='0'){setError(t('invalidThreshold'));return}
  setBusy(true);setError('');setNotice('')
  try{await api('/business/cash/approval-policy','PATCH',{approval_threshold_millimes:millimes??0},token);await refresh();setNotice(t('thresholdSaved'))}
  catch(e){setError(errorText(e))}finally{setBusy(false)}
 }
 async function activatePack05(e:FormEvent<HTMLFormElement>){
  e.preventDefault();setBusy(true);setError('');setNotice('')
  try{await api('/business/pack05/activate','POST',{current_password:activationPassword},token);setActivationPassword('');await refresh();setNotice(t('pack05Activated'))}
  catch(e){setError(errorText(e))}finally{setBusy(false)}
 }
 async function addDrawer(e:FormEvent<HTMLFormElement>){
  e.preventDefault();if(!newDrawer.trim())return
  setBusy(true);setError('');setNotice('')
  try{await api('/business/cash/drawers','POST',{name:newDrawer.trim(),...(newDrawerBranch?{branch_id:Number(newDrawerBranch),current_password:newDrawerPassword}:{})},token);setNewDrawer('');setNewDrawerBranch('');setNewDrawerPassword('');await refresh();setNotice(t('drawerCreated'))}
  catch(e){setError(errorText(e))}finally{setBusy(false)}
 }
 async function addMovement(e:FormEvent<HTMLFormElement>){
  e.preventDefault()
  const millimes=toMillimes(amount)
  if(millimes===null){setError(t('invalidAmount'));return}
  const payload={kind,source_drawer_id:kind==='deposit'?null:src,target_drawer_id:['deposit','transfer'].includes(kind)?dst:null,
   amount_millimes:millimes,category:kind==='expense'?category:null,reason:reason.trim(),
   ...(needsApproval?{approver_id:Number(approverId),approval_pin:approvalPin}:{})}
  if(!payload.reason||payload.reason.length<3||!src&&!['deposit'].includes(kind)||!dst&&['deposit','transfer'].includes(kind)){
   setError(t('completeMovement'));return
  }
  if(kind==='transfer'&&src===dst){setError(t('distinctDrawers'));return}
  const fingerprint=JSON.stringify(payload)
  if(!pending.current||pending.current.fingerprint!==fingerprint)pending.current={fingerprint,id:secureUuidV4()}
  setBusy(true);setError('');setNotice('')
  try{
   const result=await api<{duplicate:boolean}>('/business/cash/movements','POST',{...payload,request_id:pending.current.id},token)
   pending.current=null;setAmount('');setReason('');setApprovalPin('');await refresh()
   setNotice(result.duplicate?t('movementDuplicate'):t('movementSaved'))
  }catch(e){setApprovalPin('');setError(errorText(e))}finally{setBusy(false)}
 }
 return <section className="stack">
  <div className="panel">
   <div className="row"><h2>{t('cashTitle')}</h2><small>{t('refresh10')}</small></div>
   <p>{t('cashDescription')}</p>
   {error&&<div className="error" role="alert">{error}</div>}
   {notice&&<div className="success">{notice}</div>}
   <div className="grid">{(data?.drawers??[]).map(d=><article key={d.id} className="panel">
    <small>{d.is_default?t('mainDrawer'):t('extraDrawer')}</small>
    <h3>{d.name}</h3>{d.branch_name&&<small>{t('branch')}: {d.branch_name}</small>}<div className="metric">{money(d.balance_millimes,locale)}</div>
    <small>{t('balanceCompare')}</small>
   </article>)}</div>
   {!data&&<p>{t('loadingCash')}</p>}
  </div>
  {['owner','manager'].includes(role)&&<section className="panel stack">
   <h2>{t('pinTitle')}</h2>
   <form className="row" onSubmit={e=>void setMyApprovalPin(e)}>
    <label>{t('currentPassword')}<input type="password" autoComplete="current-password" required value={pinPassword} onChange={e=>setPinPassword(e.target.value)}/></label>
    <label>{t('newPin')}<input type="password" inputMode="numeric" autoComplete="new-password" pattern="[0-9]{6}" maxLength={6} required value={newPin} onChange={e=>setNewPin(e.target.value)}/></label>
    <button disabled={busy}>{t('savePin')}</button>
   </form>
  </section>}
  {isOwner&&<section className="panel stack">
   <h2>{t('pack05Approvals')}</h2>
   {data?.pack05_financial_active?<div className="success">{t('pack05Active')}</div>:<><p>{t('pack05Inactive')}</p>
    {Number(data?.eligible_manager_count??0)===0?<div className="error">{t('noEligibleManager')}</div>:<form className="row" onSubmit={e=>void activatePack05(e)}><label>{t('ownerPassword')}<input type="password" autoComplete="current-password" required value={activationPassword} onChange={e=>setActivationPassword(e.target.value)}/></label><button disabled={busy}>{t('activatePack05')}</button></form>}
   </>}
   <p>{t('managerCount',{count:data?.eligible_manager_count??0})}</p>
  </section>}
  {isOwner&&<section className="panel stack">
   <h2>{t('approvalThreshold')}</h2>
   <p>{t('zeroThreshold')}</p>
   <form className="row" onSubmit={e=>void saveApprovalPolicy(e)}>
    <label>{t('threshold')}<input inputMode="decimal" value={threshold} onChange={e=>setThreshold(e.target.value)} required/></label>
    <button disabled={busy}>{t('saveThreshold')}</button>
   </form>
  </section>}
  {canInitiate&&<div className="split">
   <section className="panel">
    <h2>{t('newMovement')}</h2>
    <form className="stack" onSubmit={e=>void addMovement(e)}>
     <label htmlFor="cash-operation-type">{t('operationType')}</label>
     <select id="cash-operation-type" value={kind} onChange={e=>{setKind(e.target.value);setSource('');setTarget('')}}>{['deposit','expense','withdrawal','transfer'].filter(value=>isOwner||value!=='deposit').map(value=><option key={value} value={value}>{t(value)}</option>)}</select>
     {kind!=='deposit'&&<><label htmlFor="cash-source-drawer">{t('sourceDrawer')}</label><select id="cash-source-drawer" value={src||''} onChange={e=>{setSource(e.target.value);setTarget('')}}>{drawers.map(d=><option key={d.id} value={d.id}>{d.name}</option>)}</select></>}
     {['deposit','transfer'].includes(kind)&&<><label htmlFor="cash-target-drawer">{t('targetDrawer')}</label><select id="cash-target-drawer" value={dst||''} onChange={e=>setTarget(e.target.value)}>{possibleTargets.map(d=><option key={d.id} value={d.id}>{d.name}</option>)}</select></>}
     {kind==='expense'&&<><label htmlFor="cash-expense-category">{t('category')}</label><select id="cash-expense-category" value={category} onChange={e=>setCategory(e.target.value)}>{Object.entries(categories).map(([value,key])=><option key={value} value={value}>{t(key)}</option>)}</select></>}
     <label htmlFor="cash-amount">{t('amount')}</label><input id="cash-amount" type="text" inputMode="decimal" placeholder="30,000" value={amount} onChange={e=>setAmount(e.target.value)} required maxLength={12}/>
     <label htmlFor="cash-reason">{t('reason')}</label><input id="cash-reason" value={reason} onChange={e=>setReason(e.target.value)} required minLength={3} maxLength={255} placeholder={t('reasonPlaceholder')}/>
     {needsApproval&&<><label htmlFor="cash-approver">{t('approver')}</label><select id="cash-approver" required value={approverId} onChange={e=>setApproverId(e.target.value)}><option value="">{t('chooseApprover')}</option>{(data?.approvers??[]).map(person=><option key={person.id} value={person.id}>{person.name}</option>)}</select>{!data?.approvers.length&&<div className="error">{t('noApprover')}</div>}<label htmlFor="cash-manager-pin">{t('managerPin')}</label><input id="cash-manager-pin" type="password" inputMode="numeric" autoComplete="off" pattern="[0-9]{6}" maxLength={6} required value={approvalPin} onChange={e=>setApprovalPin(e.target.value)}/></>}
     <button disabled={busy||!data||!drawers.length}>{t('saveMovement')}</button>
    </form>
    <p><small>{!data?.pack05_financial_active?t('pack04ActiveMessage'):data.approval_threshold_millimes===0?t('separateApproval'):t('thresholdApprovalMessage')}</small></p>
   </section>
   {isOwner&&<section className="panel"><h2>{t('newDrawer')}</h2>
    <form className="stack" onSubmit={e=>void addDrawer(e)}>
     <label htmlFor="cash-new-drawer-name">{t('drawerName')}</label>
     <input id="cash-new-drawer-name" value={newDrawer} onChange={e=>setNewDrawer(e.target.value)} maxLength={80} required placeholder="Caisse Terrasse"/>
     <label htmlFor="cash-new-drawer-branch">{t('branch')}</label>
     <select id="cash-new-drawer-branch" value={newDrawerBranch} onChange={e=>setNewDrawerBranch(e.target.value)}><option value="">{t('globalRestaurant')}</option>{(data?.branches??[]).map(branch=><option key={branch.id} value={branch.id}>{branch.name}</option>)}</select>
     {newDrawerBranch&&<label>{t('ownerPassword')}<input type="password" autoComplete="current-password" required value={newDrawerPassword} onChange={e=>setNewDrawerPassword(e.target.value)}/></label>}
     <button disabled={busy}>{t('createDrawer')}</button>
    </form>
    <p>{t('maxDrawers')}</p>
    <p><small>{t('noSalesTransfers')}</small></p>
   </section>}
  </div>}
  <section className="panel"><h2>{t('lastMovements')}</h2>
   {!data?.movements.length&&<p>{t('noMovements')}</p>}
   {data?.movements.map(m=><div key={m.id} className="row line">
    <div><strong>{t(m.kind)}</strong><p>{m.reason}{m.category?` · ${t(categories[m.category]??m.category)}`:''}</p>
     <small>{m.source??t('external')} → {m.target??t('external')} · {t('by')} {m.employee}{m.approver?` · ${t('approvedBy')} ${m.approver}`:''} · {new Date(m.created_at).toLocaleString(locale==='fr'?'fr-TN':locale==='ar'?'ar-TN':'en-GB')}</small>
    </div><strong>{money(m.amount_millimes,locale)}</strong>
   </div>)}
  </section>
 </section>
}
