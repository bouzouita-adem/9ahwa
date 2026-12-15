import {useCallback,useEffect,useRef,useState} from 'react'
import type {CSSProperties} from 'react'
import {api,ApiError,errorText,money,secureUuidV4} from './api'
import {apiErrorMessages} from './apiErrors'
import {initialLocale,translate} from './i18n'
import type {Locale} from './i18n'
import {foodDeclarationsText} from './foodDeclarationsText'
import {
 addConfiguration, canAddConfiguration, changeLineQuantity, clearGroupSelection,
 configuredUnitPrice, isSingleChoice, orderItems, toggleOptionSelection,
} from './cart'
import type {CartLine} from './cart'

type LocalizedDeclaration={fr:string|null;en:string|null;ar:string|null}|null
type ProductOption={id:number;name:string;price_delta_millimes:number;group_id:number|null;food_information:LocalizedDeclaration;allergen_declarations:LocalizedDeclaration}
type OptionGroup={id:number;name:string;selection_mode:'single'|'multiple';min_selections:number;max_selections:number|null;options:ProductOption[]}
type Product={id:number;category_id:number;name:string;description:string|null;food_information:LocalizedDeclaration;allergen_declarations:LocalizedDeclaration;price_millimes:number;options:ProductOption[];option_groups:OptionGroup[]}
type Menu={edition?:'v3'|'lite';restaurant:{name:string;color:string};table:{name:string;open:boolean};categories:{id:number;name:string}[];products:Product[]}
type Order={id:number;status:string;total_millimes:number}

function selectedCount(group:OptionGroup,ids:number[]):number{return group.options.filter(option=>ids.includes(option.id)).length}
function optionIssue(product:Product,ids:number[],locale:Locale):string{
 for(const group of product.option_groups??[]){const count=selectedCount(group,ids)
  if(count<group.min_selections)return translate(locale,'chooseMin',{count:group.min_selections,group:group.name})
  if(group.max_selections!==null&&count>group.max_selections)return translate(locale,'chooseMax',{count:group.max_selections,group:group.name})
  if(group.selection_mode==='single'&&count>1)return translate(locale,'chooseSingle',{group:group.name})
 }
 return ''
}
function localizedDeclaration(value:LocalizedDeclaration,locale:Locale):string{return value?.[locale]?.trim()??''}

function OptionCard({option,locale,selected,disabled,onClick}:{
 option:ProductOption;locale:Locale;selected:boolean;disabled:boolean;onClick:()=>void
}){
 const surcharge=option.price_delta_millimes
 return <button type="button" className="secondary option-card" aria-pressed={selected} disabled={disabled} onClick={onClick}>
  <span className="option-copy">
   <span className="option-title">
    <span>{option.name}</span>
    {surcharge!==0&&<span className="price">{surcharge>0?'+':''}{money(surcharge,locale)}</span>}
   </span>
   <small>{foodDeclarationsText(locale,'food')}: {localizedDeclaration(option.food_information,locale)||foodDeclarationsText(locale,'foodUnknown')}</small>
   <small>{foodDeclarationsText(locale,'allergens')}: {localizedDeclaration(option.allergen_declarations,locale)||foodDeclarationsText(locale,'allergensUnknown')}</small>
  </span>
  <span className="option-check" aria-hidden="true">{selected?'✓':''}</span>
 </button>
}

