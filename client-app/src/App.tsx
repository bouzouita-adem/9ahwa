import {useEffect,useState,useRef} from 'react'
import type {CSSProperties} from 'react'
import {api,money,errorText,statusLabel} from './api'
type ProductOption={id:number;name:string;price_delta_millimes:number;group_id:number|null}
type OptionGroup={id:number;name:string;selection_mode:'single'|'multiple';min_selections:number;max_selections:number|null;options:ProductOption[]}
type Product={id:number;category_id:number;name:string;description:string|null;price_millimes:number;options:ProductOption[];option_groups:OptionGroup[]}
type Menu={restaurant:{name:string;color:string};table:{name:string;open:boolean};categories:{id:number;name:string}[];products:Product[]}
type Order={id:number;status:string;total_millimes:number}
function selectedCount(group:OptionGroup,ids:number[]):number{return group.options.filter(option=>ids.includes(option.id)).length}
function optionIssue(product:Product,ids:number[]):string{
 for(const group of product.option_groups??[]){const count=selectedCount(group,ids)
  if(count<group.min_selections)return `Choisissez au moins ${group.min_selections} option(s) dans « ${group.name} ».`
  if(group.max_selections!==null&&count>group.max_selections)return `Choisissez au plus ${group.max_selections} option(s) dans « ${group.name} ».`
  if(group.selection_mode==='single'&&count>1)return `Choisissez une seule option dans « ${group.name} ».`
 }
 return ''
}
export default function App(){
 const [qr,setQr]=useState(new URLSearchParams(location.search).get('t')??'');const [menu,setMenu]=useState<Menu|null>(null);const [cat,setCat]=useState(0);const [cart,setCart]=useState<Record<number,number>>({});const [chosen,setChosen]=useState<Record<number,number[]>>({});const [pin,setPin]=useState('');const [order,setOrder]=useState<Order|null>(null);const [tracking,setTracking]=useState('');const [err,setErr]=useState('');const [serviceInfo,setServiceInfo]=useState('');const [busy,setBusy]=useState(false);const attempt=useRef<{id:string;token:string}|null>(null)
 const load=()=>api<Menu>('/menu/'+encodeURIComponent(qr)).then(setMenu).catch(e=>setErr(errorText(e)))
 useEffect(()=>{if(!qr)return;let alive=true;api<Menu>('/menu/'+encodeURIComponent(qr)).then(d=>{if(alive)setMenu(d)}).catch(e=>{if(alive)setErr(errorText(e))});return()=>{alive=false}},[qr]);
 useEffect(()=>{if(!tracking)return;const id=setInterval(()=>api<Order>('/tracking','POST',{token:tracking}).then(setOrder).catch(e=>setErr(errorText(e))),5000);return()=>clearInterval(id)},[tracking]);
 const total=menu?.products.reduce((sum,p)=>sum+((p.price_millimes+p.options.filter(o=>(chosen[p.id]??[]).includes(o.id)).reduce((value,o)=>value+o.price_delta_millimes,0))*(cart[p.id]??0)),0)??0;const count=Object.values(cart).reduce((a,b)=>a+b,0)
 const selectionProblem=menu?.products.find(product=>(cart[product.id]??0)>0&&optionIssue(product,chosen[product.id]??[]))
 const add=(id:number,delta:number)=>{attempt.current=null;const next=Math.max(0,Math.min(20,(cart[id]??0)+delta));setCart(c=>({...c,[id]:next}));if(next===0)setChosen(c=>({...c,[id]:[]}))}
 const toggleOption=(product:Product,optionId:number,group?:OptionGroup)=>{attempt.current=null
  const selected=chosen[product.id]??[]
  if(group?.selection_mode==='single'){
   const ids=selected.filter(id=>!group.options.some(option=>option.id===id))
   if(!selected.includes(optionId))ids.push(optionId)
   setChosen(current=>({...current,[product.id]:ids}));return
  }
  if(group?.max_selections!==null&&group?.max_selections!==undefined&&!selected.includes(optionId)
    &&selectedCount(group,selected)>=group.max_selections){setErr(`Choisissez au plus ${group.max_selections} option(s) dans « ${group.name} ».`);return}
  setChosen(current=>({...current,[product.id]:selected.includes(optionId)?selected.filter(id=>id!==optionId):[...selected,optionId]}))
 }
 const clearGroup=(product:Product,group:OptionGroup)=>{attempt.current=null;setChosen(current=>({...current,[product.id]:(current[product.id]??[]).filter(id=>!group.options.some(option=>option.id===id))}))}
 async function send(){if(selectionProblem){setErr(optionIssue(selectionProblem,chosen[selectionProblem.id]??[]));return}setBusy(true);setErr('');try{if(!attempt.current){attempt.current={id:crypto.randomUUID(),token:Array.from(crypto.getRandomValues(new Uint8Array(32)),b=>b.toString(16).padStart(2,'0')).join('')}}const a=attempt.current;const result=await api<Order>('/menu/'+encodeURIComponent(qr)+'/orders','POST',{pin,request_id:a.id,tracking_token:a.token,items:Object.entries(cart).filter(([,q])=>q>0).map(([id,q])=>({product_id:Number(id),quantity:q,option_ids:chosen[Number(id)]??[]}))});setTracking(a.token);setOrder(result);setCart({});setChosen({});attempt.current=null}catch(e){setErr(errorText(e))}finally{setBusy(false)}}
 async function requestService(type:'call_server'|'request_bill'){
  setBusy(true);setErr('');setServiceInfo('')
  try{await api('/menu/'+encodeURIComponent(qr)+'/service','POST',{pin,type});setServiceInfo(type==='call_server'?'Serveur prévenu.':'Demande d’addition envoyée.')}
  catch(e){setErr(errorText(e))}finally{setBusy(false)}
 }
 if(!qr)return <main className="shell menu"><div className="panel login"><div className="eyebrow">RestoFlow · Client</div><h1>À table !</h1><p>Scannez le QR Code de votre table pour ouvrir votre menu.</p><form className="stack" onSubmit={e=>{e.preventDefault();const t=String(new FormData(e.currentTarget).get('qr')).trim();setQr(t);history.replaceState(null,'','?t='+encodeURIComponent(t))}}><label>Code de table (test)</label><input name="qr" required/><button>Ouvrir le menu</button></form></div></main>
 if(!menu)return <main className="shell menu"><h1>Menu</h1>{err?<div className="error">{err}</div>:<p>Chargement…</p>}<a className="action secondary" href="/">Retour</a></main>
 return <main className="shell menu" style={{'--accent':menu.restaurant.color} as CSSProperties}><header className="top"><div className="brand">{menu.restaurant.name}</div><span className="pill">{menu.table.name}</span></header><div className="hero"><div className="eyebrow">Notre carte</div><h1>Un moment à savourer.</h1><p>Commandez simplement depuis votre table.</p></div>{err&&<div className="error" role="alert">{err}</div>}{!menu.table.open&&<div className="panel row"><p>Demandez au personnel d’ouvrir votre table.</p><button className="secondary" onClick={load}>Actualiser</button></div>}<div className="tabs"><button className={cat===0?'active':''} onClick={()=>setCat(0)}>Tous</button>{menu.categories.map(c=><button key={c.id} className={cat===c.id?'active':''} onClick={()=>setCat(c.id)}>{c.name}</button>)}</div><div className="grid">{menu.products.filter(p=>!cat||p.category_id===cat).map(p=><article className="panel stack" key={p.id}><div className="eyebrow">À découvrir</div><h2>{p.name}</h2><p>{p.description||'Préparé à la commande'}</p>{(cart[p.id]??0)>0&&p.options.length>0&&<div className="stack">
  {(p.option_groups??[]).map(group=>{const selected=chosen[p.id]??[];const countInGroup=selectedCount(group,selected);return <fieldset className="stack" key={group.id}><legend>{group.name} · {group.selection_mode==='single'?'choix unique':'choix multiples'} · min. {group.min_selections}{group.max_selections!==null?` · max. ${group.max_selections}`:''}</legend>
   {group.selection_mode==='single'&&group.min_selections===0&&<label className="row"><span>Aucun</span><input style={{width:'auto'}} type="radio" name={`product-${p.id}-group-${group.id}`} checked={countInGroup===0} onChange={()=>clearGroup(p,group)}/></label>}
   {group.options.map(option=><label className="row" key={option.id}><span>{option.name} · +{money(option.price_delta_millimes)}</span><input style={{width:'auto'}} type={group.selection_mode==='single'?'radio':'checkbox'} name={`product-${p.id}-group-${group.id}`} checked={selected.includes(option.id)} disabled={group.selection_mode==='multiple'&&group.max_selections!==null&&countInGroup>=group.max_selections&&!selected.includes(option.id)} onChange={()=>toggleOption(p,option.id,group)}/></label>)}
  </fieldset>})}
  {p.options.filter(option=>option.group_id===null).length>0&&<fieldset className="stack"><legend>Suppléments libres (facultatifs)</legend>{p.options.filter(option=>option.group_id===null).map(option=><label className="row" key={option.id}><span>{option.name} · +{money(option.price_delta_millimes)}</span><input style={{width:'auto'}} type="checkbox" checked={(chosen[p.id]??[]).includes(option.id)} onChange={()=>toggleOption(p,option.id)}/></label>)}</fieldset>}
  {optionIssue(p,chosen[p.id]??[])&&<p className="error" role="status">{optionIssue(p,chosen[p.id]??[])}</p>}
 </div>}<div className="row"><span className="price">{money(p.price_millimes)}</span><div className="row"><button className="secondary" disabled={busy||!cart[p.id]} onClick={()=>add(p.id,-1)}>−</button><strong>{cart[p.id]??0}</strong><button disabled={busy} onClick={()=>add(p.id,1)}>+</button></div></div></article>)}</div>{serviceInfo&&<div className="success">{serviceInfo}</div>}{menu.table.open&&<section className="panel stack"><h3>Besoin d’aide ?</h3><label>Code PIN de votre table</label><input inputMode="numeric" autoComplete="off" placeholder="PIN 6 chiffres" maxLength={6} value={pin} onChange={e=>setPin(e.target.value.replace(/\D/g,''))}/><div className="row"><button className="secondary" disabled={busy||pin.length!==6} onClick={()=>void requestService('call_server')}>Appeler le serveur</button><button className="secondary" disabled={busy||pin.length!==6} onClick={()=>void requestService('request_bill')}>Demander l’addition</button></div></section>}{order&&<div className="panel"><div className="eyebrow">Suivi de commande</div><h2>Commande #{order.id}</h2><div className="row"><span className="pill">{statusLabel[order.status]??order.status}</span><strong>{money(order.total_millimes)}</strong></div><p>Actualisation toutes les 5 secondes. Gardez cette page ouverte.</p></div>}<section className="panel cart stack"><div className="row"><h3>Mon panier · {count}</h3><strong className="price">{money(total)}</strong></div>{count>0&&<><label htmlFor="pin">PIN temporaire fourni par le personnel</label><input id="pin" type="text" inputMode="numeric" autoComplete="off" maxLength={6} value={pin} onChange={e=>setPin(e.target.value.replace(/\D/g,''))}/>{selectionProblem&&<p className="error" role="status">{optionIssue(selectionProblem,chosen[selectionProblem.id]??[])}</p>}<button disabled={busy||pin.length!==6||!menu.table.open||Boolean(selectionProblem)} onClick={send}>{busy?'Envoi…':'Confirmer la commande'}</button></>}</section></main>
}
