import {useEffect, useState} from 'react'
import type {FormEvent} from 'react'
import {api, errorText, money} from './api'

type Branch={id:number;name:string}
type Category={id:number;name:string}
type CatalogItem={id:number;slug:string;name:string;description:string|null;station:'kitchen'|'bar'}
type Product={id:number;central_catalog_item_id:number|null;name:string;description:string|null;price_millimes:number;available:boolean|number;station:'kitchen'|'bar';category_name:string;name_override:string|null;description_override:string|null;price_override_millimes:number|null;available_override:boolean|number|null}
type CatalogSnapshot={items:CatalogItem[];categories:Category[]}

function BranchOverrideEditor({branchId,product,token,onSaved}:{branchId:number;product:Product;token:string;onSaved:()=>void}){
 const [busy,setBusy]=useState(false);const [error,setError]=useState('');const [notice,setNotice]=useState('')
 async function save(event:FormEvent<HTMLFormElement>){
  event.preventDefault();const form=new FormData(event.currentTarget);const rawPrice=String(form.get('price')??'')
  const availability=String(form.get('available')??'')
  const payload={name_override:String(form.get('name')??'').trim()||null,
   description_override:String(form.get('description')??'').trim()||null,
   price_override_millimes:rawPrice===''?null:Math.round(Number(rawPrice)*1000),
   available_override:availability===''?null:availability==='yes'}
  setBusy(true);setError('');setNotice('')
  try{await api(`/business/branches/${branchId}/products/${product.id}/override`,'PUT',payload,token);setNotice('Personnalisation enregistrée.');onSaved()}
  catch(e){setError(errorText(e))}finally{setBusy(false)}
 }
 return <form className="panel stack" onSubmit={save}>
  <div className="row"><strong>{product.name}</strong><small>{product.category_name} · carte centrale ou locale</small></div>
  <p>Valeur commune : {money(product.price_millimes)} · {product.available?'Disponible':'Masqué'} · {product.station==='bar'?'Bar':'Cuisine'}</p>
  <div className="two"><label>Nom pour cette succursale<input name="name" maxLength={100} defaultValue={product.name_override??''} placeholder="Hériter du nom commun"/></label>
   <label>Prix en DT<input name="price" type="number" min="0" max="10000" step="0.001" defaultValue={product.price_override_millimes===null?'':product.price_override_millimes/1000} placeholder="Hériter du prix commun"/></label></div>
  <label>Description pour cette succursale<textarea name="description" maxLength={1000} defaultValue={product.description_override??''} placeholder="Hériter de la description commune"/></label>
  <label>Disponibilité<select name="available" defaultValue={product.available_override===null?'':product.available_override?'yes':'no'}><option value="">Hériter de la carte commune</option><option value="yes">Disponible</option><option value="no">Masqué dans cette succursale</option></select></label>
  <div className="row"><button disabled={busy}>Enregistrer</button><button className="secondary" disabled={busy} type="button" onClick={async(event)=>{
   setBusy(true);setError('');setNotice('')
   const form=event.currentTarget.form
   try{await api(`/business/branches/${branchId}/products/${product.id}/override`,'PUT',{name_override:null,description_override:null,price_override_millimes:null,available_override:null},token);form?.reset();setNotice('La carte commune sera utilisée.');onSaved()}
   catch(e){setError(errorText(e))}finally{setBusy(false)}
  }}>Effacer les personnalisations</button></div>
  {error&&<div className="error" role="alert">{error}</div>}{notice&&<div className="success" role="status">{notice}</div>}
 </form>
}

