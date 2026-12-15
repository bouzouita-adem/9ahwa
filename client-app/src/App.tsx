import {useCallback,useEffect,useRef,useState} from 'react'
import type {CSSProperties} from 'react'
import {api,ApiError,errorText,money,secureUuidV4} from './api'
import {apiErrorMessages} from './apiErrors'
import {initialLocale,translate} from './i18n'
import type {Locale} from './i18n'
import {foodDeclarationsText} from './foodDeclarationsText'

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

export default function App(){
 const [locale,setLocale]=useState<Locale>(initialLocale);const [qr,setQr]=useState(new URLSearchParams(location.search).get('t')??'')
 const [menu,setMenu]=useState<Menu|null>(null);const [cat,setCat]=useState(0);const [cart,setCart]=useState<Record<number,number>>({})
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

 const total=menu?.products.reduce((sum,product)=>sum+((product.price_millimes+product.options.filter(option=>(chosen[product.id]??[]).includes(option.id)).reduce((value,option)=>value+option.price_delta_millimes,0))*(cart[product.id]??0)),0)??0
 const count=Object.values(cart).reduce((sum,quantity)=>sum+quantity,0)
 const selectionProblem=menu?.products.find(product=>(cart[product.id]??0)>0&&optionIssue(product,chosen[product.id]??[],locale))

 const load=()=>api<Menu>('/menu/'+encodeURIComponent(qr)).then(setMenu).catch(error=>setErr(error instanceof ApiError&&error.status===404?translate(locale,'menuUnavailable'):errorMessage(error)))
 const add=(id:number,delta:number)=>{attempt.current=null;const next=Math.max(0,Math.min(20,(cart[id]??0)+delta));setCart(current=>({...current,[id]:next}));if(next===0)setChosen(current=>({...current,[id]:[]}))}
 const toggleOption=(product:Product,optionId:number,group?:OptionGroup)=>{attempt.current=null;const selected=chosen[product.id]??[]
  if(group?.selection_mode==='single'){const ids=selected.filter(id=>!group.options.some(option=>option.id===id));if(!selected.includes(optionId))ids.push(optionId);setChosen(current=>({...current,[product.id]:ids}));return}
  if(group?.max_selections!==null&&group?.max_selections!==undefined&&!selected.includes(optionId)&&selectedCount(group,selected)>=group.max_selections){setErr(translate(locale,'chooseMax',{count:group.max_selections,group:group.name}));return}
  setChosen(current=>({...current,[product.id]:selected.includes(optionId)?selected.filter(id=>id!==optionId):[...selected,optionId]}))
 }
 const clearGroup=(product:Product,group:OptionGroup)=>{attempt.current=null;setChosen(current=>({...current,[product.id]:(current[product.id]??[]).filter(id=>!group.options.some(option=>option.id===id))}))}
 async function send(){if(!menu)return;if(selectionProblem){setErr(optionIssue(selectionProblem,chosen[selectionProblem.id]??[],locale));return}setBusy(true);setErr('');try{if(!attempt.current)attempt.current={id:secureUuidV4(),token:Array.from(crypto.getRandomValues(new Uint8Array(32)),value=>value.toString(16).padStart(2,'0')).join('')};const current=attempt.current;const result=await api<Order>('/menu/'+encodeURIComponent(qr)+'/orders','POST',{pin,request_id:current.id,tracking_token:current.token,items:Object.entries(cart).filter(([,quantity])=>quantity>0).map(([id,quantity])=>({product_id:Number(id),quantity,option_ids:chosen[Number(id)]??[]}))});setTracking(current.token);setOrder(result);setFeedbackRating(null);setFeedbackSubmitted(false);setCart({});setChosen({});attempt.current=null}catch(error){setErr(errorMessage(error))}finally{setBusy(false)}}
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
  <div className="grid">{menu.products.filter(product=>!cat||product.category_id===cat).map(product=><article className="panel stack" key={product.id}>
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
   {(cart[product.id]??0)>0&&product.options.length>0&&<div className="stack">
    {(product.option_groups??[]).map(group=>{const selected=chosen[product.id]??[];const groupCount=selectedCount(group,selected);return <fieldset className="stack" key={group.id}><legend>{group.name} · {t(group.selection_mode==='single'?'singleChoice':'multipleChoices')} · {t('minimum')} {group.min_selections}{group.max_selections!==null?` · ${t('maximum')} ${group.max_selections}`:''}</legend>
     {group.selection_mode==='single'&&group.min_selections===0&&<label className="row"><span>{t('none')}</span><input style={{width:'auto'}} type="radio" name={`product-${product.id}-group-${group.id}`} checked={groupCount===0} onChange={()=>clearGroup(product,group)}/></label>}
     {group.options.map(option=><label className="row" key={option.id}><span>{option.name} · +{money(option.price_delta_millimes,locale)}<small>{foodDeclarationsText(locale,'food')}: {localizedDeclaration(option.food_information,locale)||foodDeclarationsText(locale,'foodUnknown')}</small><small>{foodDeclarationsText(locale,'allergens')}: {localizedDeclaration(option.allergen_declarations,locale)||foodDeclarationsText(locale,'allergensUnknown')}</small></span><input style={{width:'auto'}} type={group.selection_mode==='single'?'radio':'checkbox'} name={`product-${product.id}-group-${group.id}`} checked={selected.includes(option.id)} disabled={group.selection_mode==='multiple'&&group.max_selections!==null&&groupCount>=group.max_selections&&!selected.includes(option.id)} onChange={()=>toggleOption(product,option.id,group)}/></label>)}
    </fieldset>})}
    {product.options.filter(option=>option.group_id===null).length>0&&<fieldset className="stack"><legend>{t('freeExtras')}</legend>{product.options.filter(option=>option.group_id===null).map(option=><label className="row" key={option.id}><span>{option.name} · +{money(option.price_delta_millimes,locale)}<small>{foodDeclarationsText(locale,'food')}: {localizedDeclaration(option.food_information,locale)||foodDeclarationsText(locale,'foodUnknown')}</small><small>{foodDeclarationsText(locale,'allergens')}: {localizedDeclaration(option.allergen_declarations,locale)||foodDeclarationsText(locale,'allergensUnknown')}</small></span><input style={{width:'auto'}} type="checkbox" checked={(chosen[product.id]??[]).includes(option.id)} onChange={()=>toggleOption(product,option.id)}/></label>)}</fieldset>}
    {optionIssue(product,chosen[product.id]??[],locale)&&<p className="error" role="status">{optionIssue(product,chosen[product.id]??[],locale)}</p>}
   </div>}
   <div className="row"><span className="price">{money(product.price_millimes,locale)}</span><div className="row"><button className="secondary" disabled={busy||!cart[product.id]} aria-label={t('removeOne',{product:product.name})} onClick={()=>add(product.id,-1)}>−</button><strong>{cart[product.id]??0}</strong><button disabled={busy} aria-label={t('addOne',{product:product.name})} onClick={()=>add(product.id,1)}>+</button></div></div>
  </article>)}</div>
  {serviceInfo&&<div className="success" role="status">{serviceInfo}</div>}
  {menu.table.open&&<section className="panel stack"><h3>{t('help')}</h3><label htmlFor="service-pin">{t('pin')}</label><input id="service-pin" inputMode="numeric" autoComplete="off" placeholder={t('pinSix')} maxLength={6} value={pin} onChange={event=>setPin(event.target.value.replace(/\D/g,''))}/><div className="row"><button className="secondary" disabled={busy||pin.length!==6} onClick={()=>void requestService('call_server')}>{t('callWaiter')}</button><button className="secondary" disabled={busy||pin.length!==6} onClick={()=>void requestService('request_bill')}>{t('requestBill')}</button></div></section>}
  {order&&<div className="panel"><div className="eyebrow">{t('tracking')}</div><h2>{t('orderNumber',{id:order.id})}</h2><div className="row"><span className="pill">{t(order.status)??order.status}</span><strong>{money(order.total_millimes,locale)}</strong></div><p>{t('trackingRefresh')}</p></div>}
  {menu.edition!=='lite'&&order?.status==='served'&&<section className="panel stack"><h3>{t('feedbackTitle')}</h3>{feedbackSubmitted?<p role="status">{t('feedbackThanks')}</p>:<><p>{t('feedbackPrompt')}</p><div className="row" role="group" aria-label={t('feedbackPrompt')}>{[1,2,3,4,5].map(rating=><button type="button" className="feedback-rating" aria-label={t('ratingLabel',{rating})} aria-pressed={feedbackRating===rating} disabled={busy} key={rating} onClick={()=>setFeedbackRating(rating)}>{rating} ★</button>)}</div><button disabled={busy||feedbackRating===null} onClick={()=>void submitFeedback()}>{t('feedbackSend')}</button></>}</section>}
  <section className="panel cart stack"><div className="row"><h3>{t('cart',{count})}</h3><strong className="price">{money(total,locale)}</strong></div>{count>0&&<><label htmlFor="pin">{t('temporaryPin')}</label><input id="pin" type="text" inputMode="numeric" autoComplete="off" maxLength={6} value={pin} onChange={event=>setPin(event.target.value.replace(/\D/g,''))}/>{selectionProblem&&<p className="error" role="status">{optionIssue(selectionProblem,chosen[selectionProblem.id]??[],locale)}</p>}<button disabled={busy||pin.length!==6||!menu.table.open||Boolean(selectionProblem)} onClick={()=>void send()}>{busy?t('sending'):t('confirmOrder')}</button></>}</section>
 </main>
}