export default function App(){
 const [locale,setLocale]=useState<Locale>(initialLocale);const [qr,setQr]=useState(new URLSearchParams(location.search).get('t')??'')
 const [menu,setMenu]=useState<Menu|null>(null);const [cat,setCat]=useState(0);const [cart,setCart]=useState<CartLine[]>([])
 const [chosen,setChosen]=useState<Record<number,number[]>>({});const [pin,setPin]=useState('');const [order,setOrder]=useState<Order|null>(null)
 const [tracking,setTracking]=useState('');const [err,setErr]=useState('');const [serviceInfo,setServiceInfo]=useState('');const [feedbackRating,setFeedbackRating]=useState<number|null>(null);const [feedbackSubmitted,setFeedbackSubmitted]=useState(false)
 const [busy,setBusy]=useState(false);const attempt=useRef<{id:string;token:string}|null>(null)
 const direction=locale==='ar'?'rtl':'ltr'
 const t=(key:string,values:Record<string,string|number>={})=>translate(locale,key,values)
 const errorMessage=useCallback((error:unknown)=>error instanceof ApiError&&error.status===0?(error.message==='request-network-failure'?apiErrorMessages[locale].networkFailure:translate(locale,'requestOutcomeUncertain')):errorText(error),[locale])
 const languagePicker=<label className="language-picker" dir={direction}>{t('language')}<select aria-label={t('language')} value={locale} onChange={event=>setLocale(event.target.value as Locale)}><option value="fr">{t('french')}</option><option value="en">{t('english')}</option><option value="ar">{t('arabic')}</option></select></label>

 useEffect(()=>{document.documentElement.lang=locale;document.documentElement.dir=direction;try{localStorage.setItem('restoflow-client-locale',locale)}catch{/* Locale is still available for this page. */}},[locale,direction])
 useEffect(()=>{if(!qr)return;let alive=true;api<Menu>('/menu/'+encodeURIComponent(qr)).then(data=>{if(alive)setMenu(data)}).catch(error=>{if(alive)setErr(error instanceof ApiError&&error.status===404?translate(locale,'menuUnavailable'):errorMessage(error))});return()=>{alive=false}},[qr,locale,errorMessage])
 useEffect(()=>{if(!tracking)return;let alive=true;let stopped=false;let timeout:number|undefined;const poll=async()=>{try{const value=await api<Order>('/tracking','POST',{token:tracking});if(alive)setOrder(value)}catch(error){if(!alive)return;if(error instanceof ApiError&&error.status===404){stopped=true;setTracking('');setErr(translate(locale,'trackingUnavailable'))}else setErr(errorMessage(error))}finally{if(alive&&!stopped)timeout=window.setTimeout(()=>void poll(),5000)}};void poll();return()=>{alive=false;if(timeout!==undefined)window.clearTimeout(timeout)}},[tracking,locale,errorMessage])

 const cartLines=cart.map(line=>{
  const product=menu?.products.find(item=>item.id===line.product_id)
  const options=product?.options.filter(option=>line.option_ids.includes(option.id))??[]
  const unavailable=!product||options.length!==line.option_ids.length||Boolean(optionIssue(product,line.option_ids,locale))
  const totalMillimes=product&&!unavailable?configuredUnitPrice(product,line.option_ids)*line.quantity:0
  return {line,product,options,unavailable,totalMillimes}
 })
 const total=cartLines.reduce((sum,item)=>sum+item.totalMillimes,0)
 const count=cart.reduce((sum,line)=>sum+line.quantity,0)
 const cartUnavailable=cartLines.some(item=>item.unavailable)

 const load=()=>api<Menu>('/menu/'+encodeURIComponent(qr)).then(setMenu).catch(error=>setErr(error instanceof ApiError&&error.status===404?translate(locale,'menuUnavailable'):errorMessage(error)))

 function selectOption(productId:number,optionId:number,group?:OptionGroup){
  setChosen(current=>({...current,[productId]:toggleOptionSelection(current[productId]??[],optionId,group)}))
 }

 function clearGroup(productId:number,group:OptionGroup){
  setChosen(current=>({...current,[productId]:clearGroupSelection(current[productId]??[],group)}))
 }

 function addToCart(product:Product,selected:number[]){
  attempt.current=null
  setCart(current=>addConfiguration(current,product,selected))
 }

 function changeQuantity(key:string,delta:1|-1){
  attempt.current=null
  setCart(current=>changeLineQuantity(current,key,delta))
 }

 async function send(){
  if(!menu||cartUnavailable||cart.length===0)return
  setBusy(true);setErr('')
  try{
   if(!attempt.current)attempt.current={id:secureUuidV4(),token:Array.from(crypto.getRandomValues(new Uint8Array(32)),value=>value.toString(16).padStart(2,'0')).join('')}
   const current=attempt.current
   const result=await api<Order>('/menu/'+encodeURIComponent(qr)+'/orders','POST',{
    pin,request_id:current.id,tracking_token:current.token,items:orderItems(cart),
   })
   setTracking(current.token);setOrder(result);setFeedbackRating(null);setFeedbackSubmitted(false)
   setCart([]);setChosen({});attempt.current=null
  }catch(error){setErr(errorMessage(error))}finally{setBusy(false)}
 }
 async function requestService(type:'call_server'|'request_bill'){setBusy(true);setErr('');setServiceInfo('');try{await api('/menu/'+encodeURIComponent(qr)+'/service','POST',{pin,type});setServiceInfo(type==='call_server'?t('waiterNotified'):t('billRequested'))}catch(error){if(error instanceof ApiError&&error.status===409)setServiceInfo(t('serviceAlreadyOpen'));else setErr(errorMessage(error))}finally{setBusy(false)}}
 async function submitFeedback(){if(!tracking||!feedbackRating)return;setBusy(true);setErr('');try{const result=await api<{submitted:boolean;rating:number}>('/tracking/feedback','POST',{token:tracking,rating:feedbackRating});setFeedbackRating(result.rating);setFeedbackSubmitted(result.submitted)}catch(error){setErr(errorMessage(error))}finally{setBusy(false)}}

 if(!qr)return <main className="shell menu" lang={locale} dir={direction}><div className="row" style={{justifyContent:'flex-end'}}>{languagePicker}</div><section className="panel login"><div className="eyebrow">{t('client')}</div><h1>{t('welcome')}</h1><p>{t('scan')}</p><form className="stack" onSubmit={event=>{event.preventDefault();const code=String(new FormData(event.currentTarget).get('qr')).trim();setQr(code);history.replaceState(null,'','?t='+encodeURIComponent(code))}}><label htmlFor="qr-code">{t('qrCode')}</label><input id="qr-code" name="qr" required/><button>{t('openMenu')}</button></form></section></main>
 if(!menu)return <main className="shell menu" lang={locale} dir={direction}><header className="top"><h1>{t('menu')}</h1>{languagePicker}</header>{err?<div className="error" role="alert">{err}</div>:<p>{t('loading')}</p>}<a className="action secondary" href="/">{t('back')}</a></main>

 return <main className="shell menu" lang={locale} dir={direction} style={{'--accent':menu.restaurant.color} as CSSProperties}>
  <header className="top"><div className="brand">{menu.restaurant.name}</div><span className="pill">{menu.table.name}</span>{languagePicker}</header>
  <div className="hero"><div className="eyebrow">{t('ourMenu')}</div><h1>{t('heroTitle')}</h1><p>{t('orderIntro')}</p><small>{t('contentLanguageNotice')}</small></div>
  {err&&<div className="error" role="alert">{err}</div>}
  {!menu.table.open&&<div className="panel row"><p>{t('askStaffOpen')}</p><button className="secondary" onClick={()=>void load()}>{t('refresh')}</button></div>}
  <div className="tabs"><button type="button" aria-pressed={cat===0} className={cat===0?'active':''} onClick={()=>setCat(0)}>{t('all')}</button>{menu.categories.map(category=><button type="button" aria-pressed={cat===category.id} key={category.id} className={cat===category.id?'active':''} onClick={()=>setCat(category.id)}>{category.name}</button>)}</div>
  <div className="grid">{menu.products.filter(product=>!cat||product.category_id===cat).map(product=>{
   const selected=chosen[product.id]??[]
   const issue=optionIssue(product,selected,locale)
   const looseOptions=product.options.filter(option=>option.group_id===null)
   const unitPrice=configuredUnitPrice(product,selected)
   return <article className="panel stack" key={product.id}>
   <div className="eyebrow">{t('discover')}</div><h2>{product.name}</h2><p>{product.description||t('prepared')}</p>
   <section className="panel stack" aria-label={foodDeclarationsText(locale,'title')}>
    <strong>{foodDeclarationsText(locale,'title')}</strong>
    <dl className="food-declarations">
     <div>
      <dt>{foodDeclarationsText(locale,'food')}</dt>
      <dd>{localizedDeclaration(product.food_information,locale)||<p className="error" role="note">{foodDeclarationsText(locale,'foodUnknown')}</p>}</dd>
     </div>
     <div>
      <dt>{foodDeclarationsText(locale,'allergens')}</dt>
      <dd>{localizedDeclaration(product.allergen_declarations,locale)||<p className="error" role="note">{foodDeclarationsText(locale,'allergensUnknown')}</p>}</dd>
     </div>
    </dl>
   </section>
   {(product.option_groups??[]).map(group=>{
    const groupCount=selectedCount(group,selected)
    const singleChoice=isSingleChoice(group)
    return <fieldset className="option-group stack" key={group.id}>
     <legend>{group.name}</legend>
     <small>{t(singleChoice?'singleChoice':'multipleChoices')} · {t('minimum')} {group.min_selections}{group.max_selections!==null?' · '+t('maximum')+' '+group.max_selections:''}</small>
     {singleChoice&&group.min_selections===0&&
      <button type="button" className="secondary option-card" aria-pressed={groupCount===0} disabled={busy} onClick={()=>clearGroup(product.id,group)}>
       <span>{t('noExtras')}</span><span className="option-check" aria-hidden="true">{groupCount===0?'✓':''}</span>
      </button>}
     {group.options.map(option=><OptionCard key={option.id} option={option} locale={locale}
      selected={selected.includes(option.id)}
      disabled={busy||(!singleChoice&&group.max_selections!==null&&groupCount>=group.max_selections&&!selected.includes(option.id))}
      onClick={()=>selectOption(product.id,option.id,group)}/>)}
    </fieldset>
   })}
   {looseOptions.length>0&&<fieldset className="option-group stack">
    <legend>{t('freeExtras')}</legend>
    {looseOptions.map(option=><OptionCard key={option.id} option={option} locale={locale}
     selected={selected.includes(option.id)} disabled={busy} onClick={()=>selectOption(product.id,option.id)}/>)}
   </fieldset>}
   {issue&&<p className="muted" role="status">{issue}</p>}
   <div className="row">
    <span className="price">{money(product.price_millimes,locale)}</span>
    <button type="button" disabled={busy||Boolean(issue)||!canAddConfiguration(cart,product.id,selected)}
     onClick={()=>addToCart(product,selected)}>
     {t('addToCart')}{unitPrice!==product.price_millimes?' · '+money(unitPrice,locale):''}
    </button>
   </div>
  </article>})}</div>
  {serviceInfo&&<div className="success" role="status">{serviceInfo}</div>}
  {menu.table.open&&<section className="panel stack"><h3>{t('help')}</h3><label htmlFor="service-pin">{t('pin')}</label><input id="service-pin" inputMode="numeric" autoComplete="off" placeholder={t('pinSix')} maxLength={6} value={pin} onChange={event=>setPin(event.target.value.replace(/\D/g,''))}/><div className="row"><button className="secondary" disabled={busy||pin.length!==6} onClick={()=>void requestService('call_server')}>{t('callWaiter')}</button><button className="secondary" disabled={busy||pin.length!==6} onClick={()=>void requestService('request_bill')}>{t('requestBill')}</button></div></section>}
  {order&&<div className="panel"><div className="eyebrow">{t('tracking')}</div><h2>{t('orderNumber',{id:order.id})}</h2><div className="row"><span className="pill">{t(order.status)??order.status}</span><strong>{money(order.total_millimes,locale)}</strong></div><p>{t('trackingRefresh')}</p></div>}
  {menu.edition!=='lite'&&order?.status==='served'&&<section className="panel stack"><h3>{t('feedbackTitle')}</h3>{feedbackSubmitted?<p role="status">{t('feedbackThanks')}</p>:<><p>{t('feedbackPrompt')}</p><div className="row" role="group" aria-label={t('feedbackPrompt')}>{[1,2,3,4,5].map(rating=><button type="button" className="feedback-rating" aria-label={t('ratingLabel',{rating})} aria-pressed={feedbackRating===rating} disabled={busy} key={rating} onClick={()=>setFeedbackRating(rating)}>{rating} ★</button>)}</div><button disabled={busy||feedbackRating===null} onClick={()=>void submitFeedback()}>{t('feedbackSend')}</button></>}</section>}
  <section id="cart" className="panel cart stack">
   <div className="row"><h3>{t('cart',{count})}</h3><strong className="price">{money(total,locale)}</strong></div>
   {count>0&&<>
    <ul className="cart-lines">
     {cartLines.map(({line,product,options,unavailable,totalMillimes})=>{
      const description=options.map(option=>option.name).join(' · ')
      const configuration=description||(line.option_ids.length===0&&product?.options.length?t('noExtras'):'')
      const label=configuration?line.product_name+' · '+configuration:line.product_name
      return <li key={line.key} className="cart-line">
       <div className="cart-line-copy">
        <strong>{line.product_name}</strong>
        {configuration&&<small>{configuration}</small>}
        {unavailable?<small className="error" role="status">{t('cartLineUnavailable')}</small>
         :<span className="price">{money(totalMillimes,locale)}</span>}
       </div>
       <div className="cart-line-quantity">
        <button type="button" className="secondary" disabled={busy} aria-label={t('removeOne',{product:label})}
         onClick={()=>changeQuantity(line.key,-1)}>−</button>
        <strong>{line.quantity}</strong>
        <button type="button" disabled={busy||unavailable||!canAddConfiguration(cart,line.product_id,line.option_ids)}
         aria-label={t('addOne',{product:label})} onClick={()=>changeQuantity(line.key,1)}>+</button>
       </div>
      </li>
     })}
    </ul>
    <label htmlFor="pin">{t('temporaryPin')}</label>
    <input id="pin" type="text" inputMode="numeric" autoComplete="off" maxLength={6} value={pin} onChange={event=>setPin(event.target.value.replace(/\D/g,''))}/>
    <button disabled={busy||pin.length!==6||!menu.table.open||cartUnavailable} onClick={()=>void send()}>{busy?t('sending'):t('confirmOrder')}</button>
   </>}
  </section>
  {count>0&&<a href="#cart" className="action cart-shortcut">{t('cart',{count})} · {money(total,locale)}</a>}
 </main>
}
