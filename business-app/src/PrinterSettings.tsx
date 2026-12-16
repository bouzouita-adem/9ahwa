import {useCallback,useEffect,useState} from 'react'
import type {FormEvent} from 'react'
import {api,errorText,money} from './api'
import {useBusinessLocale} from './locale-context'

type Branch={id:number;name:string;active:boolean|number}
type Printer={id:number;branch_id:number|null;name:string;station:'kitchen'|'bar'|'receipt';adapter:'simulated'|'network_escpos';host:string|null;active:boolean|number}
type Route={id:number;branch_id:number|null;scope_key:string;match_key:string;selector_type:string;selector_id:number|null;station:string;printer_id:number;active:boolean|number;printer_name:string}
type Job={id:number;branch_id:number|null;printer_id:number|null;printer_name:string|null;actor_name:string|null;source_type:string;source_id:number|null;ticket_type:string;station:string;status:string;location:string;amount_millimes:number|null;payment_method:'cash'|'card_terminal'|null;lines:{name:string;quantity:number;station:string;options:{group_name:string|null;name:string}[]}[];changes:{name:string;previous_quantity:number;quantity:number}[];attempt_count:number;max_attempts:number;last_error:string|null;created_at:string;printed_at:string|null;sent_at:string|null}
type PrinterAuditEvent={id:number;event_type:string;actor_name:string|null;details:Record<string,string|number|boolean|null>;created_at:string}
type Snapshot={branches:Branch[];printers:Printer[];routes:Route[];categories:{id:number;name:string}[];products:{id:number;name:string;station:string}[];jobs:Job[];audit_events:PrinterAuditEvent[];physical_output_enabled:boolean}
type Props={token:string;lite?:boolean;active?:boolean}
const stationMessageKeys:Record<Printer['station'],string>={kitchen:'role_kitchen',bar:'role_bar',receipt:'printer_counter'}
const statusMessageKeys:Record<string,string>={queued:'printer_status_queued',printing:'printer_status_printing',printed:'printer_status_printed',sent:'printer_status_sent',delivery_unknown:'printer_status_delivery_unknown',failed:'printer_status_failed',blocked:'printer_status_blocked'}
const errorMessageKeys:Record<string,string>={TAKEAWAY_PAYMENT_REQUIRED:'printer_error_takeaway_payment',NO_PRINTER_ROUTE:'printer_error_no_route',PRINTER_INACTIVE:'printer_error_inactive',BRANCH_INACTIVE:'printer_error_branch',PRINTER_CONFIGURATION_MISMATCH:'printer_error_mismatch',PRINT_WORKER_TIMEOUT:'printer_error_timeout',PRINT_WORKER_RECOVERED:'printer_error_recovered',PRINT_ADAPTER_FAILED:'printer_error_adapter',PRINT_PHYSICAL_OUTPUT_DISABLED:'printer_error_disabled',PRINT_DELIVERY_UNKNOWN:'printer_error_delivery_unknown',PRINT_ADDRESS_NOT_ALLOWED:'printer_error_address',PRINT_ENCODING_UNSUPPORTED:'printer_error_encoding',PRINT_CONNECT_FAILED:'printer_error_connect',PRINT_CONFIGURATION_INVALID:'printer_error_config',PRINT_TICKET_INVALID:'printer_error_ticket'}
const ticketTypeMessageKeys:Record<string,string>={preparation:'printer_preparation',cancellation:'printer_cancellation',modification:'printer_modification',receipt:'printer_payment',test:'printer_test_ticket'}
const auditEventMessageKeys:Record<string,string>={branch_created:'printer_audit_branch_created',branch_updated:'printer_audit_branch_updated',printer_created:'printer_audit_created',printer_updated:'printer_audit_updated',route_saved:'printer_audit_route_saved',route_deleted:'printer_audit_route_deleted',print_retry_confirmed:'printer_audit_retry',print_sent:'printer_audit_sent',print_delivery_unknown:'printer_audit_unknown',print_blocked:'printer_audit_blocked'}