export default function BranchProductCatalog({token,branches}:{token:string;branches:Branch[]}){
 const [snapshot,setSnapshot]=useState<CatalogSnapshot|null>(null);const [products,setProducts]=useState<Product[]>([])
 const [branchId,setBranchId]=useState('');const [error,setError]=useState('');const [busy,setBusy]=useState(false)
 async function loadCatalog(){setError('');try{setSnapshot(await api<CatalogSnapshot>('/business/catalog','GET',undefined,token))}catch(e){setError(errorText(e))}}
 async function loadBranch(id=branchId){if(!id){setProducts([]);return}setError('');try{const result=await api<{products:Product[]}>(`/business/branches/${id}/products`,'GET',undefined,token);setProducts(result.products)}catch(e){setError(errorText(e))}}
 useEffect(()=>{let live=true;api<CatalogSnapshot>('/business/catalog','GET',undefined,token).then(data=>{if(live)setSnapshot(data)}).catch(e=>{if(live)setError(errorText(e))});return()=>{live=false}},[token])
 useEffect(()=>{if(!branchId){setProducts([]);return}let live=true;api<{products:Product[]}>(`/business/branches/${branchId}/products`,'GET',undefined,token).then(data=>{if(live)setProducts(data.products)}).catch(e=>{if(live)setError(errorText(e))});return()=>{live=false}},[branchId,token])
 async function importItem(event:FormEvent<HTMLFormElement>,item:CatalogItem){
  event.preventDefault();const form=event.currentTarget;const values=new FormData(form);setBusy(true);setError('')
  try{await api('/business/catalog/import','POST',{central_catalog_item_id:item.id,category_id:Number(values.get('category_id')),
   name:item.name,description:item.description,price_millimes:Math.round(Number(values.get('price'))*1000),available:true},token);await loadCatalog();if(branchId)await loadBranch(branchId)}
  catch(e){setError(errorText(e))}finally{setBusy(false)}
 }
 return <section className="stack">
  <header className="row"><div><h2>Catalogue central et carte par succursale</h2><p>Importer une fiche centrale copie ses informations; chaque restaurant fixe son prix. Les personnalisations de succursale ne modifient pas les autres cartes.</p></div><button className="secondary" onClick={()=>{void loadCatalog();if(branchId)void loadBranch()}}>Actualiser</button></header>
  {error&&<div className="error" role="alert">{error}</div>}
  {snapshot&&<section className="panel stack"><h3>Articles disponibles dans le catalogue central</h3>
   {!snapshot.categories.length&&<p>Ajoutez une catégorie locale avant d’importer un article.</p>}
   {!snapshot.items.length?<p>Aucun nouvel article à importer.</p>:snapshot.items.map(item=><form className="panel stack" key={item.id} onSubmit={event=>void importItem(event,item)}>
    <div className="row"><strong>{item.name}</strong><small>{item.slug} · {item.station==='bar'?'Bar':'Cuisine'}</small></div>{item.description&&<p>{item.description}</p>}
    <div className="two"><label>Catégorie locale<select name="category_id" required defaultValue=""><option value="" disabled>Choisir</option>{snapshot.categories.map(category=><option key={category.id} value={category.id}>{category.name}</option>)}</select></label>
     <label>Prix local en DT<input name="price" type="number" min="0" max="10000" step="0.001" required/></label></div>
    <div><button disabled={busy||!snapshot.categories.length}>Importer dans ma carte</button></div>
   </form>)}
  </section>}
  <section className="panel stack"><h3>Personnalisation de la carte d’une succursale</h3>
   <label>Succursale<select value={branchId} onChange={event=>setBranchId(event.target.value)}><option value="">Choisir une succursale</option>{branches.map(branch=><option key={branch.id} value={branch.id}>{branch.name}</option>)}</select></label>
   {branches.length===0?<p>Créez une succursale avant de définir des variantes de carte. L’import du catalogue central reste disponible ci-dessus.</p>:!branchId?<p>Choisissez une succursale pour afficher ses produits.</p>:products.length===0?<p>Aucun produit dans cette carte.</p>:products.map(product=><BranchOverrideEditor key={`${branchId}:${product.id}`} branchId={Number(branchId)} product={product} token={token} onSaved={()=>void loadBranch(branchId)}/>)}
  </section>
 </section>
}
