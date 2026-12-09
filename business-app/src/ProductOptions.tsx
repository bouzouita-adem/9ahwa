import {useState} from 'react'
import type {FormEvent} from 'react'
import {api,errorText,money} from './api'

type Option={id:number;name:string;price_delta_millimes:number;available:boolean|number;group_id:number|null}
type Group={id:number;name:string;selection_mode:'single'|'multiple';min_selections:number;max_selections:number|null;options:Option[]}
type Props={productId:number;options:Option[];groups:Group[];token:string;onChange:()=>void}

export default function ProductOptions({productId,options,groups,token,onChange}:Props){
 const [error,setError]=useState('')
 const [busy,setBusy]=useState(false)
 async function add(e:FormEvent<HTMLFormElement>,groupId:number|null){
  e.preventDefault();const form=e.currentTarget;const data=new FormData(form)
  setBusy(true);setError('')
  try{await api(`/business/products/${productId}/options`,'POST',{name:data.get('name'),price_delta_millimes:Math.round(Number(data.get('price'))*1000),group_id:groupId});form.reset();onChange()}
  catch(e){setError(errorText(e))}finally{setBusy(false)}
 }
 async function createGroup(e:FormEvent<HTMLFormElement>){
  e.preventDefault();const form=e.currentTarget;const data=new FormData(form)
  setBusy(true);setError('')
  try{await api(`/business/products/${productId}/option-groups`,'POST',{
   name:data.get('name'),selection_mode:data.get('selection_mode'),min_selections:Number(data.get('min_selections')),
   max_selections:String(data.get('max_selections')??'')===''?null:Number(data.get('max_selections')),
  },token);form.reset();onChange()}
  catch(e){setError(errorText(e))}finally{setBusy(false)}
 }
 async function saveGroup(e:FormEvent<HTMLFormElement>,group:Group){
  e.preventDefault();const form=e.currentTarget;const data=new FormData(form)
  setBusy(true);setError('')
  try{await api(`/business/option-groups/${group.id}`,'PATCH',{
   name:data.get('name'),selection_mode:data.get('selection_mode'),min_selections:Number(data.get('min_selections')),
   max_selections:String(data.get('max_selections')??'')===''?null:Number(data.get('max_selections')),
  },token);onChange()}
  catch(e){setError(errorText(e))}finally{setBusy(false)}
 }
 async function toggle(option:Option){
  setBusy(true);setError('')
  try{await api(`/business/product-options/${option.id}`,'PATCH',{available:!Boolean(option.available)},token);onChange()}
  catch(e){setError(errorText(e))}finally{setBusy(false)}
 }
 function optionRows(items:Option[]){return items.map(option=><div className="row" key={option.id}>
  <span>{option.name} · {money(option.price_delta_millimes)}{!option.available&&<small> · Masquée</small>}</span>
  <button type="button" className="secondary" disabled={busy} onClick={()=>void toggle(option)}>{option.available?'Masquer':'Réactiver'}</button>
 </div>)}
 function optionForm(groupId:number|null){return <form className="row" onSubmit={e=>void add(e,groupId)}>
  <input name="name" aria-label="Nom de l’option" placeholder="Option (ex. supplément)" required maxLength={100}/>
  <input name="price" aria-label="Prix de l’option en DT" type="number" min="0" max="10000" step="0.001" placeholder="DT" required/>
  <button disabled={busy}>Ajouter l’option</button>
 </form>}
 return <div className="stack">
  <small>Options de commande</small>
  {options.filter(option=>option.group_id===null).length>0&&<section className="stack"><strong>Suppléments libres (toujours facultatifs)</strong>{optionRows(options.filter(option=>option.group_id===null))}{optionForm(null)}</section>}
  {groups.map(group=><section className="panel stack" key={group.id}>
   <div><strong>{group.name}</strong><p>{group.selection_mode==='single'?'Choix unique':'Choix multiples'} · minimum {group.min_selections} · maximum {group.max_selections??'sans limite'}</p></div>
   <form className="stack" onSubmit={e=>void saveGroup(e,group)}>
    <label>Nom<input name="name" defaultValue={group.name} required maxLength={100}/></label>
    <label>Mode<select name="selection_mode" defaultValue={group.selection_mode} onChange={e=>{
     const max=e.currentTarget.form?.elements.namedItem('max_selections') as HTMLInputElement|null
     if(e.currentTarget.value==='single'&&max)max.value='1'
    }}><option value="single">Choix unique</option><option value="multiple">Choix multiples</option></select></label>
    <div className="row"><label>Minimum<input name="min_selections" type="number" min="0" max="20" defaultValue={group.min_selections} required/></label>
     <label>Maximum<input name="max_selections" type="number" min="1" max="20" defaultValue={group.max_selections??''} placeholder="Sans limite"/></label>
     <button disabled={busy}>Enregistrer le groupe</button>
    </div>
   </form>
   {optionRows(group.options)}{optionForm(group.id)}
  </section>)}
  <form className="panel stack" onSubmit={e=>void createGroup(e)}>
   <strong>Créer un groupe de choix</strong><small>Ajoutez ses options, puis définissez le minimum et le maximum.</small>
   <label>Nom du groupe<input name="name" placeholder="Taille" required maxLength={100}/></label>
   <div className="row"><label>Mode<select name="selection_mode"><option value="multiple">Choix multiples</option><option value="single">Choix unique</option></select></label>
    <label>Minimum<input name="min_selections" type="number" min="0" max="20" defaultValue="0" required/></label>
    <label>Maximum<input name="max_selections" type="number" min="1" max="20" placeholder="Sans limite"/></label>
    <button disabled={busy}>Créer le groupe</button>
   </div>
  </form>
  {error&&<p className="error" role="alert">{error}</p>}
 </div>
}
