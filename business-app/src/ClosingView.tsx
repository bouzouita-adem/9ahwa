import {useCallback,useEffect,useRef,useState} from 'react'
import type {FormEvent} from 'react'
import {api,errorText,money,secureUuidV4} from './api'
import {useBusinessLocale} from './locale-context'

type Drawer={id:number;name:string;active:boolean;opening_millimes:number;cash_received_millimes:number;deposits_millimes:number;expenses_millimes:number;withdrawals_millimes:number;transfers_in_millimes:number;transfers_out_millimes:number;expected_millimes:number}
type Summary={orders_count:number;sales_millimes:number;cash_received_millimes:number;card_terminal_millimes:number;other_payments_millimes:number;expenses_millimes:number;withdrawals_millimes:number;deposits_millimes:number;internal_transfers_millimes:number;pending_orders_count:number;unpaid_visits_count:number;unpaid_millimes:number}
type Report={business_date:string;cutoff_time:string;timezone:string;window:{start_local:string;end_local:string};summary:Summary;drawers:Drawer[];blockers:string[];complete:boolean}
type Count={name:string;counted_millimes:number;expected_millimes:number;variance_millimes:number}
type Result={status:'preview'|'closed';report:Report;id?:number;counts?:Record<string,Count>;closed_at?:string;closed_by?:number;discrepancy_reason?:string|null;cutoff_editable?:boolean}
type History={id:number;business_date:string;created_at:string;closed_by:string;snapshot_sha256:string}
function parseMillimes(value:string):number|null{
 const match=value.trim().match(/^(\d+)(?:[.,](\d{1,3}))?$/)
 if(!match)return null
 const n=Number(match[1])*1000+Number((match[2]??'').padEnd(3,'0'))
 return Number.isSafeInteger(n)&&n>=0&&n<=100_000_000_000?n:null
}
function csvSafe(value:unknown):string{
 if(typeof value==='number')return String(value)
 let s=String(value??'')
 if(/^[\s]*[-=+@]/.test(s))s="'"+s // Avoid Excel formula execution from restaurant-supplied names.
 return '"'+s.replaceAll('"','""')+'"'
}
type Translator=(key:string,values?:Record<string,string|number>)=>string
const summaryLabelKeys:Record<string,string>={orders_count:'summaryOrders',sales_millimes:'summarySales',cash_received_millimes:'summaryCash',card_terminal_millimes:'summaryCard',other_payments_millimes:'summaryOther',expenses_millimes:'expenses',withdrawals_millimes:'withdrawals',deposits_millimes:'summaryDeposits',internal_transfers_millimes:'summaryTransfers',pending_orders_count:'summaryPending',unpaid_visits_count:'summaryUnpaidVisits',unpaid_millimes:'summaryUnpaid'}
function exportCsv(result:Result,t:Translator){
 const r=result.report
 const lines:unknown[][]=[
  [t('csvTitle')],
  [t('businessDate'),r.business_date],
  [t('csvPeriod'),r.window.start_local,r.window.end_local],
  [t('csvStatus'),t(result.status==='closed'?'closed':'draft')],
  [t('csvIndicator'),t('csvUnits')],
  ...Object.entries(r.summary).map(([k,v])=>[t(summaryLabelKeys[k]??k),v]),
  [],[t('csvDrawer'),t('csvOpening'),t('csvCash'),t('csvDeposits'),t('csvExpenses'),t('csvWithdrawals'),t('csvTransfersIn'),t('csvTransfersOut'),t('csvExpected'),t('csvCounted'),t('csvVariance')],
  ...r.drawers.map(d=>[d.name,d.opening_millimes,d.cash_received_millimes,d.deposits_millimes,d.expenses_millimes,d.withdrawals_millimes,d.transfers_in_millimes,d.transfers_out_millimes,d.expected_millimes,result.counts?.[String(d.id)]?.counted_millimes??'',result.counts?.[String(d.id)]?.variance_millimes??'']),
  [],[t('csvReason'),result.discrepancy_reason??''],
 ]
 const csv='\ufeff'+lines.map(row=>row.map(csvSafe).join(';')).join('\r\n')
 const url=URL.createObjectURL(new Blob([csv],{type:'text/csv;charset=utf-8;'}))
 const link=document.createElement('a');link.href=url;link.download=`restoflow-closing-${r.business_date}.csv`;document.body.append(link);link.click();link.remove();setTimeout(()=>URL.revokeObjectURL(url),1000)
}
export default function ClosingView({token,readOnly=false,active=true}:{token:string;readOnly?:boolean;active?:boolean}){
 const {locale,t}=useBusinessLocale()
 const fmt=(amount:number)=>money(amount,locale)
 const [result,setResult]=useState<Result|null>(null)
 const [history,setHistory]=useState<History[]>([])
 const [date,setDate]=useState('')
 const [cutoff,setCutoff]=useState('04:00')
 const [counts,setCounts]=useState<Record<string,string>>({})
 const [password,setPassword]=useState('')
 const [reason,setReason]=useState('')
 const [busy,setBusy]=useState(false)
 const [error,setError]=useState('')
 const [notice,setNotice]=useState('')
 const pending=useRef<{fingerprint:string;id:string}|null>(null)
 const load=useCallback(async(when?:string)=>{
  const response=await api<Result>('/business/closing/preview'+(when?'?business_date='+encodeURIComponent(when):''),'GET',undefined,token)
  setResult(response);setDate(response.report.business_date);setCutoff(response.report.cutoff_time)
  setCounts(Object.fromEntries(response.report.drawers.map(d=>[String(d.id),response.counts?.[String(d.id)]?String(response.counts[String(d.id)].counted_millimes/1000).replace('.',','):''])))
  setHistory(await api<History[]>('/business/closing/history','GET',undefined,token))
 },[token])
 useEffect(()=>{let active=true;api<Result>('/business/closing/preview','GET',undefined,token).then(async response=>{
  if(!active)return
  setResult(response);setDate(response.report.business_date);setCutoff(response.report.cutoff_time)
  setCounts(Object.fromEntries(response.report.drawers.map(d=>[String(d.id),response.counts?.[String(d.id)]?String(response.counts[String(d.id)].counted_millimes/1000).replace('.',','):''])))
  const h=await api<History[]>('/business/closing/history','GET',undefined,token);if(active)setHistory(h)
 }).catch(e=>{if(active)setError(errorText(e))});return()=>{active=false}},[token])
 async function preview(e:FormEvent<HTMLFormElement>){e.preventDefault();setError('');setNotice('');setBusy(true);try{await load(date)}catch(e){setError(errorText(e))}finally{setBusy(false)}}
 async function saveCutoff(e:FormEvent<HTMLFormElement>){e.preventDefault();setError('');setNotice('');setBusy(true)
  try{await api('/business/closing/settings','PATCH',{cutoff_time:cutoff},token);await load(date);setNotice(t('saveSchedule'))}catch(e){setError(errorText(e))}finally{setBusy(false)}
 }
 async function openHistory(id:number){setBusy(true);setError('');setNotice('');try{
  const response=await api<Result>('/business/closing/history/'+id,'GET',undefined,token)
  setResult(response);setDate(response.report.business_date)
  setCounts(Object.fromEntries(response.report.drawers.map(d=>[String(d.id),String((response.counts?.[String(d.id)]?.counted_millimes??0)/1000)])))
 }catch(e){setError(errorText(e))}finally{setBusy(false)}}
 async function close(e:FormEvent<HTMLFormElement>){e.preventDefault();if(!result)return
  const verified:Record<string,number>={}
  for(const drawer of result.report.drawers){const val=parseMillimes(counts[String(drawer.id)]??'');if(val===null){setError(t('invalidCount',{drawer:drawer.name}));return}verified[String(drawer.id)]=val}
  const payload={business_date:result.report.business_date,cash_counts:verified,discrepancy_reason:reason.trim()||null,manager_password:password}
  const fingerprint=JSON.stringify(payload)
  if(!pending.current||pending.current.fingerprint!==fingerprint)pending.current={fingerprint,id:secureUuidV4()}
  setBusy(true);setError('');setNotice('')
  try{
   const response=await api<Result>('/business/closing','POST',{...payload,request_id:pending.current.id},token)
   pending.current=null;setPassword('');setReason('');setResult(response)
   setHistory(await api<History[]>('/business/closing/history','GET',undefined,token))
   setNotice(t('closingSaved'))
  }catch(e){setError(errorText(e))}finally{setBusy(false)}
 }
 const report=result?.report
 const drafts=result?.status==='preview'
 const parsedCounts=report?.drawers.map(d=>({id:d.id,actual:parseMillimes(counts[String(d.id)]??''),expected:d.expected_millimes}))??[]
 const difference=parsedCounts.some(c=>c.actual!==null&&c.actual!==c.expected)
 const canClose=drafts&&report?.complete&&report.blockers.length===0
 return <section className="stack rf-closing">
  {active&&<style>{`@media print { body * { visibility: hidden !important; } #rf-close-print, #rf-close-print * { visibility: visible !important; } #rf-close-print { position:absolute !important; left:0; top:0; width:100%; padding:20px; background:white; color:black; } .rf-no-print { display:none !important; } }`}</style>}
  <section className="panel rf-no-print">
   <h2>{t('closingTitle')}</h2>
   <p>{t('closingIntro')}</p>
   {error&&<div className="error" role="alert">{error}</div>}
   {notice&&<div className="success">{notice}</div>}
   <form className="row" onSubmit={e=>void preview(e)}>
    <label htmlFor="rf-business-date">{t('businessDate')}</label>
    <input id="rf-business-date" type="date" value={date} onChange={e=>setDate(e.target.value)} required style={{maxWidth:220}}/>
    <button disabled={busy||!date}>{t('showDay')}</button>
   </form>
   {!readOnly&&result?.cutoff_editable&&<form className="row" onSubmit={e=>void saveCutoff(e)}>
    <label htmlFor="rf-cutoff">{t('dayEnd')}</label>
    <input id="rf-cutoff" type="time" value={cutoff} onChange={e=>setCutoff(e.target.value)} required style={{maxWidth:150}}/>
    <button className="secondary" disabled={busy}>{t('saveSchedule')}</button>
   </form>}
   <small>{t('cutoffNote')}</small>
  </section>
  {report&&<section className="panel" id="rf-close-print">
   <div className="row"><h2>{t('reportZ')} — {report.business_date}</h2><span className="pill">{t(result?.status==='closed'?'closed':'draft')}</span></div>
   <p>{report.window.start_local} → {report.window.end_local} ({report.timezone})</p>
   <p><small>{t('notFiscal')}</small></p>
   <div className="grid">
    <article className="panel"><small>{t('dailySales')}</small><div className="metric">{fmt(report.summary.sales_millimes)}</div><small>{report.summary.orders_count} {t('ordersNotRejected')}</small></article>
    <article className="panel"><small>{t('cashReceived')}</small><div className="metric">{fmt(report.summary.cash_received_millimes)}</div></article>
    <article className="panel"><small>{t('terminalDeclared')}</small><div className="metric">{fmt(report.summary.card_terminal_millimes)}</div></article>
   </div>
   <div className="row line"><span>{t('expenses')}</span><strong>{fmt(report.summary.expenses_millimes)}</strong></div>
   <div className="row line"><span>{t('withdrawals')}</span><strong>{fmt(report.summary.withdrawals_millimes)}</strong></div>
   <div className="row line"><span>{t('deposits')}</span><strong>{fmt(report.summary.deposits_millimes)}</strong></div>
   <div className="row line"><span>{t('transfers')}</span><strong>{fmt(report.summary.internal_transfers_millimes)}</strong></div>
   <div className="row line"><span>{t('unpaid')}</span><strong>{fmt(report.summary.unpaid_millimes)} · {report.summary.unpaid_visits_count} {t('sessions')}</strong></div>
   <h3>{t('drawerReconciliation')}</h3>
   {report.drawers.map(d=>{const recorded=result?.counts?.[String(d.id)];return <div key={d.id} className="row line">
    <div><strong>{d.name}</strong><p>{t('opening')}: {fmt(d.opening_millimes)} · {t('cash')}: {fmt(d.cash_received_millimes)}</p></div>
    <div style={{textAlign:'right'}}><strong>{t('theoretical')}: {fmt(d.expected_millimes)}</strong>{recorded&&<p>{t('counted')}: {fmt(recorded.counted_millimes)} · {t('variance')}: {fmt(recorded.variance_millimes)}</p>}</div>
   </div>})}
   {!!report.blockers.length&&<div className="error">{t('attention')}: {report.blockers.join(' · ')}</div>}
   {!report.complete&&<div className="error">{t('dayIncomplete')}</div>}
   {result?.status==='closed'&&<p><strong>{t('closedAt')}</strong> {result.closed_at} · <strong>{t('varianceReason')}</strong> {result.discrepancy_reason??t('none')}</p>}
  </section>}
  {result&&<div className="row rf-no-print">
   <button className="secondary" disabled={busy} onClick={()=>exportCsv(result,t)}>{t('exportCsv')}</button>
   <button className="secondary" disabled={busy} onClick={()=>window.print()}>{t('printPdf')}</button>
  </div>}
  {!readOnly&&canClose&&<section className="panel rf-no-print">
   <h2>{t('validateClose')}</h2>
   <p>{t('closeInstructions')}</p>
   <form className="stack" onSubmit={e=>void close(e)}>
    {report?.drawers.map(d=><div key={d.id}>
     <label htmlFor={'rf-count-'+d.id}>{d.name} — {t('expected')} {fmt(d.expected_millimes)}</label>
     <input id={'rf-count-'+d.id} value={counts[String(d.id)]??''} onChange={e=>setCounts(c=>({...c,[String(d.id)]:e.target.value}))} placeholder={t('example')} inputMode="decimal" required/>
    </div>)}
    {difference&&<div className="error">{t('discrepancyDetected')}</div>}
    <label htmlFor="rf-reason">{t('reasonRequired')}</label>
    <textarea id="rf-reason" value={reason} onChange={e=>setReason(e.target.value)} maxLength={500} placeholder={t('explainVariance')}/>
    <label htmlFor="rf-owner-pass">{t('ownerPasswordConfirm')}</label>
    <input id="rf-owner-pass" type="password" value={password} onChange={e=>setPassword(e.target.value)} autoComplete="current-password" required/>
    <button disabled={busy||!password||parsedCounts.some(c=>c.actual===null)}>{t('confirmClose')}</button>
   </form>
   <small>{t('snapshotImmutable')}</small>
  </section>}
  <section className="panel rf-no-print">
   <h2>{t('closingHistory')}</h2>
   {!history.length&&<p>{t('noClosedDays')}</p>}
   {history.map(item=><div className="row line" key={item.id}>
    <div><strong>{item.business_date}</strong><p><small>{t('validatedBy')} {item.closed_by} · {new Date(item.created_at).toLocaleString(locale==='fr'?'fr-TN':locale==='ar'?'ar-TN':'en-GB')}</small></p></div>
    <button className="secondary" disabled={busy} onClick={()=>void openHistory(item.id)}>{t('consult')}</button>
   </div>)}
  </section>
 </section>
}
