import {useId, useRef, useState} from 'react'
import {api, errorText, money, secureUuidV4} from './api'
import {useBusinessLocale} from './locale-context'

type Table = {id:number; name:string; visit_id:string|null}
type Option = {id:number; name:string; price_delta_millimes:number; group_id:number|null}
type Product = {
 id:number
 name:string
 price_millimes:number
 options:Option[]
 option_groups:{id:number;name:string;selection_mode:'single'|'multiple';min_selections:number;max_selections:number|null;options:Option[]}[]
}
type Menu = {visit_id:string|null; table:{open:boolean}; products:Product[]}
type Line = {product_id:number;quantity:number;option_ids:number[]}

export default function StaffOrderEntry({tables,token,role,onSaved}:{
 tables:Table[];token:string;role:string;onSaved:()=>Promise<void>
}){
 const {locale,t}=useBusinessLocale()
 const tableSelect=useId()
 const [tableId,setTableId]=useState<number|null>(null)
 const [menu,setMenu]=useState<Menu|null>(null)
 const [lines,setLines]=useState<Record<number,Line>>({})
 const [pin,setPin]=useState('')
 const [busy,setBusy]=useState(false)
 const [error,setError]=useState('')
 const [notice,setNotice]=useState('')
 const attempt=useRef<{payload:string;id:string}|null>(null)
 const table=tables.find(item=>item.id===tableId)
 const canOpen=role==='owner'||role==='waiter'

 async function selectTable(id:number|null,open=false){
  setTableId(id);setMenu(null);setLines({});setPin('');setError('');setNotice('')
  attempt.current=null
  if(id===null)return
  setBusy(true)
  try{
   if(open){
    const session=await api<{pin:string}>('/business/tables/'+id+'/open','POST',undefined,token)
    setPin(session.pin)
    await onSaved()
   }
   setMenu(await api<Menu>('/business/operations/tables/'+id+'/menu','GET',undefined,token))
  }catch(reason){setError(errorText(reason))}
  finally{setBusy(false)}
 }

 function changeLine(product:Product, values:Partial<Line>){
  setLines(current=>({...current,[product.id]:{
   ...(current[product.id]??{product_id:product.id,quantity:0,option_ids:[]}),...values,
  }}))
 }

 async function save(){
  if(!menu?.visit_id||!table)return
  const payload={visit_id:menu.visit_id,items:Object.values(lines).filter(line=>line.quantity>0)}
  const fingerprint=JSON.stringify(payload)
  setBusy(true);setError('');setNotice('')
  try{
   if(attempt.current?.payload!==fingerprint){
    attempt.current={payload:fingerprint,id:secureUuidV4()}
   }
   const order=await api<{id:number}>('/business/operations/tables/'+table.id+'/orders','POST',{
    ...payload,request_id:attempt.current.id,
   },token)
   setNotice(t('liteOrderSaved',{id:order.id}))
   setLines({})
   attempt.current=null
   await onSaved()
  }catch(reason){setError(errorText(reason))}
  finally{setBusy(false)}
 }

 const sessionChanged=menu!==null&&table!==undefined&&menu.visit_id!==table.visit_id
 const activeLines=Object.values(lines).filter(line=>line.quantity>0)
 const total=menu?.products.reduce((sum,product)=>{
  const line=lines[product.id]
  if(!line)return sum
  const extras=product.options.filter(option=>line.option_ids.includes(option.id))
   .reduce((value,option)=>value+option.price_delta_millimes,0)
  return sum+line.quantity*(product.price_millimes+extras)
 },0)??0

 return <section className="panel stack">
  <h2>{t('liteStaffOrder')}</h2>
  <label htmlFor={tableSelect}>{t('tablesQr')}</label>
  <select id={tableSelect} value={tableId??''} disabled={busy}
   onChange={event=>void selectTable(event.target.value?Number(event.target.value):null)}>
   <option value="">{t('choose')}</option>
   {tables.map(item=><option key={item.id} value={item.id}>{item.name}</option>)}
  </select>
  {error&&<p className="error" role="alert">{error}</p>}
  {notice&&<p className="success" role="status">{notice}</p>}
  {pin&&<p className="success" role="status">{t('liteSessionPin',{pin})}</p>}
  {sessionChanged&&<button type="button" disabled={busy} onClick={()=>void selectTable(tableId)}>{t('liteReloadTable')}</button>}
  {table&&menu&&!sessionChanged&&!menu.table.open&&<p>{t('liteSessionClosed')}</p>}
  {table&&menu&&!sessionChanged&&!table.visit_id&&canOpen&&
   <button type="button" disabled={busy} onClick={()=>void selectTable(table.id,true)}>{t('liteOpenTable')}</button>}
  {menu?.table.open&&!sessionChanged&&<form className="stack" onSubmit={event=>{event.preventDefault();void save()}}>
   <div className="grid">{menu.products.map(product=>{
    const line=lines[product.id]
    const selected=line?.option_ids??[]
    const groups=[
     ...product.option_groups,
     {id:0,name:t('productsOptions'),selection_mode:'multiple',min_selections:0,max_selections:null,
      options:product.options.filter(option=>option.group_id===null)},
    ]
    return <article key={product.id} className="panel stack">
     <strong>{product.name} · {money(product.price_millimes,locale)}</strong>
     <label>{t('ops_quantity_for',{item:product.name})}
      <input type="number" min="0" max="20" value={line?.quantity||''} disabled={busy}
       onChange={event=>changeLine(product,{quantity:Number(event.target.value)})}/>
     </label>
     {(line?.quantity??0)>0&&groups.filter(group=>group.options.length>0).map(group=>{
      const ids=group.options.map(option=>option.id)
      return <label key={group.id}>{group.name}
       <select multiple={group.selection_mode==='multiple'} required={group.min_selections>0} disabled={busy}
        value={group.selection_mode==='multiple'?selected.filter(id=>ids.includes(id)).map(String):String(selected.find(id=>ids.includes(id))??'')}
        onChange={event=>changeLine(product,{option_ids:[...selected.filter(id=>!ids.includes(id)),
         ...Array.from(event.target.selectedOptions).filter(option=>option.value!=='').map(option=>Number(option.value))]})}>
        {group.selection_mode==='single'&&<option value="">{t('choose')}</option>}
        {group.options.map(option=><option key={option.id} value={option.id}>
         {option.name} · {money(option.price_delta_millimes,locale)}
        </option>)}
       </select>
      </label>
     })}
    </article>
   })}</div>
   <div className="row"><strong>{money(total,locale)}</strong><button disabled={busy||activeLines.length===0}>{t('liteSendOrder')}</button></div>
  </form>}
 </section>
}
