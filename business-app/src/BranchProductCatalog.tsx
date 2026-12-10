import {useEffect, useState} from 'react'
import type {FormEvent} from 'react'
import {api, errorText, money} from './api'
import {useBusinessLocale} from './locale-context'

type Branch={id:number;name:string}
type Category={id:number;name:string}
type CatalogItem={id:number;slug:string;name:string;description:string|null;station:'kitchen'|'bar'}
type Product={id:number;central_catalog_item_id:number|null;name:string;description:string|null;price_millimes:number;available:boolean|number;station:'kitchen'|'bar';category_name:string;name_override:string|null;description_override:string|null;price_override_millimes:number|null;available_override:boolean|number|null}
type CatalogSnapshot={items:CatalogItem[];categories:Category[]}

function BranchOverrideEditor({branchId,product,token,onSaved}:{branchId:number;product:Product;token:string;onSaved:()=>void}){
 const {locale,t}=useBusinessLocale()
 const [busy,setBusy]=useState(false);const [error,setError]=useState('');const [notice,setNotice]=useState('')
 async function save(event:FormEvent<HTMLFormElement>){
  event.preventDefault();const form=new FormData(event.currentTarget);const rawPrice=String(form.get('price')??'')
  const availability=String(form.get('available')??'')
  const payload={name_override:String(form.get('name')??'').trim()||null,
   description_override:String(form.get('description')??'').trim()||null,
   price_override_millimes:rawPrice===''?null:Math.round(Number(rawPrice)*1000),
   available_override:availability===''?null:availability==='yes'}
  setBusy(true);setError('');setNotice('')
  try{await api(`/business/branches/${branchId}/products/${product.id}/override`,'PUT',payload,token);setNotice(t('branch_saved'));onSaved()}
  catch(e){setError(errorText(e))}finally{setBusy(false)}
 }
 return <form className="panel stack" onSubmit={save}>
  <div className="row"><strong>{product.name}</strong><small>{product.category_name} · {t('branch_catalog_source')}</small></div>
  <p>{t('branch_common')} : {money(product.price_millimes,locale)} · {product.available?t('branch_available'):t('branch_hidden')} · {t(product.station==='bar'?'role_bar':'role_kitchen')}</p>
  <div className="two"><label>{t('branch_name')}<input name="name" maxLength={100} defaultValue={product.name_override??''} placeholder={t('branch_inherit_name')}/></label>
   <label>{t('branch_price')}<input name="price" type="number" min="0" max="10000" step="0.001" defaultValue={product.price_override_millimes===null?'':product.price_override_millimes/1000} placeholder={t('branch_inherit_price')}/></label></div>
  <label>{t('branch_description')}<textarea name="description" maxLength={1000} defaultValue={product.description_override??''} placeholder={t('branch_inherit_description')}/></label>
  <label>{t('branch_availability')}<select name="available" defaultValue={product.available_override===null?'':product.available_override?'yes':'no'}><option value="">{t('branch_inherit_menu')}</option><option value="yes">{t('branch_available')}</option><option value="no">{t('branch_hidden_option')}</option></select></label>
  <div className="row"><button disabled={busy}>{t('branch_save')}</button><button className="secondary" disabled={busy} type="button" onClick={async(event)=>{
   setBusy(true);setError('');setNotice('')
   const form=event.currentTarget.form
   try{await api(`/business/branches/${branchId}/products/${product.id}/override`,'PUT',{name_override:null,description_override:null,price_override_millimes:null,available_override:null},token);form?.reset();setNotice(t('branch_common_menu'));onSaved()}
   catch(e){setError(errorText(e))}finally{setBusy(false)}
  }}>{t('branch_clear')}</button></div>
  {error&&<div className="error" role="alert">{error}</div>}{notice&&<div className="success" role="status">{notice}</div>}
 </form>
}