export default function PrinterSettings({token,lite=false,active=true}:Props){
 const {locale,t}=useBusinessLocale()
 const dateLabel=(value:string)=>new Date(value).toLocaleString(locale==='fr'?'fr-TN':locale==='ar'?'ar-TN':'en-GB')
 const [data,setData]=useState<Snapshot|null>(null)
 const [error,setError]=useState('');const [notice,setNotice]=useState('');const [busy,setBusy]=useState(false)
 const [station,setStation]=useState<'kitchen'|'bar'|'receipt'>('kitchen')
 const [printerAdapter,setPrinterAdapter]=useState<'simulated'|'network_escpos'>('simulated')
 const [selector,setSelector]=useState<'station'|'category'|'product'>('station')
 const [scope,setScope]=useState('')
 const refresh=useCallback(async()=>{try{setData(await api<Snapshot>('/business/printing','GET',undefined,token))}catch(e){setError(errorText(e))}},[token])
 useEffect(()=>{if(!active)return;const initial=window.setTimeout(()=>void refresh(),0);const timer=window.setInterval(()=>void refresh(),7000);return()=>{window.clearTimeout(initial);window.clearInterval(timer)}},[active,refresh])
 async function act(path:string,method:string,body?:unknown){setBusy(true);setError('');setNotice('');try{await api(path,method,body,token);await refresh();setNotice(t('printer_config_saved'));return true}catch(e){setError(errorText(e));return false}finally{setBusy(false)}}
 async function form(e:FormEvent<HTMLFormElement>,path:string,method:string,build:(form:FormData)=>unknown){e.preventDefault();const el=e.currentTarget;if(await act(path,method,build(new FormData(el))))el.reset()}
 const activePrinters=(data?.printers??[]).filter(p=>p.active&&p.station===station&&(scope===''?p.branch_id===null:(p.branch_id===null||p.branch_id===Number(scope))))
 return <section className="stack">
  <header><div className="eyebrow">{t('printer_locale_setup')}</div><h2>{t('printer_title')}</h2><p>{data?.physical_output_enabled?t('printer_network_notice'):t('printer_simulated_notice')}</p></header>
  {error&&<div className="error" role="alert">{error}</div>}{notice&&<div className="success" role="status">{notice}</div>}
  {!lite&&<section className="panel stack"><h3>{t('printer_branches')}</h3><p>{t('printer_global_scope')}</p>
   <form className="row" onSubmit={e=>void form(e,'/business/printing/branches','POST',f=>({name:f.get('name')}))}><input aria-label={t('printer_branch_name')} name="name" placeholder={t('printer_branch_name')} required maxLength={100}/><button disabled={busy}>{t('printer_add')}</button></form>
   {!data?.branches.length&&<small>{t('printer_no_branches')}</small>}{data?.branches.map(branch=><div className="row line" key={branch.id}><strong>{branch.name}</strong><button className="secondary" disabled={busy} onClick={()=>void act(`/business/printing/branches/${branch.id}`,'PATCH',{active:!branch.active})}>{branch.active?t('printer_deactivate'):t('printer_reactivate')}</button></div>)}
  </section>}
  <div className="split">
   <section className="panel stack"><h3>{t('printer_devices')}</h3><form className="stack" onSubmit={e=>void form(e,'/business/printing/printers','POST',f=>({name:f.get('name'),station:f.get('station'),branch_id:f.get('branch_id')?Number(f.get('branch_id')):null,adapter:printerAdapter,host:printerAdapter==='network_escpos'?f.get('host'):null}))}>
    <label>{t('printer_name')}<input name="name" placeholder={t('printer_main_kitchen')} required maxLength={100}/></label><label>{t('printer_station')}<select name="station"><option value="kitchen">{t('role_kitchen')}</option><option value="bar">{t('role_bar')}</option><option value="receipt">{t('printer_counter')}</option></select></label>
    {data?.physical_output_enabled&&<><label>{t('printer_adapter')}<select value={printerAdapter} onChange={e=>setPrinterAdapter(e.target.value as typeof printerAdapter)}><option value="simulated">{t('printer_simulation')}</option><option value="network_escpos">{t('printer_network')}</option></select></label>{printerAdapter==='network_escpos'&&<label>{t('printer_network_host')}<input name="host" required inputMode="decimal" pattern="(?:[0-9]{1,3}\.){3}[0-9]{1,3}" placeholder="192.168.1.25"/></label>}</>}
    {!lite&&<label>{t('printer_branch')}<select name="branch_id"><option value="">{t('printer_all_branches')}</option>{data?.branches.filter(b=>b.active).map(b=><option key={b.id} value={b.id}>{b.name}</option>)}</select></label>}<button disabled={busy}>{printerAdapter==='network_escpos'?t('printer_add_device'):t('printer_add_simulated')}</button></form>
    {data?.printers.map(printer=><div className="row line" key={printer.id}><div><strong>{printer.name}</strong><p>{t(stationMessageKeys[printer.station])} · {printer.branch_id?data.branches.find(b=>b.id===printer.branch_id)?.name??t('printer_branch'):''} · {printer.adapter==='simulated'?t('printer_simulation'):`${t('printer_network')} ${printer.host??''}`}</p></div><div className="row"><button className="secondary" disabled={busy||!printer.active} onClick={()=>void act(`/business/printing/printers/${printer.id}/test`,'POST')}>{t('printer_test')}</button><button className="secondary" disabled={busy} onClick={()=>void act(`/business/printing/printers/${printer.id}`,'PATCH',{active:!printer.active})}>{printer.active?t('printer_deactivate'):t('printer_reactivate')}</button></div></div>)}
   </section>
   <section className="panel stack"><h3>{t('printer_routing')}</h3><p>{t('printer_precedence')}</p>
    <form className="stack" onSubmit={e=>void form(e,'/business/printing/routes','POST',f=>({branch_id:f.get('branch_id')?Number(f.get('branch_id')):null,selector_type:f.get('selector_type'),selector_id:selector==='station'?null:Number(f.get('selector_id')),station:f.get('station'),printer_id:Number(f.get('printer_id'))}))}>
     {!lite&&<label>{t('printer_scope')}<select value={scope} onChange={e=>setScope(e.target.value)} name="branch_id"><option value="">{t('printer_global_rule')}</option>{data?.branches.filter(b=>b.active).map(b=><option key={b.id} value={b.id}>{b.name}</option>)}</select></label>}
     <label>{t('printer_rule_type')}<select name="selector_type" value={selector} onChange={e=>setSelector(e.target.value as typeof selector)}><option value="station">{t('printer_station')}</option><option value="category">{t('printer_category')}</option><option value="product">{t('printer_product')}</option></select></label>
     {selector!=='station'&&<label>{t(selector==='product'?'printer_product':'printer_category')}<select name="selector_id" required defaultValue="">{(selector==='product'?data?.products:data?.categories)?.map(item=><option key={item.id} value={item.id}>{item.name}</option>)}</select></label>}
     <label>{t('printer_station')}<select name="station" value={station} onChange={e=>setStation(e.target.value as typeof station)}><option value="kitchen">{t('role_kitchen')}</option><option value="bar">{t('role_bar')}</option><option value="receipt">{t('printer_counter')}</option></select></label>
     <label>{t('printer_active_device')}<select name="printer_id" required defaultValue=""><option value="" disabled>{t('printer_choose')}</option>{activePrinters.map(p=><option key={p.id} value={p.id}>{p.name}</option>)}</select></label>
     <button disabled={busy||!activePrinters.length}>{t('printer_save_route')}</button>
    </form>
    {data?.routes.map(route=><div className="row line" key={route.id}><span>{route.scope_key==='restaurant'?t('printer_restaurant'):data.branches.find(b=>b.id===route.branch_id)?.name??t('printer_branch')} · {route.match_key} → {route.printer_name}</span><button className="danger" disabled={busy} onClick={()=>void act(`/business/printing/routes/${route.id}`,'DELETE')}>{t('printer_remove')}</button></div>)}
   </section>
  </div>
  <section className="panel stack"><div className="row"><h3>{t('printer_queue_history')}</h3><button className="secondary" onClick={()=>void refresh()}>{t('printer_refresh')}</button></div>
   {!data?.jobs.length&&<p>{t('printer_no_jobs')}</p>}
   {data?.jobs.map(job=><article className="panel stack" key={job.id}><div className="row"><strong>{job.location} · {ticketTypeMessageKeys[job.ticket_type]?t(ticketTypeMessageKeys[job.ticket_type]):job.ticket_type}</strong><span className="pill">{statusMessageKeys[job.status]?t(statusMessageKeys[job.status]):job.status}</span></div>
    <small>{stationMessageKeys[job.station as keyof typeof stationMessageKeys]?t(stationMessageKeys[job.station as keyof typeof stationMessageKeys]):job.station} · {job.printer_name??t('printer_none')} · {dateLabel(job.created_at)}{job.actor_name?` · ${job.actor_name}`:''}</small>
    {job.amount_millimes!==null&&<p>{t('printer_amount')} : {money(job.amount_millimes,locale)} · {job.payment_method==='cash'?t('printer_cash'):t('printer_card_confirmed')}</p>}
    {job.changes.length>0?job.changes.map((change,index)=><div className="line" key={index}><strong>{change.name}</strong><p>{change.previous_quantity} → {change.quantity===0?t('printer_removed'):change.quantity}</p></div>):job.lines.map((line,index)=><div className="line" key={index}><strong>{line.quantity} × {line.name}</strong>{line.options.map((option,i)=><small className="block" key={i}>{option.group_name?`${option.group_name} : `:''}{option.name}</small>)}</div>)}
    {job.last_error&&<small className="error">{errorMessageKeys[job.last_error]?t(errorMessageKeys[job.last_error]):t('printer_processing_error')}</small>}
    {(job.status==='failed'||job.status==='blocked'||job.status==='delivery_unknown')&&<div className="row"><select aria-label={t('printer_reassign')} id={`retry-printer-${job.id}`} disabled={lite&&job.last_error==='TAKEAWAY_PAYMENT_REQUIRED'} defaultValue={job.printer_id??''}><option value="" disabled>{t('printer_choose_device')}</option>{(data.printers??[]).filter(p=>p.active&&p.station===job.station&&(job.branch_id===null?p.branch_id===null:(p.branch_id===job.branch_id||p.branch_id===null))).map(p=><option key={p.id} value={p.id}>{p.name}</option>)}</select><button disabled={busy||(lite&&job.last_error==='TAKEAWAY_PAYMENT_REQUIRED')} onClick={()=>{if(job.status==='delivery_unknown'&&!window.confirm(t('printer_confirm_not_printed')))return;const select=document.getElementById(`retry-printer-${job.id}`) as HTMLSelectElement|null;void act(`/business/printing/jobs/${job.id}/retry`,'POST',{printer_id:select?.value?Number(select.value):null,...(job.status==='delivery_unknown'?{confirmed_not_printed:true}:{})})}}>{t('printer_retry')}</button></div>}
    <small>{t('printer_attempts')} : {job.attempt_count}/{job.max_attempts} · {job.status==='printed'?t('printer_simulated_ticket'):job.status==='sent'?t('printer_network_sent'):''}</small>
   </article>)}
  </section>
  <section className="panel stack"><h3>{t('printer_audit_title')}</h3>
   {!data?.audit_events.length&&<p>{t('printer_audit_empty')}</p>}
   {data?.audit_events.map(event=><article className="line" key={event.id}><strong>{t(auditEventMessageKeys[event.event_type]??'printer_audit_other')}</strong><small>{dateLabel(event.created_at)}{event.actor_name?` · ${event.actor_name}`:''}</small><small>{Object.entries(event.details).map(([key,value])=>`${key}: ${String(value)}`).join(' · ')}</small></article>)}
  </section>
 </section>
}
