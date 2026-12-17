import {useCallback,useEffect,useRef,useState} from 'react'
import type {FormEvent} from 'react'
import {api,errorText,money,secureUuidV4} from './api'
import {useBusinessLocale} from './locale-context'
import LiteTakeawayCart from './LiteTakeawayCart'
import type {TakeawayLine} from './LiteTakeawayCart'
import FoodDeclarationsDetails from './FoodDeclarationsDetails'
import type {DeclarationsSnapshot} from './FoodDeclarationsDetails'

type Option={id:number;group_id:number|null;group_name?:string|null;name:string;price_delta_millimes:number}
type OptionGroup={id:number;name:string;selection_mode:'single'|'multiple';min_selections:number;max_selections:number|null;options:Option[]}
type BranchOverride={branch_id:number;name_override:string|null;description_override:string|null;price_override_millimes:number|null;available_override:boolean|number|null}
type Product={id:number;name:string;description:string|null;category_name:string;price_millimes:number;available:boolean|number;station:'kitchen'|'bar';options:Option[];option_groups:OptionGroup[];branch_overrides:BranchOverride[]}
type Item={id:number;name:string;quantity:number;unit_millimes:number;station:'kitchen'|'bar';prep_status:string;selected_options:Option[];food_declarations_snapshot:DeclarationsSnapshot|null}
type Order={id:number;pickup_number:number;branch_id:number|null;payment_mode:string;status:string;total_millimes:number;created_at:string;items:Item[];payments:{paid_millimes:number;due_millimes:number}}
type Drawer={id:number;name:string;is_default:boolean|number}
type Snapshot={role:string;payment_mode:'pay_before_preparation'|'pay_at_pickup';branches:{id:number;name:string}[];products:Product[];orders:Order[];cash_drawers:Drawer[]}
type Selection={quantity:string;optionIds:number[]}
type Props={token:string;role:string;lite?:boolean;active?:boolean}
type Translator=(key:string,values?:Record<string,string|number>)=>string
function groupCount(group:OptionGroup,ids:number[]):number{return group.options.filter(option=>ids.includes(option.id)).length}
function forBranch(product:Product,branchId:string):Product{
 const override=branchId?product.branch_overrides?.find(row=>row.branch_id===Number(branchId)):undefined
 return {...product,name:override?.name_override??product.name,description:override?.description_override??product.description,
  price_millimes:override?.price_override_millimes??product.price_millimes,
  available:override?.available_override??product.available}
}
function selectionIssue(product:Product,ids:number[],t:Translator):string{
 for(const group of product.option_groups??[]){const count=groupCount(group,ids)
  if(count<group.min_selections)return t('takeaway_min_required',{min:group.min_selections,group:group.name})
  if(group.max_selections!==null&&count>group.max_selections)return t('takeaway_max_allowed',{max:group.max_selections,group:group.name})
  if(group.selection_mode==='single'&&count>1)return t('takeaway_single_required',{group:group.name})
 }
 return ''
}
const paymentModeKeys:Record<string,string>={pay_before_preparation:'takeaway_pay_before',pay_at_pickup:'takeaway_pay_at_pickup'}
const orderStateKeys:Record<string,string>={created:'takeaway_status_created',accepted:'takeaway_status_accepted',preparing:'takeaway_status_preparing',ready:'takeaway_status_ready',handed_over:'takeaway_status_handed_over',cancelled:'takeaway_status_cancelled'}
const stationMessageKeys:Record<Item['station'],string>={kitchen:'role_kitchen',bar:'role_bar'}

