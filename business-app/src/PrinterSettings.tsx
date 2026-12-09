import {useCallback,useEffect,useState} from 'react'
import type {FormEvent} from 'react'
import {api,errorText,money} from './api'

type Branch={id:number;name:string;active:boolean|number}
type Printer={id:number;branch_id:number|null;name:string;station:'kitchen'|'bar'|'receipt';adapter:'simulated';active:boolean|number}
type Route={id:number;branch_id:number|null;scope_key:string;match_key:string;selector_type:string;selector_id:number|null;station:string;printer_id:number;active:boolean|number;printer_name:string}
type Job={id:number;branch_id:number|null;printer_id:number|null;printer_name:string|null;actor_name:string|null;source_type:string;source_id:number|null;ticket_type:string;station:string;status:string;location:string;amount_millimes:number|null;payment_method:'cash'|'card_terminal'|null;lines:{name:string;quantity:number;station:string;options:{group_name:string|null;name:string}[]}[];changes:{name:string;previous_quantity:number;quantity:number}[];attempt_count:number;max_attempts:number;last_error:string|null;created_at:string;printed_at:string|null}
type Snapshot={branches:Branch[];printers:Printer[];routes:Route[];categories:{id:number;name:string}[];products:{id:number;name:string;station:string}[];jobs:Job[];physical_output_enabled:boolean}
type Props={token:string}
const stations={kitchen:'Cuisine',bar:'Bar',receipt:'Comptoir'}
const statuses:Record<string,string>={queued:'En attente',printing:'En cours',printed:'Simulé',failed:'Échec',blocked:'Bloqué'}
const errors:Record<string,string>={NO_PRINTER_ROUTE:'Aucun routage correspondant',PRINTER_INACTIVE:'Imprimante inactive',BRANCH_INACTIVE:'Succursale inactive',PRINTER_CONFIGURATION_MISMATCH:'Configuration incompatible',PRINT_WORKER_TIMEOUT:'Délai du traitement dépassé',PRINT_WORKER_RECOVERED:'Traitement repris',PRINT_ADAPTER_FAILED:'Échec de l’adaptateur'}

