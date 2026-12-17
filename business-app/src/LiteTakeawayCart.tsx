import {useId,useLayoutEffect,useRef,useState} from 'react'
import LiteModal from '../../lite-ui/LiteModal'
import {money} from './api'
import {useBusinessLocale} from './locale-context'

type Option={id:number;name:string;group_id:number|null;price_delta_millimes:number}
type Group={id:number;name:string;selection_mode:'single'|'multiple';min_selections:number;max_selections:number|null;options:Option[]}
type Product={id:number;name:string;category_name:string;price_millimes:number;options:Option[];option_groups:Group[]}
export type TakeawayLine={product_id:number;quantity:number;option_ids:number[]}
type Line=TakeawayLine&{key:string;name:string}
type Action={kind:'configure';productId:number}|{kind:'clear'}
type Props<T extends Product>={
 products:T[]
 busy:boolean
 checkSelection:(product:T,ids:number[])=>string
 onSubmit:(items:TakeawayLine[])=>Promise<boolean>
 onDiscard:()=>void
}
const maxQuantity=99
const maxLines=40
const maxOptions=20
const keyFor=(id:number,options:number[])=>[id,...options].join(':')

export default function LiteTakeawayCart<T extends Product>({products,busy,checkSelection,onSubmit,onDiscard}:Props<T>){
 const {locale,t}=useBusinessLocale()
 const [cart,setCart]=useState<Line[]>([])
 const [action,setAction]=useState<Action|null>(null)
 const [selected,setSelected]=useState<number[]>([])
 const opener=useRef<HTMLButtonElement>(null)
 const submitting=useRef(false)
 const cartTitle=useRef<HTMLHeadingElement>(null)
 const focusCart=useRef(false)
 useLayoutEffect(()=>{
  if(!action&&focusCart.current){focusCart.current=false;cartTitle.current?.focus({preventScroll:true})}
 },[action])
 const modalId=useId()
 const catalog=new Map(products.map(product=>[product.id,product]))
 const configured=action?.kind==='configure'?catalog.get(action.productId):undefined
 const quantities=new Map<number,number>()
 const rows=cart.map(line=>{
  quantities.set(line.product_id,(quantities.get(line.product_id)??0)+line.quantity)
  const product=catalog.get(line.product_id)
  const options=product?.options.filter(option=>line.option_ids.includes(option.id))??[]
  const available=product!==undefined&&options.length===line.option_ids.length&&!checkSelection(product,line.option_ids)
  const unit=(product?.price_millimes??0)+options.reduce((sum,option)=>sum+option.price_delta_millimes,0)
  return {line,options,available,unit}
 })
 const available=rows.every(row=>row.available)
 const total=rows.reduce((sum,{line,unit})=>sum+line.quantity*unit,0)
 const currentOptions=configured?.options.filter(option=>selected.includes(option.id))??[]
 const selectionIssue=configured?checkSelection(configured,selected):''
 const addBlocked=configured&&(!canAdd(configured.id,selected)||currentOptions.length!==selected.length)

 function canAdd(productId:number,ids:number[]){
  const key=keyFor(productId,[...ids].sort((a,b)=>a-b))
  return (quantities.get(productId)??0)<maxQuantity&&(cart.length<maxLines||cart.some(line=>line.key===key))
 }

 function add(product:T,ids:number[]){
  const option_ids=[...ids].sort((a,b)=>a-b)
  const key=keyFor(product.id,option_ids)
  setCart(current=>{
   const existing=current.find(line=>line.key===key)
   const quantity=current.reduce((sum,line)=>sum+(line.product_id===product.id?line.quantity:0),0)
   if(quantity>=maxQuantity||(!existing&&current.length>=maxLines))return current
   if(existing)return current.map(line=>line.key===key?{...line,quantity:line.quantity+1}:line)
   return [...current,{key,product_id:product.id,name:product.name,quantity:1,option_ids}]
  })
 }

 function decrease(key:string){
  setCart(current=>current.flatMap(line=>line.key!==key?[line]:line.quantity===1?[]:[{...line,quantity:line.quantity-1}]))
 }

 function toggle(optionId:number,group?:Group){
  setSelected(current=>{
   if(current.includes(optionId))return current.filter(id=>id!==optionId)
   const otherOptions=group?.options.filter(option=>current.includes(option.id))??[]
   const single=group?.selection_mode==='single'||group?.max_selections===1
   const retained=single?current.filter(id=>!otherOptions.some(option=>option.id===id)):current
   if(retained.length>=maxOptions||(!single&&group?.max_selections!=null&&otherOptions.length>=group.max_selections))return current
   return [...retained,optionId]
  })
 }

 async function submit(){
  if(busy||submitting.current||!cart.length||!available)return
  submitting.current=true
  try{
   const items=[...cart].sort((a,b)=>a.key.localeCompare(b.key))
    .map(({product_id,quantity,option_ids})=>({product_id,quantity,option_ids}))
   if(await onSubmit(items))setCart([])
  }finally{submitting.current=false}
 }

 function renderOptions(options:Option[],group?:Group){
  const count=options.filter(option=>selected.includes(option.id)).length
  const single=group?.selection_mode==='single'||group?.max_selections===1
  return options.map(option=>{
   const pressed=selected.includes(option.id)
   const maxed=!single&&group?.max_selections!=null&&count>=group.max_selections
   const mayReplace=single&&count>0
   return <button type="button" key={option.id} className="secondary lite-takeaway-option"
    aria-pressed={pressed} disabled={!pressed&&(maxed||(!mayReplace&&selected.length>=maxOptions))}
    onClick={()=>toggle(option.id,group)}>
    <span>{option.name}</span><span>{money(option.price_delta_millimes,locale)}</span>
   </button>
  })
 }

 return <section className="panel stack lite-takeaway-pos">
  <h3>{t('takeaway_create_order')}</h3>
  <div className="lite-takeaway-pos__layout">
   <div className="lite-takeaway-pos__products">
    {products.map(product=>{
     const customizable=product.options.length>0||product.option_groups.length>0
     const atLimit=(quantities.get(product.id)??0)>=maxQuantity
     return <button type="button" key={product.id} className="secondary lite-takeaway-product"
      aria-haspopup={customizable?'dialog':undefined} aria-controls={customizable?modalId:undefined}
      disabled={busy||atLimit||(!customizable&&!canAdd(product.id,[]))}
      onClick={event=>{
       if(!customizable){add(product,[]);return}
       opener.current=event.currentTarget
       setSelected([])
       setAction({kind:'configure',productId:product.id})
      }}>
      <strong>{product.name}</strong>
      <small>{product.category_name}</small>
      <span>{money(product.price_millimes,locale)} <span aria-hidden="true">{customizable?'…':'+'}</span></span>
     </button>
    })}
    {!products.length&&<p>{t('takeaway_no_products')}</p>}
   </div>
   <form className="stack lite-takeaway-pos__cart" onSubmit={event=>{event.preventDefault();void submit()}}>
    <div className="row"><h3 ref={cartTitle} tabIndex={-1}>{t('litePosCart')}</h3><button type="button" className="secondary"
     aria-haspopup="dialog" aria-controls={modalId}
     disabled={busy||!cart.length} onClick={event=>{opener.current=event.currentTarget;setAction({kind:'clear'})}}>{t('litePosClear')}</button></div>
    {!cart.length&&<p>{t('litePosEmpty')}</p>}
    <ul className="stack lite-takeaway-pos__lines">
     {rows.map(({line,options,available:valid,unit})=>{
      const description=[line.name,...options.map(option=>option.name)].join(' · ')
      return <li className="stack lite-takeaway-cart-line" key={line.key}>
       <strong>{line.name}</strong>
       {options.length>0&&<small>{options.map(option=>option.name).join(' · ')}</small>}
       {valid?<div className="row"><small>{t('litePosUnit')} {money(unit,locale)}</small><strong>{money(unit*line.quantity,locale)}</strong></div>
        :<p className="error" role="status">{t('litePosUnavailable')}</p>}
       <div className="lite-takeaway-cart-line__actions">
        <button type="button" className="secondary" aria-label={t('litePosMinus',{product:description})}
         disabled={busy} onClick={()=>decrease(line.key)}>−</button>
        <span aria-label={t('takeaway_quantity')}>{line.quantity}</span>
        <button type="button" className="secondary" aria-label={t('litePosPlus',{product:description})}
         disabled={busy||!valid||!canAdd(line.product_id,line.option_ids)}
         onClick={()=>{const product=catalog.get(line.product_id);if(product)add(product,line.option_ids)}}>+</button>
        <button type="button" className="secondary" aria-label={t('litePosRemoveLine',{product:description})}
         disabled={busy} onClick={()=>setCart(current=>current.filter(item=>item.key!==line.key))}>{t('litePosRemove')}</button>
       </div>
      </li>
     })}
    </ul>
    <div className="row lite-takeaway-pos__total"><strong>{t('takeaway_total')}</strong>
     <output aria-live="polite">{available?money(total,locale):'—'}</output></div>
    <button type="submit" disabled={busy||!cart.length||!available}>{t('takeaway_create')}</button>
   </form>
  </div>
  <LiteModal id={modalId} title={action?.kind==='clear'?t('litePosClear'):configured?.name??t('productsOptions')}
   closeLabel={t('liteCloseWindow')} open={action!==null} returnFocus={opener} onClose={()=>setAction(null)}>
   {action?.kind==='clear'?<div className="stack"><p>{t('litePosClearPrompt')}</p><div className="row">
    <button type="button" className="secondary" onClick={()=>setAction(null)}>{t('ops_cancel')}</button>
    <button type="button" className="danger" onClick={()=>{focusCart.current=true;setCart([]);onDiscard();setAction(null)}}>{t('litePosClear')}</button>
   </div></div>:configured?<div className="stack">
    {configured.option_groups.map(group=><fieldset className="stack lite-takeaway-option-group" key={group.id}>
     <legend>{group.name} · {t('takeaway_min')} {group.min_selections}{group.max_selections!=null?' · '+t('takeaway_max')+' '+group.max_selections:''}</legend>
     {renderOptions(group.options,group)}
    </fieldset>)}
    {configured.options.some(option=>option.group_id===null)&&<fieldset className="stack lite-takeaway-option-group">
     <legend>{t('takeaway_free_addons')}</legend>
     {renderOptions(configured.options.filter(option=>option.group_id===null))}
    </fieldset>}
    {selectionIssue&&<p role="status">{selectionIssue}</p>}
    {addBlocked&&<p role="status">{t('litePosLimit')}</p>}
    <button type="button" disabled={busy||Boolean(selectionIssue)||Boolean(addBlocked)}
     onClick={()=>{add(configured,selected);setAction(null)}}>
     {t('litePosAdd')} · {money(configured.price_millimes+currentOptions.reduce((sum,o)=>sum+o.price_delta_millimes,0),locale)}
    </button>
   </div>:<p role="status">{t('litePosUnavailable')}</p>}
  </LiteModal>
 </section>
}