export default function TakeawayView({token,role,lite=false,active=true}:Props){
 const {locale,t}=useBusinessLocale()
 const [snapshot,setSnapshot]=useState<Snapshot|null>(null)
 const [selection,setSelection]=useState<Record<number,Selection>>({})
 const [itemQuantities,setItemQuantities]=useState<Record<number,Record<number,string>>>({})
 const [branchId,setBranchId]=useState('')
 const [paymentModes,setPaymentModes]=useState<Record<number,'cash'|'card_terminal'>>({})
 const [paymentAmounts,setPaymentAmounts]=useState<Record<number,string>>({})
 const [drawers,setDrawers]=useState<Record<number,number>>({})
 const [filter,setFilter]=useState<'active'|'history'>('active')
 const [error,setError]=useState('');const [notice,setNotice]=useState('');const [busy,setBusy]=useState(false)
 const createRequest=useRef<{fingerprint:string;requestId:string}|null>(null)
 const paymentRequests=useRef<Record<number,{fingerprint:string;requestId:string}>>({})
 const isOwner=role==='owner';const canCreate=['owner','waiter','cashier'].includes(role)
 const canManage=['owner','waiter'].includes(role);const canPay=['owner','cashier'].includes(role)
 const canPrepare=['owner','kitchen','bar'].includes(role)||(lite&&role==='waiter')

 const refresh=useCallback(async()=>{
  try{setSnapshot(await api<Snapshot>('/business/takeaway','GET',undefined,token))}
  catch(e){setError(errorText(e))}
 },[token])
 useEffect(()=>{
  if(!active)return
  let live=true
  const load=()=>api<Snapshot>('/business/takeaway','GET',undefined,token).then(data=>{if(live)setSnapshot(data)}).catch(e=>{if(live)setError(errorText(e))})
  void load();const timer=setInterval(load,4000)
  return()=>{live=false;clearInterval(timer)}
 },[active,token])

 async function perform(path:string,method:string,data?:unknown){
  setBusy(true);setError('');setNotice('')
  try{await api(path,method,data,token);await refresh();setNotice(t('takeaway_order_updated'));return true}
  catch(e){setError(errorText(e));return false}finally{setBusy(false)}
 }
 function toggleProduct(productId:number){
  setSelection(current=>{const next={...current};if(next[productId])delete next[productId];else next[productId]={quantity:'1',optionIds:[]};return next})
 }
 function toggleOption(productId:number,optionId:number,group?:OptionGroup){
  const selected=selection[productId];if(!selected)return
  if(group?.selection_mode==='single'){
   const optionIds=selected.optionIds.filter(id=>!group.options.some(option=>option.id===id))
   if(!selected.optionIds.includes(optionId))optionIds.push(optionId)
   setSelection(current=>({...current,[productId]:{...current[productId],optionIds}}));return
  }
  if(group?.max_selections!==null&&group?.max_selections!==undefined&&!selected.optionIds.includes(optionId)
   &&groupCount(group,selected.optionIds)>=group.max_selections){setError(t('takeaway_max_allowed',{max:group.max_selections,group:group.name}));return}
  const optionIds=selected.optionIds.includes(optionId)?selected.optionIds.filter(id=>id!==optionId):[...selected.optionIds,optionId]
  setSelection(current=>({...current,[productId]:{...current[productId],optionIds}}))
 }
 async function createOrder(event:FormEvent<HTMLFormElement>){
  event.preventDefault();if(!snapshot)return
  for(const [productId,value] of Object.entries(selection)){
   const product=snapshot.products.find(item=>item.id===Number(productId));if(!product)continue
   const effective=forBranch(product,branchId)
   if(!effective.available){setError(t('takeaway_unavailable',{product:effective.name}));return}
   const issue=selectionIssue(product,value.optionIds,t);if(issue){setError(`${effective.name} : ${issue}`);return}
  }
  const items=Object.entries(selection).map(([productId,value])=>({product_id:Number(productId),quantity:Number(value.quantity),option_ids:value.optionIds}))
  if(await submitOrder(items,branchId?Number(branchId):null))setSelection({})
 }
 async function submitOrder(items:TakeawayLine[],branch_id:number|null){
  const payload={items,branch_id};const fingerprint=JSON.stringify(payload)
  if(createRequest.current?.fingerprint!==fingerprint)createRequest.current={fingerprint,requestId:secureUuidV4()}
  setBusy(true);setError('');setNotice('')
  try{
   const result=await api<{pickup_number:number}>('/business/takeaway/orders','POST',{...payload,request_id:createRequest.current.requestId},token)
   createRequest.current=null;await refresh();setNotice(t('takeaway_created_success',{number:result.pickup_number}));return true
  }catch(e){setError(errorText(e));return false}finally{setBusy(false)}
 }
 async function payOrder(event:FormEvent<HTMLFormElement>,order:Order){
  event.preventDefault();const method=paymentModes[order.id]??'cash';const raw=paymentAmounts[order.id]??(order.payments.due_millimes/1000).toFixed(3)
  const amount=Math.round(Number(raw)*1000)
  if(!Number.isSafeInteger(amount)||amount<1||amount>order.payments.due_millimes){setError(t('takeaway_invalid_amount'));return}
  const payload={amount_millimes:amount,method,...(method==='cash'?{cash_drawer_id:drawers[order.id]??snapshot?.cash_drawers[0]?.id}: {})}
  const fingerprint=JSON.stringify(payload)
  if(paymentRequests.current[order.id]?.fingerprint!==fingerprint)paymentRequests.current[order.id]={fingerprint,requestId:secureUuidV4()}
  setBusy(true);setError('');setNotice('')
  try{
   await api(`/business/takeaway/orders/${order.id}/payments`,'POST',{...payload,request_id:paymentRequests.current[order.id].requestId},token)
   delete paymentRequests.current[order.id];setPaymentAmounts(current=>{const next={...current};delete next[order.id];return next})
   await refresh();setNotice(t('takeaway_payment_saved'));
  }catch(e){setError(errorText(e))}finally{setBusy(false)}
 }
 async function saveItems(order:Order){
  const items=order.items.map(item=>({item_id:item.id,quantity:Number(itemQuantities[order.id]?.[item.id]??item.quantity)}))
  if(await perform(`/business/takeaway/orders/${order.id}/items`,'PATCH',{items}))setItemQuantities(current=>{const next={...current};delete next[order.id];return next})
 }

 const shownOrders=(snapshot?.orders??[]).filter(order=>filter==='active'? !['handed_over','cancelled'].includes(order.status):['handed_over','cancelled'].includes(order.status))
 const availableProducts=(snapshot?.products??[]).map(product=>forBranch(product,branchId)).filter(product=>Boolean(product.available))
 return <section className="stack">
  <header className="row"><div><div className="eyebrow">{t('takeaway_no_table')}</div><h2>{t('takeaway_title')}</h2><p>{t('takeaway_tagline')}</p></div>
   <div className="row"><button className={filter==='active'?'':'secondary'} onClick={()=>setFilter('active')}>{t('takeaway_active')}</button><button className={filter==='history'?'':'secondary'} onClick={()=>setFilter('history')}>{t('takeaway_history')}</button></div>
  </header>
  {error&&<div className="error" role="alert">{error}</div>}{notice&&<div className="success" role="status">{notice}</div>}
  {!lite&&isOwner&&snapshot&&<section className="panel stack"><h3>{t('takeaway_payment_mode_title')}</h3><p>{t('takeaway_existing_mode')}</p><form className="row" onSubmit={event=>{event.preventDefault();const form=new FormData(event.currentTarget);void perform('/business/takeaway/payment-mode','PATCH',{payment_mode:form.get('payment_mode')})}}>
    <select aria-label={t('takeaway_payment_mode_title')} name="payment_mode" defaultValue={snapshot.payment_mode}><option value="pay_before_preparation">{t('takeaway_pay_before')}</option><option value="pay_at_pickup">{t('takeaway_pay_at_pickup')}</option></select><button disabled={busy}>{t('takeaway_save_mode')}</button>
   </form></section>}
  {lite&&canCreate&&snapshot&&<LiteTakeawayCart products={availableProducts} busy={busy}
   checkSelection={(product,ids)=>selectionIssue(product,ids,t)}
   onSubmit={items=>submitOrder(items,null)} onDiscard={()=>{createRequest.current=null}}/>}
  {!lite&&canCreate&&snapshot&&<details className="panel" open={filter==='active'}><summary><strong>{t('takeaway_create_order')}</strong></summary>
   <form className="stack" onSubmit={event=>void createOrder(event)}>
    <div className="grid">{availableProducts.map(product=>{const chosen=selection[product.id];return <article className="panel stack" key={product.id}>
     <label className="row"><span><strong>{product.name}</strong><small className="block">{product.category_name} · {t(stationMessageKeys[product.station])} · {money(product.price_millimes,locale)}</small></span><input aria-label={`${t('takeaway_create_order')} · ${product.name}`} type="checkbox" style={{width:'auto'}} checked={Boolean(chosen)} onChange={()=>toggleProduct(product.id)}/></label>
     {chosen&&<><label>{t('takeaway_quantity')}<input type="number" min="1" max="99" value={chosen.quantity} onChange={event=>setSelection(current=>({...current,[product.id]:{...current[product.id],quantity:event.target.value}}))}/></label>
      {product.option_groups.map(group=>{const selected=chosen.optionIds;const count=groupCount(group,selected);return <fieldset className="stack" key={group.id}><legend>{group.name} · {group.selection_mode==='single'?t('takeaway_single_choice'):t('takeaway_multiple_choices')} · {t('takeaway_min')} {group.min_selections}{group.max_selections!==null?` · ${t('takeaway_max')} ${group.max_selections}`:''}</legend>
       {group.selection_mode==='single'&&group.min_selections===0&&<label className="row"><span>{t('takeaway_none')}</span><input type="radio" style={{width:'auto'}} name={`takeaway-${product.id}-${group.id}`} checked={count===0} onChange={()=>setSelection(current=>({...current,[product.id]:{...current[product.id],optionIds:current[product.id].optionIds.filter(id=>!group.options.some(option=>option.id===id))}}))}/></label>}
       {group.options.map(option=><label className="row" key={option.id}><span>{option.name} · +{money(option.price_delta_millimes,locale)}</span><input style={{width:'auto'}} type={group.selection_mode==='single'?'radio':'checkbox'} name={`takeaway-${product.id}-${group.id}`} checked={selected.includes(option.id)} disabled={group.selection_mode==='multiple'&&group.max_selections!==null&&count>=group.max_selections&&!selected.includes(option.id)} onChange={()=>toggleOption(product.id,option.id,group)}/></label>)}
      </fieldset>})}
      {product.options.filter(option=>option.group_id===null).length>0&&<fieldset className="stack"><legend>{t('takeaway_free_addons')}</legend>{product.options.filter(option=>option.group_id===null).map(option=><label className="row" key={option.id}><span>{option.name} · +{money(option.price_delta_millimes,locale)}</span><input style={{width:'auto'}} type="checkbox" checked={chosen.optionIds.includes(option.id)} onChange={()=>toggleOption(product.id,option.id)}/></label>)}</fieldset>}
      {selectionIssue(product,chosen.optionIds,t)&&<p className="error" role="status">{selectionIssue(product,chosen.optionIds,t)}</p>}
     </>}
    </article>})}</div>
    {snapshot.branches.length>0&&<label>{t('takeaway_branch')}<select value={branchId} onChange={e=>setBranchId(e.target.value)}><option value="">{t('takeaway_restaurant_global')}</option>{snapshot.branches.map(branch=><option key={branch.id} value={branch.id}>{branch.name}</option>)}</select></label>}
    {!availableProducts.length&&<p>{t('takeaway_no_products')}</p>}
    <button disabled={busy||!Object.keys(selection).length}>{t('takeaway_create')}</button>
   </form>
  </details>}
  <div className="grid">{shownOrders.map(order=>{
   const waitingForPayment=(lite||order.payment_mode==='pay_before_preparation')&&order.payments.due_millimes>0
   return <article className={lite?"panel stack lite-order-card lite-takeaway-card":"panel stack"} key={order.id}>
   <div className="row"><div><div className="eyebrow">{t('takeaway_pickup',{number:order.pickup_number})}</div><h3>{orderStateKeys[order.status]?t(orderStateKeys[order.status]):order.status}</h3>{order.branch_id&&<small>{snapshot?.branches.find(branch=>branch.id===order.branch_id)?.name??t('takeaway_branch_generic')}</small>}</div>{!lite&&<span className="pill">{paymentModeKeys[order.payment_mode]?t(paymentModeKeys[order.payment_mode]):order.payment_mode}</span>}</div>
   {order.items.map(item=><div className={lite?"row line lite-order-item":"row line"} key={item.id}><div><strong>{item.quantity} × {item.name}</strong>{item.selected_options.length>0&&<p>{t('takeaway_options')}: {item.selected_options.map(option=>`${option.group_name?`${option.group_name}: `:''}${option.name}`).join(', ')}</p>}{item.food_declarations_snapshot&&<FoodDeclarationsDetails lite={lite} compact={lite} snapshot={item.food_declarations_snapshot} options={item.selected_options} itemName={item.name}/>}<small>{t(stationMessageKeys[item.station])} · {item.prep_status==='ready'?t('ops_ready'):item.prep_status==='preparing'?t('takeaway_preparing'):t('takeaway_to_prepare')}</small></div><span>{money(item.unit_millimes*item.quantity,locale)}</span>
    {!lite&&canManage&&['accepted','preparing'].includes(order.status)&&order.payments.paid_millimes===0&&<input aria-label={t('takeaway_quantity_for',{item:item.name})} type="number" min="0" max="99" disabled={item.prep_status==='ready'} value={itemQuantities[order.id]?.[item.id]??String(item.quantity)} onChange={e=>setItemQuantities(current=>({...current,[order.id]:{...current[order.id],[item.id]:e.target.value}}))}/>}
    {canPrepare&&['accepted','preparing'].includes(order.status)&&(role==='owner'||role===item.station||(lite&&role==='waiter'))&&item.prep_status!=='ready'&&(!lite||!waitingForPayment)&&<button disabled={busy} onClick={()=>void perform(`/business/takeaway/items/${item.id}`,'POST',{status:lite||item.prep_status==='preparing'?'ready':'preparing'})}>{lite||item.prep_status==='preparing'?t('takeaway_mark_ready'):t('takeaway_start_preparation')}</button>}
   </div>)}
   <div className="row"><strong>{t('takeaway_total')} : {money(order.total_millimes,locale)}</strong><span>{t('takeaway_paid')} : {money(order.payments.paid_millimes,locale)} · {t('takeaway_due')} : {money(order.payments.due_millimes,locale)}</span></div>
   {!lite&&canManage&&['accepted','preparing'].includes(order.status)&&order.payments.paid_millimes===0&&<button disabled={busy} onClick={()=>void saveItems(order)}>{t('takeaway_save_quantities')}</button>}
   {canManage&&order.status==='created'&&<div className="row"><button disabled={busy} onClick={()=>void perform(`/business/takeaway/orders/${order.id}`,'PATCH',{status:'accepted'})}>{t('takeaway_accept')}</button><button className="danger" disabled={busy} onClick={()=>void perform(`/business/takeaway/orders/${order.id}`,'PATCH',{status:'cancelled'})}>{t('takeaway_cancel')}</button></div>}
   {!lite&&canManage&&order.status==='accepted'&&<button className="danger" disabled={busy} onClick={()=>void perform(`/business/takeaway/orders/${order.id}`,'PATCH',{status:'cancelled'})}>{t('takeaway_cancel_unpaid')}</button>}
   {canPay&&order.payments.due_millimes>0&&['accepted','preparing','ready'].includes(order.status)&&<form className={lite?"lite-takeaway-payment":"stack"} onSubmit={event=>void payOrder(event,order)}>
    {!lite&&<h4>{t('takeaway_record_payment')}</h4>}<label>{t('takeaway_amount_dt')}<input aria-label={t('takeaway_amount_pickup',{number:order.pickup_number})} type="number" min="0.001" max={(order.payments.due_millimes/1000).toFixed(3)} step="0.001" value={paymentAmounts[order.id]??(order.payments.due_millimes/1000).toFixed(3)} onChange={event=>setPaymentAmounts(current=>({...current,[order.id]:event.target.value}))}/></label>
    <label>{t('takeaway_payment_mode')}<select value={paymentModes[order.id]??'cash'} onChange={event=>setPaymentModes(current=>({...current,[order.id]:event.target.value as 'cash'|'card_terminal'}))}><option value="cash">{t('takeaway_cash')}</option><option value="card_terminal">{t('takeaway_card')}</option></select></label>
    {(paymentModes[order.id]??'cash')==='cash'&&<label>{t('takeaway_drawer')}<select value={drawers[order.id]??snapshot?.cash_drawers[0]?.id??''} onChange={event=>setDrawers(current=>({...current,[order.id]:Number(event.target.value)}))}>{snapshot?.cash_drawers.map(drawer=><option value={drawer.id} key={drawer.id}>{drawer.name}</option>)}</select></label>}
    <button disabled={busy}>{t(lite?'liteConfirmTakeawayPayment':'takeaway_save_payment')}</button>
   </form>}
   {lite&&canManage&&order.status==='accepted'&&order.payments.paid_millimes===0&&<div>
    <button className="secondary" disabled={busy} onClick={()=>void perform('/business/takeaway/orders/'+order.id,'PATCH',{status:'cancelled'})}>{t('takeaway_cancel_unpaid')}</button>
   </div>}
   {canManage&&order.status==='ready'&&(!lite||!waitingForPayment)&&<button disabled={busy||order.payments.due_millimes>0} onClick={()=>void perform(`/business/takeaway/orders/${order.id}`,'PATCH',{status:'handed_over'})}>{t('takeaway_handover')}</button>}
   {waitingForPayment&&['accepted','preparing'].includes(order.status)&&<p className="error">{t('takeaway_full_payment_required')}</p>}
   {(lite||order.payment_mode==='pay_at_pickup')&&order.payments.due_millimes>0&&order.status==='ready'&&<p className="error">{t('takeaway_balance_required')}</p>}
   {!lite&&['preparing','ready'].includes(order.status)&&<small>{t('takeaway_cancel_rule')}</small>}
  </article>})}</div>
  {!shownOrders.length&&<div className="panel">{t(filter==='active'?'takeaway_no_active':'takeaway_no_history')}</div>}
 </section>
}