export default function PrinterSettings({token}:Props){
 const [data,setData]=useState<Snapshot|null>(null)
 const [error,setError]=useState('');const [notice,setNotice]=useState('');const [busy,setBusy]=useState(false)
 const [station,setStation]=useState<'kitchen'|'bar'|'receipt'>('kitchen')
 const [selector,setSelector]=useState<'station'|'category'|'product'>('station')
 const [scope,setScope]=useState('')
 const refresh=useCallback(async()=>{try{setData(await api<Snapshot>('/business/printing','GET',undefined,token))}catch(e){setError(errorText(e))}},[token])
 useEffect(()=>{void refresh();const timer=setInterval(()=>void refresh(),7000);return()=>clearInterval(timer)},[refresh])
 async function act(path:string,method:string,body?:unknown){setBusy(true);setError('');setNotice('');try{await api(path,method,body,token);await refresh();setNotice('Configuration enregistrée.');return true}catch(e){setError(errorText(e));return false}finally{setBusy(false)}}
 async function form(e:FormEvent<HTMLFormElement>,path:string,method:string,build:(form:FormData)=>unknown){e.preventDefault();const el=e.currentTarget;if(await act(path,method,build(new FormData(el))))el.reset()}
 const activePrinters=(data?.printers??[]).filter(p=>Boolean(p.active)&&p.station===station&&(scope===''?p.branch_id===null:(p.branch_id===null||p.branch_id===Number(scope))))
 return <section className="stack">
  <header><div className="eyebrow">Pack 07 · Configuration locale</div><h2>Impression et succursales</h2><p>Les billets et diagnostics sont simulés. Aucune imprimante physique n’est pilotée dans cette version.</p></header>
  {error&&<div className="error" role="alert">{error}</div>}{notice&&<div className="success" role="status">{notice}</div>}
  <section className="panel stack"><h3>Succursales</h3><p>Sans succursale, les tables et commandes restent au périmètre global du restaurant.</p>
   <form className="row" onSubmit={e=>void form(e,'/business/printing/branches','POST',f=>({name:f.get('name')}))}><input name="name" placeholder="Nom de la succursale" required maxLength={100}/><button disabled={busy}>Ajouter</button></form>
   {!data?.branches.length&&<small>Aucune succursale configurée.</small>}{data?.branches.map(branch=><div className="row line" key={branch.id}><strong>{branch.name}</strong><button className="secondary" disabled={busy} onClick={()=>void act(`/business/printing/branches/${branch.id}`,'PATCH',{active:!Boolean(branch.active)})}>{branch.active?'Désactiver':'Réactiver'}</button></div>)}
  </section>
  <div className="split">
   <section className="panel stack"><h3>Imprimantes simulées</h3><form className="stack" onSubmit={e=>void form(e,'/business/printing/printers','POST',f=>({name:f.get('name'),station:f.get('station'),branch_id:f.get('branch_id')?Number(f.get('branch_id')):null}))}>
    <label>Nom<input name="name" placeholder="Cuisine principale" required maxLength={100}/></label><label>Poste<select name="station"><option value="kitchen">Cuisine</option><option value="bar">Bar</option><option value="receipt">Comptoir</option></select></label>
    <label>Succursale<select name="branch_id"><option value="">Toutes les succursales</option>{data?.branches.filter(b=>b.active).map(b=><option key={b.id} value={b.id}>{b.name}</option>)}</select></label><button disabled={busy}>Ajouter l’imprimante simulée</button></form>
    {data?.printers.map(printer=><div className="row line" key={printer.id}><div><strong>{printer.name}</strong><p>{stations[printer.station]} · {printer.branch_id?data.branches.find(b=>b.id===printer.branch_id)?.name??'Succursale':''} · simulation</p></div><div className="row"><button className="secondary" disabled={busy||!printer.active} onClick={()=>void act(`/business/printing/printers/${printer.id}/test`,'POST')}>Tester</button><button className="secondary" disabled={busy} onClick={()=>void act(`/business/printing/printers/${printer.id}`,'PATCH',{active:!Boolean(printer.active)})}>{printer.active?'Désactiver':'Réactiver'}</button></div></div>)}
   </section>
   <section className="panel stack"><h3>Routage de préparation</h3><p>Priorité au produit, puis à la catégorie, puis au poste. Une règle locale à une succursale prime sur la règle globale.</p>
    <form className="stack" onSubmit={e=>void form(e,'/business/printing/routes','POST',f=>({branch_id:f.get('branch_id')?Number(f.get('branch_id')):null,selector_type:f.get('selector_type'),selector_id:selector==='station'?null:Number(f.get('selector_id')),station:f.get('station'),printer_id:Number(f.get('printer_id'))}))}>
     <label>Succursale<select value={scope} onChange={e=>setScope(e.target.value)} name="branch_id"><option value="">Règle générale</option>{data?.branches.filter(b=>b.active).map(b=><option key={b.id} value={b.id}>{b.name}</option>)}</select></label>
     <label>Type de règle<select name="selector_type" value={selector} onChange={e=>setSelector(e.target.value as typeof selector)}><option value="station">Poste</option><option value="category">Catégorie</option><option value="product">Produit</option></select></label>
     {selector!=='station'&&<label>{selector==='product'?'Produit':'Catégorie'}<select name="selector_id" required defaultValue="">{(selector==='product'?data?.products:data?.categories)?.map(item=><option key={item.id} value={item.id}>{item.name}</option>)}</select></label>}
     <label>Poste<select name="station" value={station} onChange={e=>setStation(e.target.value as typeof station)}><option value="kitchen">Cuisine</option><option value="bar">Bar</option><option value="receipt">Comptoir</option></select></label>
     <label>Imprimante active du périmètre<select name="printer_id" required defaultValue=""><option value="" disabled>Choisir</option>{activePrinters.map(p=><option key={p.id} value={p.id}>{p.name}</option>)}</select></label>
     <button disabled={busy||!activePrinters.length}>Enregistrer le routage</button>
    </form>
    {data?.routes.map(route=><div className="row line" key={route.id}><span>{route.scope_key==='restaurant'?'Restaurant':data.branches.find(b=>b.id===route.branch_id)?.name??'Succursale'} · {route.match_key} → {route.printer_name}</span><button className="danger" disabled={busy} onClick={()=>void act(`/business/printing/routes/${route.id}`,'DELETE')}>Retirer</button></div>)}
   </section>
  </div>
  <section className="panel stack"><div className="row"><h3>File et historique des tickets</h3><button className="secondary" onClick={()=>void refresh()}>Actualiser</button></div>
   {!data?.jobs.length&&<p>Aucun ticket enregistré. Les commandes acceptées sans routage restent signalées comme bloquées.</p>}
   {data?.jobs.map(job=><article className="panel stack" key={job.id}><div className="row"><strong>{job.location} · {job.ticket_type==='preparation'?'Préparation':job.ticket_type==='cancellation'?'Annulation':job.ticket_type==='modification'?'Modification':job.ticket_type==='receipt'?'Paiement':'Test'}</strong><span className="pill">{statuses[job.status]??job.status}</span></div>
    <small>{stations[job.station as keyof typeof stations]??job.station} · {job.printer_name??'Aucune imprimante'} · {new Date(job.created_at).toLocaleString('fr-TN')}{job.actor_name?` · ${job.actor_name}`:''}</small>
    {job.amount_millimes!==null&&<p>Montant : {money(job.amount_millimes)} · {job.payment_method==='cash'?'Espèces':'TPE confirmé'}</p>}
    {job.changes.length>0?job.changes.map((change,index)=><div className="line" key={index}><strong>{change.name}</strong><p>{change.previous_quantity} → {change.quantity===0?'retiré':change.quantity}</p></div>):job.lines.map((line,index)=><div className="line" key={index}><strong>{line.quantity} × {line.name}</strong>{line.options.map((option,i)=><small className="block" key={i}>{option.group_name?`${option.group_name} : `:''}{option.name}</small>)}</div>)}
    {job.last_error&&<small className="error">{errors[job.last_error]??'Erreur de traitement'}</small>}
    {(job.status==='failed'||job.status==='blocked')&&<div className="row"><select aria-label="Réaffecter l’imprimante" id={`retry-printer-${job.id}`} defaultValue={job.printer_id??''}><option value="" disabled>Choisir une imprimante</option>{(data.printers??[]).filter(p=>Boolean(p.active)&&p.station===job.station&&(job.branch_id===null?p.branch_id===null:(p.branch_id===job.branch_id||p.branch_id===null))).map(p=><option key={p.id} value={p.id}>{p.name}</option>)}</select><button disabled={busy} onClick={()=>{const select=document.getElementById(`retry-printer-${job.id}`) as HTMLSelectElement|null;void act(`/business/printing/jobs/${job.id}/retry`,'POST',{printer_id:select?.value?Number(select.value):null})}}>Relancer</button></div>}
    <small>Tentatives : {job.attempt_count}/{job.max_attempts} · {job.status==='printed'?'Ticket simulé; aucune sortie physique.':''}</small>
   </article>)}
  </section>
 </section>
}