export default function BranchProductCatalog({token,branches}:{token:string;branches:Branch[]}){
 const {t}=useBusinessLocale()
 const [snapshot,setSnapshot]=useState<CatalogSnapshot|null>(null);const [products,setProducts]=useState<Product[]>([])
 const [branchId,setBranchId]=useState('');const [error,setError]=useState('');const [busy,setBusy]=useState(false)
 async function loadCatalog(){setError('');try{setSnapshot(await api<CatalogSnapshot>('/business/catalog','GET',undefined,token))}catch(e){setError(errorText(e))}}
 async function loadBranch(id=branchId){if(!id){setProducts([]);return}setError('');try{const result=await api<{products:Product[]}>(`/business/branches/${id}/products`,'GET',undefined,token);setProducts(result.products)}catch(e){setError(errorText(e))}}
 useEffect(()=>{let live=true;api<CatalogSnapshot>('/business/catalog','GET',undefined,token).then(data=>{if(live)setSnapshot(data)}).catch(e=>{if(live)setError(errorText(e))});return()=>{live=false}},[token])
 useEffect(()=>{let live=true;const timer=window.setTimeout(()=>{if(!branchId){setProducts([]);return}void api<{products:Product[]}>(`/business/branches/${branchId}/products`,'GET',undefined,token).then(data=>{if(live)setProducts(data.products)}).catch(e=>{if(live)setError(errorText(e))})},0);return()=>{live=false;window.clearTimeout(timer)}},[branchId,token])
 async function importItem(event:FormEvent<HTMLFormElement>,item:CatalogItem){
  event.preventDefault();const form=event.currentTarget;const values=new FormData(form);setBusy(true);setError('')
  try{await api('/business/catalog/import','POST',{central_catalog_item_id:item.id,category_id:Number(values.get('category_id')),
   name:item.name,description:item.description,price_millimes:Math.round(Number(values.get('price'))*1000),available:true},token);await loadCatalog();if(branchId)await loadBranch(branchId)}
  catch(e){setError(errorText(e))}finally{setBusy(false)}
 }
 return <section className="stack">
  <header className="row"><div><h2>{t('branch_catalog_title')}</h2><p>{t('branch_catalog_intro')}</p></div><button className="secondary" onClick={()=>{void loadCatalog();if(branchId)void loadBranch()}}>{t('branch_refresh')}</button></header>
  {error&&<div className="error" role="alert">{error}</div>}
  {snapshot&&<section className="panel stack"><h3>{t('branch_catalog_available')}</h3>
   {!snapshot.categories.length&&<p>{t('branch_add_category_first')}</p>}
   {!snapshot.items.length?<p>{t('branch_no_new_items')}</p>:snapshot.items.map(item=><form className="panel stack" key={item.id} onSubmit={event=>void importItem(event,item)}>
    <div className="row"><strong>{item.name}</strong><small>{item.slug} · {t(item.station==='bar'?'role_bar':'role_kitchen')}</small></div>{item.description&&<p>{item.description}</p>}
    <div className="two"><label>{t('branch_local_category')}<select name="category_id" required defaultValue=""><option value="" disabled>{t('branch_choose')}</option>{snapshot.categories.map(category=><option key={category.id} value={category.id}>{category.name}</option>)}</select></label>
     <label>{t('branch_local_price')}<input name="price" type="number" min="0" max="10000" step="0.001" required/></label></div>
    <div><button disabled={busy||!snapshot.categories.length}>{t('branch_import')}</button></div>
   </form>)}
  </section>}
  <section className="panel stack"><h3>{t('branch_customization')}</h3>
   <label>{t('branch_select')}<select value={branchId} onChange={event=>setBranchId(event.target.value)}><option value="">{t('branch_choose_branch')}</option>{branches.map(branch=><option key={branch.id} value={branch.id}>{branch.name}</option>)}</select></label>
   {branches.length===0?<p>{t('branch_create_first')}</p>:!branchId?<p>{t('branch_choose_products')}</p>:products.length===0?<p>{t('branch_no_products')}</p>:products.map(product=><BranchOverrideEditor key={`${branchId}:${product.id}`} branchId={Number(branchId)} product={product} token={token} onSaved={()=>void loadBranch(branchId)}/>)}
  </section>
 </section>
}
