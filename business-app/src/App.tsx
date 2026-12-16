import {lazy,Suspense,useEffect,useState} from 'react'
import type {FormEvent} from 'react'
import {api,errorText,money,statusLabel} from './api'
import Operations from './Operations'
import DailySummary from './DailySummary'
import LiteWorkspaceNavigation from './LiteWorkspaceNavigation'
import type {LiteSection} from './LiteWorkspaceNavigation'
import CashLedgerView from './CashLedgerView'
import ClosingView from './ClosingView'
import FinancialAuditView from './FinancialAuditView'
import ProductOptions from './ProductOptions'
import TableSessionActions from './TableSessionActions'
import FoodDeclarationsEditor from './FoodDeclarationsEditor'
import TakeawayView from './TakeawayView'
import PrinterSettings from './PrinterSettings'
import {BusinessLocaleProvider,LanguagePicker} from './i18n'
import {useBusinessLocale} from './locale-context'
import {clientAppUrl,menuUrl} from './clientMenuUrl'
const BranchProductCatalog=lazy(()=>import('./BranchProductCatalog'))
const FloorLayout=lazy(()=>import('./FloorLayout'))
const ReservationsView=lazy(()=>import('./ReservationsView'))
const CustomerFeedbackView=lazy(()=>import('./CustomerFeedbackView'))
const SyncStatusView=lazy(()=>import('./SyncStatusView'))
const SubscriptionNoticesView=lazy(()=>import('./SubscriptionNoticesView'))
const ManagerInvitationAccept=lazy(()=>import('./ManagerInvitationAccept'))

