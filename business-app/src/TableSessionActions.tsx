import {useRef,useState} from 'react'
import type {FormEvent} from 'react'
import {api,errorText,secureUuidV4} from './api'
import {formatBusinessDateTime} from './dateFormat'
import {useBusinessLocale} from './locale-context'

type Table={id:number;name:string;branch_id:number|null;zone_id:number|null;visit_id:string|null;visit_expires_at?:string|null}
type Result={operation:'transfer'|'merge';source_table_id:number;destination_table_id:number;pin:string;expires_at:string;duplicate:boolean}
type Props={tables:Table[];token:string;enabled?:boolean;onComplete:()=>Promise<void>|void}

export default function TableSessionActions({tables,token,enabled=true,onComplete}:Props){
 const {t,locale}=useBusinessLocale()
 const [operation,setOperation]=useState<'transfer'|'merge'>('transfer')
 const [sourceId,setSourceId]=useState('')
 const [destinationId,setDestinationId]=useState('')
 const [busy,setBusy]=useState(false)
 const [error,setError]=useState('')
 const [result,setResult]=useState<Result|null>(null)
 const pending=useRef<Record<string,string>>({})
 const selectedSource=tables.find(table=>table.id===Number(sourceId))
 const source=selectedSource?.visit_id?selectedSource:undefined
 const sameBranch=(table:Table)=>Boolean(source)&&table.branch_id===source!.branch_id
 const destinations=tables.filter(table=>table.id!==source?.id&&sameBranch(table)
  &&(operation==='transfer'?!table.visit_id:Boolean(table.visit_id)))
 const selectedDestinationId=destinations.some(table=>String(table.id)===destinationId)?destinationId:''

 async function submit(event:FormEvent<HTMLFormElement>){
  event.preventDefault()
  if(!source||!destinationId)return
  const destination=tables.find(table=>table.id===Number(destinationId))
  if(!destination)return
  if(operation==='merge'&&!window.confirm(t('tableMergeConfirm',{source:source.name,destination:destination.name})))return
  const fingerprint=`${operation}:${source.id}:${destination.id}`
  pending.current[fingerprint]??=secureUuidV4()
  setBusy(true);setError('');setResult(null)
  try{
   const response=await api<Result>(`/business/tables/${source.id}/${operation}`,'POST',{
    destination_table_id:destination.id,request_id:pending.current[fingerprint],
   },token)
   setResult(response)
   delete pending.current[fingerprint]
   await onComplete()
  }catch(reason){setError(errorText(reason))}
  finally{setBusy(false)}
 }

 return <section className="panel stack" aria-labelledby="table-session-actions-title">
  <div><h2 id="table-session-actions-title">{t('tableSessionActions')}</h2><p>{t('tableSessionActionsHelp')}</p></div>
  {!enabled&&<p className="error">{t('tableSessionInstall')}</p>}
  {enabled&&<>
  <form className="split" onSubmit={event=>void submit(event)}>
   <label>{t('tableSessionOperation')}<select value={operation} disabled={busy} onChange={event=>{setOperation(event.target.value as 'transfer'|'merge');setResult(null)}}>
    <option value="transfer">{t('tableTransfer')}</option><option value="merge">{t('tableMerge')}</option>
   </select></label>
   <label>{t('tableSessionSource')}<select required value={source?sourceId:''} disabled={busy} onChange={event=>{setSourceId(event.target.value);setDestinationId('');setResult(null)}}>
   <option value="">{t('choose')}</option>{tables.filter(table=>Boolean(table.visit_id)).map(table=><option key={table.id} value={table.id}>{table.name}</option>)}
   </select></label>
   <label>{operation==='merge'?t('tableMergeInto'):t('tableTransferTo')}<select required value={selectedDestinationId} disabled={busy||!source} onChange={event=>{setDestinationId(event.target.value);setResult(null)}}>
    <option value="">{t('choose')}</option>{destinations.map(table=><option key={table.id} value={table.id}>{table.name}</option>)}
   </select></label>
   <button disabled={busy||!source||!destinationId}>{busy?t('working'):operation==='merge'?t('tableMerge'):t('tableTransfer')}</button>
  </form>
  {error&&<div className="error" role="alert">{error}</div>}
  {result&&<div className="success" role="status">
   <strong>{result.duplicate?t('tableSessionDuplicate'):t('tableSessionSaved')}</strong>
   <p>{t('tableSessionNewPin')} <strong>{result.pin}</strong></p>
   <p>{t('tableSessionUseDestination')}</p>
   <small>{t('tableSessionExpires')} {formatBusinessDateTime(result.expires_at,locale)}</small>
  </div>}
  </>}
 </section>
}
