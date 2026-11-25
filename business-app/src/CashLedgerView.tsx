import {useCallback,useEffect,useRef,useState} from 'react'
import type {FormEvent} from 'react'
import {api,errorText,money} from './api'

type Drawer={id:number;name:string;is_default:boolean|number;active:boolean|number;balance_millimes:number}
type Movement={id:number;kind:string;amount_millimes:number;category:string|null;reason:string;created_at:string;employee:string;approver:string|null;source:string|null;target:string|null}
type Approver={id:number;name:string;role:string}
type Overview={drawers:Drawer[];movements:Movement[];approvers:Approver[];approval_threshold_millimes:number;pack05_financial_active:boolean|number;eligible_manager_count:number}
type Props={token:string;role:string}
const kindNames:Record<string,string>={deposit:'Apport de fonds',expense:'Dépense',withdrawal:'Retrait',transfer:'Transfert entre caisses'}
const categories:Record<string,string>={supplies:'Fournitures',maintenance:'Maintenance',utilities:'Charges',other:'Autre'}
function toMillimes(raw:string):number|null{
 const normalized=raw.trim().replace(',','.')
 if(!/^\d+(?:\.\d{1,3})?$/.test(normalized))return null
 const [dinars,part='']=normalized.split('.')
 const value=Number(dinars)*1000+Number(part.padEnd(3,'0'))
 return Number.isSafeInteger(value)&&value>=1&&value<=100_000_000?value:null
}
export default function CashLedgerView({token,role}:Props){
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
 useEffect(()=>{void refresh();const timer=setInterval(()=>void refresh(),10000);return()=>clearInterval(timer)},[refresh])
 const drawers=data?.drawers.filter(d=>Boolean(d.active))??[]
 const src=Number(source)||drawers[0]?.id||0
 const possibleTargets=kind==='transfer'?drawers.filter(d=>d.id!==src):drawers
 const dst=Number(target)||possibleTargets[0]?.id||0
 const parsedAmount=toMillimes(amount)
 const needsApproval=Boolean(data?.pack05_financial_active)&&kind!=='deposit'&&parsedAmount!==null&&parsedAmount>=Number(data?.approval_threshold_millimes??0)
 async function setMyApprovalPin(e:FormEvent<HTMLFormElement>){
  e.preventDefault();setBusy(true);setError('');setNotice('')
  try{await api('/business/cash/approval-pin','POST',{current_password:pinPassword,approval_pin:newPin},token)
   setPinPassword('');setNewPin('');await refresh();setNotice('PIN manager configuré.')
  }catch(e){setError(errorText(e))}finally{setBusy(false)}
 }
 async function saveApprovalPolicy(e:FormEvent<HTMLFormElement>){
  e.preventDefault();const millimes=toMillimes(threshold)
  if(millimes===null&&threshold.trim()!=='0'){setError('Seuil invalide.');return}
  setBusy(true);setError('');setNotice('')
  try{await api('/business/cash/approval-policy','PATCH',{approval_threshold_millimes:millimes??0},token);await refresh();setNotice('Seuil d’approbation enregistré.')}
  catch(e){setError(errorText(e))}finally{setBusy(false)}
 }
 async function activatePack05(e:FormEvent<HTMLFormElement>){
  e.preventDefault();setBusy(true);setError('');setNotice('')
  try{await api('/business/pack05/activate','POST',{current_password:activationPassword},token);setActivationPassword('');await refresh();setNotice('Pack 05 activé pour cet établissement.')}
  catch(e){setError(errorText(e))}finally{setBusy(false)}
 }
 async function addDrawer(e:FormEvent<HTMLFormElement>){
  e.preventDefault();if(!newDrawer.trim())return
  setBusy(true);setError('');setNotice('')
  try{await api('/business/cash/drawers','POST',{name:newDrawer.trim()},token);setNewDrawer('');await refresh();setNotice('Caisse créée.')}
  catch(e){setError(errorText(e))}finally{setBusy(false)}
 }
 async function addMovement(e:FormEvent<HTMLFormElement>){
  e.preventDefault()
  const millimes=toMillimes(amount)
  if(millimes===null){setError('Montant positif en DT (3 décimales maximum, 100 000 DT maximum).');return}
  const payload={kind,source_drawer_id:kind==='deposit'?null:src,target_drawer_id:['deposit','transfer'].includes(kind)?dst:null,
   amount_millimes:millimes,category:kind==='expense'?category:null,reason:reason.trim(),
   ...(needsApproval?{approver_id:Number(approverId),approval_pin:approvalPin}:{})}
  if(!payload.reason||payload.reason.length<3||!src&&!['deposit'].includes(kind)||!dst&&['deposit','transfer'].includes(kind)){
   setError('Complétez le motif et choisissez les caisses.');return
  }
  if(kind==='transfer'&&src===dst){setError('Le transfert doit utiliser deux caisses distinctes.');return}
  const fingerprint=JSON.stringify(payload)
  if(!pending.current||pending.current.fingerprint!==fingerprint)pending.current={fingerprint,id:crypto.randomUUID()}
  setBusy(true);setError('');setNotice('')
  try{
   const result=await api<{duplicate:boolean}>('/business/cash/movements','POST',{...payload,request_id:pending.current.id},token)
   pending.current=null;setAmount('');setReason('');setApprovalPin('');await refresh()
   setNotice(result.duplicate?'Opération déjà enregistrée (pas de doublon).':'Mouvement enregistré.')
  }catch(e){setApprovalPin('');setError(errorText(e))}finally{setBusy(false)}
 }
 return <section className="stack">
  <div className="panel">
   <div className="row"><h2>Caisses & mouvements d’espèces</h2><small>Rafraîchissement toutes les 10 s</small></div>
   <p>Soldes théoriques cumulés : recettes en espèces, apports, dépenses, retraits et transferts. Les paiements par TPE ne rentrent pas dans les espèces.</p>
   {error&&<div className="error" role="alert">{error}</div>}
   {notice&&<div className="success">{notice}</div>}
   <div className="grid">{(data?.drawers??[]).map(d=><article key={d.id} className="panel">
    <small>{d.is_default?'Caisse principale':'Caisse supplémentaire'}</small>
    <h3>{d.name}</h3><div className="metric">{money(d.balance_millimes)}</div>
    <small>Solde calculé, à comparer au comptage réel.</small>
   </article>)}</div>
   {!data&&<p>Chargement des caisses…</p>}
  </div>
  {['owner','manager'].includes(role)&&<section className="panel stack">
   <h2>Mon PIN d’approbation</h2>
   <form className="row" onSubmit={e=>void setMyApprovalPin(e)}>
    <label>Mot de passe actuel<input type="password" autoComplete="current-password" required value={pinPassword} onChange={e=>setPinPassword(e.target.value)}/></label>
    <label>Nouveau PIN à 6 chiffres<input type="password" inputMode="numeric" autoComplete="new-password" pattern="[0-9]{6}" maxLength={6} required value={newPin} onChange={e=>setNewPin(e.target.value)}/></label>
    <button disabled={busy}>Enregistrer le PIN</button>
   </form>
  </section>}
  {isOwner&&<section className="panel stack">
   <h2>Pack 05 — Approbations financières</h2>
   {data?.pack05_financial_active?<div className="success">Pack 05 est actif. Les approbations suivent le seuil configuré.</div>:<><p>Pack 05 est inactif. Le workflow de caisse Pack 04 continue. L’activation exige un manager distinct ayant accepté son invitation et configuré son PIN.</p>
    {Number(data?.eligible_manager_count??0)===0?<div className="error">Aucun manager éligible. Invitez un manager dans l’onglet Équipe, puis demandez-lui d’accepter le lien et de configurer ses identifiants.</div>:<form className="row" onSubmit={e=>void activatePack05(e)}><label>Votre mot de passe propriétaire<input type="password" autoComplete="current-password" required value={activationPassword} onChange={e=>setActivationPassword(e.target.value)}/></label><button disabled={busy}>Activer Pack 05</button></form>}
   </>}
   <p>{data?.eligible_manager_count??0} manager(s) actif(s) avec invitation acceptée et PIN configuré.</p>
  </section>}
  {isOwner&&<section className="panel stack">
   <h2>Seuil d’approbation</h2>
   <p>Zéro exige une approbation pour chaque dépense, retrait et transfert.</p>
   <form className="row" onSubmit={e=>void saveApprovalPolicy(e)}>
    <label>Seuil (DT)<input inputMode="decimal" value={threshold} onChange={e=>setThreshold(e.target.value)} required/></label>
    <button disabled={busy}>Enregistrer le seuil</button>
   </form>
  </section>}
  {canInitiate&&<div className="split">
   <section className="panel">
    <h2>Nouveau mouvement</h2>
    <form className="stack" onSubmit={e=>void addMovement(e)}>
     <label>Type d’opération</label>
     <select value={kind} onChange={e=>{setKind(e.target.value);setSource('');setTarget('')}}>{Object.entries(kindNames).filter(([value])=>isOwner||value!=='deposit').map(([value,label])=><option key={value} value={value}>{label}</option>)}</select>
     {kind!=='deposit'&&<><label>Caisse source</label><select value={src||''} onChange={e=>{setSource(e.target.value);setTarget('')}}>{drawers.map(d=><option key={d.id} value={d.id}>{d.name}</option>)}</select></>}
     {['deposit','transfer'].includes(kind)&&<><label>Caisse destination</label><select value={dst||''} onChange={e=>setTarget(e.target.value)}>{possibleTargets.map(d=><option key={d.id} value={d.id}>{d.name}</option>)}</select></>}
     {kind==='expense'&&<><label>Catégorie</label><select value={category} onChange={e=>setCategory(e.target.value)}>{Object.entries(categories).map(([value,label])=><option key={value} value={value}>{label}</option>)}</select></>}
     <label>Montant (DT)</label><input type="text" inputMode="decimal" placeholder="30,000" value={amount} onChange={e=>setAmount(e.target.value)} required maxLength={12}/>
     <label>Motif</label><input value={reason} onChange={e=>setReason(e.target.value)} required minLength={3} maxLength={255} placeholder="Pourquoi ce mouvement ?"/>
     {needsApproval&&<><label>Manager approbateur</label><select required value={approverId} onChange={e=>setApproverId(e.target.value)}><option value="">Choisir un approbateur</option>{(data?.approvers??[]).map(person=><option key={person.id} value={person.id}>{person.name}</option>)}</select>{!data?.approvers.length&&<div className="error">Aucun approbateur distinct avec PIN. Demandez à un autre propriétaire ou à un manager autorisé de configurer son PIN.</div>}<label>PIN manager</label><input type="password" inputMode="numeric" autoComplete="off" pattern="[0-9]{6}" maxLength={6} required value={approvalPin} onChange={e=>setApprovalPin(e.target.value)}/></>}
     <button disabled={busy||!data||!drawers.length}>Enregistrer le mouvement</button>
    </form>
    <p><small>{!data?.pack05_financial_active?'Pack 04 est actif jusqu’à activation explicite de Pack 05.':data.approval_threshold_millimes===0?'Une personne distincte doit approuver chaque dépense, retrait ou transfert.':'Les dépenses, retraits et transferts atteignant le seuil configuré exigent une approbation manager.'}</small></p>
   </section>
   {isOwner&&<section className="panel"><h2>Nouvelle caisse</h2>
    <form className="stack" onSubmit={e=>void addDrawer(e)}>
     <label>Nom de la caisse</label>
     <input value={newDrawer} onChange={e=>setNewDrawer(e.target.value)} maxLength={80} required placeholder="Caisse Terrasse"/>
     <button disabled={busy}>Créer la caisse</button>
    </form>
    <p>Maximum 20 caisses. Affectez la caisse choisie au paiement en espèces dans l’onglet « Caisse ».</p>
    <p><small>Les apports de monnaie ne sont pas des ventes. Les transferts n’ajoutent pas de revenu.</small></p>
   </section>}
  </div>}
  <section className="panel"><h2>50 derniers mouvements</h2>
   {!data?.movements.length&&<p>Aucun mouvement pour le moment.</p>}
   {data?.movements.map(m=><div key={m.id} className="row line">
    <div><strong>{kindNames[m.kind]??m.kind}</strong><p>{m.reason}{m.category?` · ${categories[m.category]??m.category}`:''}</p>
     <small>{m.source??'Extérieur'} → {m.target??'Extérieur'} · Par {m.employee}{m.approver?' · Approuvé par '+m.approver:''} · {new Date(m.created_at).toLocaleString('fr-TN')}</small>
    </div><strong>{money(m.amount_millimes)}</strong>
   </div>)}
  </section>
 </section>
}