type ProductOption={id:number;group_id:number|null;name:string;price_delta_millimes:number;available:boolean|number;food_information:LocalizedDeclaration;allergen_declarations:LocalizedDeclaration}
type ProductOptionGroup={id:number;name:string;selection_mode:'single'|'multiple';min_selections:number;max_selections:number|null;options:ProductOption[]}
type LocalizedDeclaration={fr:string|null;en:string|null;ar:string|null}|null
type Product={id:number;category_id:number;name:string;description:string|null;food_information:LocalizedDeclaration;allergen_declarations:LocalizedDeclaration;price_millimes:number;available:boolean|number;station:'bar'|'kitchen';options:ProductOption[];option_groups:ProductOptionGroup[]}
type Branch={id:number;name:string}
type Table={id:number;name:string;branch_id:number|null;zone_id:number|null;layout_x:number|null;layout_y:number|null;qr_token:string;visit_id:string|null;visit_expires_at:string|null}
type FloorZone={id:number;branch_id:number|null;name:string;color:string;sort_order:number;price_overrides?:Record<number,number>}
type OrderItem={id:number;name:string;quantity:number;unit_millimes:number;station:'bar'|'kitchen';selected_options:{name:string;group_name?:string|null;price_delta_millimes:number}[]}
type Order={id:number;table_name:string;status:string;total_millimes:number;items:OrderItem[]}
type Data={restaurant:{name:string;color:string;auto_accept:boolean|number};branches:Branch[];categories:{id:number;name:string}[];products:Product[];tables:Table[];zones:FloorZone[];floor_plan_enabled:boolean;zone_pricing_enabled:boolean;table_session_mutations_enabled:boolean;orders:Order[]}
const next:Record<string,string[]>={pending:['accepted','rejected'],accepted:['preparing','rejected'],preparing:['ready'],ready:['served']}
function AppContent(){
 const {locale,t}=useBusinessLocale()
 const [edition,setEdition]=useState<'v3'|'lite'|null>(null)
 useEffect(()=>{
  let live=true
  let retry:number|undefined
  async function checkEdition(){
   try{
    const result=await api<{edition:'v3'|'lite'}>('/health')
    if(live)setEdition(result.edition??'v3')
   }catch{
    if(live)retry=window.setTimeout(()=>void checkEdition(),3000)
   }
  }
  void checkEdition()
  return()=>{live=false;window.clearTimeout(retry)}
 },[])
 const lite=edition==='lite'
 const orderStatus=(status:string)=>t(status)===status?statusLabel[status]??status:t(status)
 const [inviteToken,setInviteToken]=useState(()=>new URLSearchParams(window.location.hash.slice(1)).get('manager-invitation')??'')
 const [token,setToken]=useState('');const [role,setRole]=useState('owner');const [data,setData]=useState<Data|null>(null);const [tab,setTab]=useState('Commandes');const [err,setErr]=useState('');const [info,setInfo]=useState('');const [busy,setBusy]=useState(false);const [pins,setPins]=useState<Record<number,string>>({});const [edit,setEdit]=useState<Product|null>(null);const [orderQuantities,setOrderQuantities]=useState<Record<number,Record<number,string>>>({})
 useEffect(()=>{if(inviteToken)window.history.replaceState(null,'',window.location.pathname+window.location.search)},[inviteToken])
 async function refresh(t=token){if(role!=='owner')return;try{setData(await api<Data>('/business/dashboard','GET',undefined,t))}catch(e){setErr(errorText(e))}}
 useEffect(()=>{if(!token||role!=='owner')return;let live=true;const run=()=>api<Data>('/business/dashboard','GET',undefined,token).then(d=>{if(live)setData(d)}).catch(e=>{if(live)setErr(errorText(e))});void run();const id=setInterval(run,4000);return()=>{live=false;clearInterval(id)}},[token,role]);
 async function act(path:string,method:string,payload?:unknown){setBusy(true);setErr('');setInfo('');try{await api(path,method,payload,token);await refresh();setInfo(t('saved'));return true}catch(e){setErr(errorText(e));return false}finally{setBusy(false)}}
 async function login(e:FormEvent<HTMLFormElement>){e.preventDefault();const f=new FormData(e.currentTarget);setBusy(true);setErr('');try{const d=await api<{token:string;user:{role:string}}>('/login/business','POST',{email:f.get('email'),password:f.get('password')});setRole(d.user.role);setTab(d.user.role==='accountant'?'financialJournal':'Commandes');setToken(d.token)}catch(e){setErr(errorText(e))}finally{setBusy(false)}}
 async function logout(){try{await api('/logout','POST',undefined,token)}catch{/* local token is discarded */}setToken('');setRole('owner');setData(null);setPins({});setErr('');setInfo('');setEdit(null)}
 async function open(id:number){setBusy(true);setErr('');try{const d=await api<{pin:string}>('/business/tables/'+id+'/open','POST',undefined,token);setPins(p=>({...p,[id]:d.pin}));await refresh()}catch(e){setErr(errorText(e))}finally{setBusy(false)}}
 async function saveOrderItems(order:Order){const items=order.items.map(item=>({item_id:item.id,quantity:Number(orderQuantities[order.id]?.[item.id]??item.quantity)}));if(await act(`/business/operations/orders/${order.id}/items`,'PATCH',{items}))setOrderQuantities(current=>{const next={...current};delete next[order.id];return next})}
 function simple(path:string){return async(e:FormEvent<HTMLFormElement>)=>{e.preventDefault();const form=e.currentTarget;const f=new FormData(form);if(await act(path,'POST',{name:f.get('name')}))form.reset()}}
 async function saveProduct(e:FormEvent<HTMLFormElement>){e.preventDefault();const form=e.currentTarget;const f=new FormData(form);const payload={name:f.get('name'),description:f.get('description')||null,category_id:Number(f.get('category_id')),price_millimes:Math.round(Number(f.get('price'))*1000),available:f.get('available')==='on',station:f.get('station')};if(await act('/business/products'+(edit?'/'+edit.id:''),edit?'PATCH':'POST',payload)){setEdit(null);form.reset()}}
 if(edition===null)return <main className="shell"><p role="status">{t('loading')}</p></main>
 if(!lite&&inviteToken)return <main className="shell"><header className="top"><span className="eyebrow">{t('business')}</span><LanguagePicker/></header><ManagerInvitationAccept token={inviteToken} onDone={()=>{setInviteToken('');window.history.replaceState(null,'',window.location.pathname+window.location.search)}}/></main>
 if(!token)return <main className="shell"><section className="panel login"><div className="row"><div className="eyebrow">{t('business')}</div><LanguagePicker/></div><h1>{lite?'RestoFlow Lite':t('ownerSpace')}</h1><p>{t('restaurantManage')}</p>{err&&<div className="error">{err}</div>}<form className="stack" onSubmit={login}><label htmlFor="business-login-email">{t('email')}</label><input id="business-login-email" name="email" type="email" required autoComplete="username"/><label htmlFor="business-login-password">{t('password')}</label><input id="business-login-password" name="password" type="password" required autoComplete="current-password"/><button disabled={busy}>{t('signIn')}</button></form></section></main>
 if(role==='manager')return <main className="shell"><header className="top"><div><div className="eyebrow">{t('financial')}</div><h1>{t('managerJournal')}</h1><p>{t('managerConnected')}</p></div><div className="row"><LanguagePicker/><button className="secondary" onClick={()=>setTab(tab==='Synchronisation'?'Commandes':'Synchronisation')}>{t(tab==='Synchronisation'?'managerJournal':'syncStatus')}</button><button className="secondary" onClick={logout}>{t('logout')}</button></div></header>{tab==='Synchronisation'?<SyncStatusView token={token} role={role}/>:<><CashLedgerView token={token} role={role}/><FinancialAuditView token={token}/></>}</main>
 if(role==='accountant')return <main className="shell"><header className="top"><div><div className="eyebrow">{t('financial')}</div><h1>{t('accountantReadOnly')}</h1><p>{t('accountantReadOnlyHelp')}</p></div><div className="row"><LanguagePicker/><button className="secondary" onClick={()=>setTab(tab==='financialJournal'?'closing':'financialJournal')}>{t(tab==='financialJournal'?'closing':'financialJournal')}</button><button className="secondary" onClick={logout}>{t('logout')}</button></div></header>{tab==='closing'?<ClosingView token={token} readOnly/>:<FinancialAuditView token={token}/>}</main>
 if(role!=='owner')return <main className="shell"><header className="top"><LanguagePicker/><button className="secondary" onClick={logout}>{t('logout')}</button></header><Operations token={token} role={role} onLogout={logout} lite={lite}/></main>
 const header=<header className="top"><div><div className="eyebrow">{t('business')}</div><h1>{data?.restaurant.name??t('ownerSpace')}</h1><p>{t('restaurantManagement')}</p></div><div className="row"><LanguagePicker/><button className="secondary" onClick={logout}>{t('logout')}</button></div></header>
 const feedback=<>{err&&<div className="error" role="alert">{err}</div>}{info&&<div className="success">{info}</div>}</>
 if(!data)return <main className="shell">{header}{feedback}<p>{t('loading')}</p></main>

 const menuSection=<div className="split">
  <div>
   <section className="panel">
    <h2>{t('categories')}</h2>
    <form className="row" onSubmit={simple('/business/categories')}>
     <input aria-label={t('newCategory')} name="name" placeholder={t('newCategory')} required maxLength={100}/>
     <button disabled={busy}>{t('add')}</button>
    </form>
    <p>{data.categories.map(c=>c.name).join(' · ')}</p>
   </section>
   <section className="panel">
    <div className="row"><h2>{edit?t('editProduct'):t('newProduct')}</h2>{edit&&<button className="secondary" onClick={()=>setEdit(null)}>{t('cancelEdit')}</button>}</div>
    <form key={edit?.id??'new'} className="stack" onSubmit={saveProduct}>
     <label htmlFor="business-product-name">{t('name')}</label><input id="business-product-name" name="name" required defaultValue={edit?.name}/>
     <label htmlFor="business-product-category">{t('category')}</label><select id="business-product-category" name="category_id" required defaultValue={edit?.category_id??''}><option value="" disabled>{t('choose')}</option>{data.categories.map(c=><option key={c.id} value={c.id}>{c.name}</option>)}</select>
     <label htmlFor="business-product-price">{t('priceDt')}</label><input id="business-product-price" name="price" type="number" min="0" max="10000" step="0.001" required defaultValue={edit?edit.price_millimes/1000:''}/>
     <label htmlFor="business-product-station">{t('prepStation')}</label><select id="business-product-station" name="station" defaultValue={edit?.station??'kitchen'}><option value="kitchen">{t('kitchen')}</option><option value="bar">{t('bar')}</option></select>
     <label htmlFor="business-product-description">{t('description')}</label><textarea id="business-product-description" name="description" defaultValue={edit?.description??''}/>
     <label className="row">{t('available')}<input style={{width:'auto'}} type="checkbox" name="available" defaultChecked={edit?Boolean(edit.available):true}/></label>
     <button disabled={busy||!data.categories.length}>{t('save')}</button>
    </form>
   </section>
  </div>
  <section className="panel">
   <h2>{t('productsOptions')}</h2>
   {data.products.map(p=><article className="panel stack" key={p.id}>
    <div className="row"><div><strong>{p.name}</strong><p>{money(p.price_millimes,locale)} · {p.available?t('available'):t('hidden')} · {t(p.station==='bar'?'bar':'kitchen')}</p></div><button className="secondary" onClick={()=>setEdit(p)}>{t('editProduct')}</button></div>
    <ProductOptions lite={lite} productId={p.id} options={p.options??[]} groups={p.option_groups??[]} token={token} onChange={()=>void refresh()}/>
    <FoodDeclarationsEditor lite={lite} endpoint={`/business/products/${p.id}/food-info`} token={token}
     foodInformation={p.food_information} allergens={p.allergen_declarations} onSaved={()=>void refresh()}/>
   </article>)}
  </section>
 </div>
 const tablesSection=<>
  {!lite&&<TableSessionActions tables={data.tables} token={token} enabled={data.table_session_mutations_enabled} onComplete={refresh}/>}
  {!lite&&<FloorLayout enabled={data.floor_plan_enabled} zonePricingEnabled={data.zone_pricing_enabled} tables={data.tables} zones={data.zones} branches={data.branches} products={data.products} onAction={act}/>}
  <section className="panel">
   <h2>{t('createTable')}</h2>
   <form className="row" onSubmit={e=>{e.preventDefault();const form=e.currentTarget;const f=new FormData(form);void act('/business/tables','POST',{name:f.get('name'),branch_id:f.get('branch_id')?Number(f.get('branch_id')):null}).then(ok=>{if(ok)form.reset()})}}>
    <label htmlFor="business-new-table-name">{t('name')}</label><input id="business-new-table-name" required name="name" placeholder={t('tablePlaceholder')} maxLength={60}/>
    {!lite&&<><label htmlFor="business-new-table-branch">{t('branch')}</label><select id="business-new-table-branch" name="branch_id"><option value="">{t('tableGlobal')}</option>{data.branches.map(b=><option key={b.id} value={b.id}>{b.name}</option>)}</select></>}
    <button disabled={busy}>{t('add')}</button>
   </form>
  </section>
  <div className="grid">{data.tables.map(table=>{const link=menuUrl(clientAppUrl,table.qr_token).href;return <article key={table.id} className="panel stack">
   <div className="row"><h3>{table.name}</h3><span className="pill">{table.visit_id?t('sessionOpen'):t('sessionClosed')}</span></div>
   {!lite&&<label>{t('branch')}<select value={table.branch_id??''} disabled={busy||Boolean(table.visit_id)} onChange={e=>void act(`/business/tables/${table.id}/branch`,'PATCH',{branch_id:e.target.value?Number(e.target.value):null})}><option value="">{t('tableGlobal')}</option>{data.branches.map(b=><option key={b.id} value={b.id}>{b.name}</option>)}</select></label>}
   {pins[table.id]&&table.visit_id&&<div className="success">{t('pinShare')} <strong>{pins[table.id]}</strong></div>}
   <div className="row"><a className="action secondary" href={link} target="_blank" rel="noreferrer">{t('openMenu')}</a><a className="action secondary" href={'/qr.html?t='+encodeURIComponent(table.qr_token)} target="_blank" rel="noreferrer">{t('qrCode')}</a></div>
   {table.visit_id?<button disabled={busy} onClick={async()=>{if(await act('/business/tables/'+table.id+'/close','POST'))setPins(p=>({...p,[table.id]:''}))}}>{t('closeTableSession')}</button>:<button disabled={busy} onClick={()=>open(table.id)}>{t('openTableSession')}</button>}
   <small>{t('pinShownOnce')}</small>
  </article>})}</div>
 </>
 const settingsSection=<section className="panel"><h2>{t('customization')}</h2><form className="stack" onSubmit={e=>{e.preventDefault();const f=new FormData(e.currentTarget);void act('/business/settings','PATCH',{name:f.get('name'),color:f.get('color'),auto_accept:f.get('auto')==='on'})}}>
  <label htmlFor="business-restaurant-name">{t('restaurantName')}</label><input id="business-restaurant-name" name="name" required defaultValue={data.restaurant.name}/>
  <label htmlFor="business-restaurant-color">{t('primaryColor')}</label><input id="business-restaurant-color" type="color" name="color" defaultValue={data.restaurant.color}/>
  <label className="row">{t('autoAccept')}<input style={{width:'auto'}} type="checkbox" name="auto" defaultChecked={Boolean(data.restaurant.auto_accept)}/></label>
  <button disabled={busy}>{t('saveSettings')}</button>
 </form></section>

 function renderLiteSection(section:LiteSection,active:boolean){
  let content
  switch(section){
   case 'dashboard': content=<DailySummary token={token} active={active}/>; break
   case 'orders': content=<Operations token={token} role={role} mode="service" lite active={active}/>; break
   case 'tables': content=tablesSection; break
   case 'takeaway': content=<TakeawayView token={token} role={role} lite active={active}/>; break
   case 'menu': content=menuSection; break
   case 'cash': content=<>
    <Operations token={token} role={role} mode="cashier" lite active={active}/>
    <ClosingView token={token} active={active}/><FinancialAuditView token={token} active={active}/>
   </>; break
   case 'printing': content=<PrinterSettings token={token} lite active={active}/>; break
   case 'settings': content=<>{settingsSection}<Operations token={token} role={role} mode="employees" lite active={active}/></>; break
  }
  return <>{active&&feedback}{content}</>
 }

 if(lite)return <main className="shell">{header}<LiteWorkspaceNavigation renderSection={renderLiteSection}/></main>
 return <main className="shell">{header}{feedback}<div className="grid"><div className="panel"><small>{t('recentOrders')}</small><div className="metric">{data.orders.length}</div></div><div className="panel"><small>{t('toProcess')}</small><div className="metric">{data.orders.filter(o=>o.status==='pending').length}</div></div><div className="panel"><small>{t('tablesCreated')}</small><div className="metric">{data.tables.length}</div></div></div><nav className="tabs">{([['Commandes','orders'],['À emporter','takeaway'],['Réservations','reservations'],['Service & Cuisine','serviceKitchen'],['Caisse','cash'],['Finances','finances'],['Clôture','closing'],['Équipe','team'],['Journal financier','financialJournal'],['Synchronisation','syncStatus'],['Avis clients','customerFeedback'],['Abonnement','subscriptionNotices'],['Menu','menu'],['Tables & QR','tablesQr'],['Catalogue & succursales','catalogBranches'],['Impression','printing'],['Paramètres','settings']]).map(([id,key])=><button key={id} className={tab===id?'active':''} onClick={()=>setTab(id)}>{t(key)}</button>)}</nav>
 {tab==='À emporter'&&<TakeawayView token={token} role={role}/>}
 {tab==='Réservations'&&<ReservationsView token={token} tables={data.tables}/>}
 {tab==='Commandes'&&<><div className="row"><h2>{t('liveOrders')}</h2><small>{t('autoRefresh')}</small></div><div className="grid">{data.orders.map(o=><article className="panel stack" key={o.id}><div className="row"><h3>{o.table_name} · #{o.id}</h3><span className="pill">{orderStatus(o.status)}</span></div>{o.items.map((i)=><div key={i.id} className="row line"><span>{i.quantity} × {i.name} · {i.station==='bar'?t('bar'):t('kitchen')}{i.selected_options?.length>0&&<small className="block"> · {i.selected_options.map(x=>`${x.group_name?`${x.group_name}: `:''}${x.name}`).join(', ')}</small>}</span><small>{money(i.quantity*i.unit_millimes,locale)}</small>{['accepted','preparing'].includes(o.status)&&i.station&&<input aria-label={`${t('saveQuantities')}: ${i.name}`} type="number" min="0" max="99" value={orderQuantities[o.id]?.[i.id]??String(i.quantity)} onChange={e=>setOrderQuantities(current=>({...current,[o.id]:{...current[o.id],[i.id]:e.target.value}}))}/>}</div>)}<strong>{money(o.total_millimes,locale)}</strong>{['accepted','preparing'].includes(o.status)&&<button disabled={busy} onClick={()=>void saveOrderItems(o)}>{t('saveQuantities')}</button>}<div className="row">{(next[o.status]??[]).map(s=><button key={s} disabled={busy} className={s==='rejected'?'danger':''} onClick={()=>act('/business/orders/'+o.id,'PATCH',{status:s})}>{orderStatus(s)}</button>)}</div></article>)}</div>{!data.orders.length&&<div className="panel">{t('noOrders')}</div>}</>}
 {tab==='Service & Cuisine'&&<Operations token={token} role={role} mode="service"/>}
 {tab==='Caisse'&&<>
  <Operations token={token} role={role} mode="cashier"/>
 </>}
 {tab==='Finances'&&<CashLedgerView token={token} role={role}/>}
 {tab==='Clôture'&&<ClosingView token={token}/>}
 {tab==='Équipe'&&<Operations token={token} role={role} mode="employees"/>}
 {tab==='Journal financier'&&<FinancialAuditView token={token}/>}
 {tab==='Synchronisation'&&['owner','manager'].includes(role)&&<SyncStatusView token={token} role={role}/>}
 {tab==='Abonnement'&&<SubscriptionNoticesView token={token}/>}
  {tab==='Avis clients'&&<CustomerFeedbackView token={token}/>}
 {tab==='Catalogue & succursales'&&<BranchProductCatalog token={token} branches={data.branches}/>}
 {tab==='Impression'&&<PrinterSettings token={token}/>}
 {tab==='Menu'&&menuSection}
 {tab==='Tables & QR'&&tablesSection}
 {tab==='Paramètres'&&settingsSection}
 </main>
}

export default function App(){return <BusinessLocaleProvider><Suspense fallback={null}><AppContent/></Suspense></BusinessLocaleProvider>}
