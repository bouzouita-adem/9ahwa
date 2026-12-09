import {useEffect, useState} from 'react'
import type {FormEvent} from 'react'
import {api,errorText} from './api'

type Item={id:number;slug:string;name:string;description:string|null;station:'kitchen'|'bar';active:boolean|number}

function ItemEditor({item,token,onSaved}:{item:Item;token:string;onSaved:()=>void}){
 const [error,setError]=useState('');const [busy,setBusy]=useState(false)
 async function save(event:FormEvent<HTMLFormElement>){event.preventDefault();const form=event.currentTarget;const data=new FormData(form);setBusy(true);setError('')
  try{await api(`/admin/saas/catalog/${item.id}`,'PATCH',{slug:data.get('slug'),name:data.get('name'),description:data.get('description')||null,
   station:data.get('station'),active:data.get('active')==='on'},token);onSaved()}
  catch(e){setError(errorText(e))}finally{setBusy(false)}
 }
 return <form className="panel stack" onSubmit={save}><div className="row"><h3>{item.name}</h3><small>{item.slug}</small></div>
  <div className="two"><label>Nom<input name="name" required maxLength={100} defaultValue={item.name}/></label><label>Identifiant<input name="slug" required maxLength={80} pattern="[A-Za-z0-9_-]+" defaultValue={item.slug}/></label></div>
  <label>Description<input name="description" maxLength={2000} defaultValue={item.description??''}/></label>
  <label>Poste de préparation<select name="station" defaultValue={item.station}><option value="kitchen">Cuisine</option><option value="bar">Bar</option></select></label>
  <label className="row">Article importable<input type="checkbox" name="active" style={{width:'auto'}} defaultChecked={item.active===true||item.active===1}/></label>
  {error&&<div className="error" role="alert">{error}</div>}<button disabled={busy}>Enregistrer l’article central</button>
 </form>
}

export default function CentralCatalogAdmin({token}:{token:string}){
 const [items,setItems]=useState<Item[]>([]);const [error,setError]=useState('');const [busy,setBusy]=useState(false)
 async function refresh(){setError('');try{setItems(await api<Item[]>('/admin/saas/catalog','GET',undefined,token))}catch(e){setError(errorText(e))}}
 useEffect(()=>{let live=true;api<Item[]>('/admin/saas/catalog','GET',undefined,token).then(rows=>{if(live)setItems(rows)}).catch(e=>{if(live)setError(errorText(e))});return()=>{live=false}},[token])
 async function create(event:FormEvent<HTMLFormElement>){event.preventDefault();const form=event.currentTarget;const data=new FormData(form);setBusy(true);setError('')
  try{await api('/admin/saas/catalog','POST',{slug:data.get('slug'),name:data.get('name'),description:data.get('description')||null,
   station:data.get('station'),active:true},token);form.reset();await refresh()}
  catch(e){setError(errorText(e))}finally{setBusy(false)}
 }
 return <section className="stack"><header className="row"><div><h2>Catalogue central</h2><p>Fiches modèle sans tarif : chaque restaurant choisit sa catégorie et son prix à l’import.</p></div><button className="secondary" onClick={()=>void refresh()}>Actualiser</button></header>
  {error&&<div className="error" role="alert">{error}</div>}
  <form className="panel stack" onSubmit={create}><h3>Créer une fiche centrale</h3><div className="two"><label>Nom<input name="name" required maxLength={100}/></label><label>Identifiant<input name="slug" required maxLength={80} pattern="[A-Za-z0-9_-]+"/></label></div>
   <label>Description<input name="description" maxLength={2000}/></label><label>Poste de préparation<select name="station" defaultValue="kitchen"><option value="kitchen">Cuisine</option><option value="bar">Bar</option></select></label><button disabled={busy}>Créer la fiche</button>
  </form>
  {!items.length?<div className="panel">Aucune fiche centrale.</div>:items.map(item=><ItemEditor key={item.id} item={item} token={token} onSaved={()=>void refresh()}/>)}
 </section>
}
