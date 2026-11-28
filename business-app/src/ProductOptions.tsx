import {useState} from 'react'
import type {FormEvent} from 'react'
import {api,errorText,money} from './api'

type Option={id:number;name:string;price_delta_millimes:number;available:boolean|number}
type Props={productId:number;options:Option[];token:string;onChange:()=>void}

export default function ProductOptions({productId,options,token,onChange}:Props){
 const [error,setError]=useState('')
 const [busy,setBusy]=useState(false)
 async function add(e:FormEvent<HTMLFormElement>){
  e.preventDefault();const form=e.currentTarget;const data=new FormData(form)
  setBusy(true);setError('')
  try{await api(`/business/products/${productId}/options`,'POST',{name:data.get('name'),price_delta_millimes:Math.round(Number(data.get('price'))*1000)},token);form.reset();onChange()}
  catch(e){setError(errorText(e))}finally{setBusy(false)}
 }
 async function toggle(option:Option){
  setBusy(true);setError('')
  try{await api(`/business/product-options/${option.id}`,'PATCH',{available:!Boolean(option.available)},token);onChange()}
  catch(e){setError(errorText(e))}finally{setBusy(false)}
 }
 return <div className="stack">
  <small>Options de commande</small>
  {options.map(option=><div className="row" key={option.id}><span>{option.name} · {money(option.price_delta_millimes)}</span><button type="button" className="secondary" disabled={busy} onClick={()=>void toggle(option)}>{option.available?'Masquer':'Réactiver'}</button></div>)}
  <form className="row" onSubmit={e=>void add(e)}><input name="name" aria-label="Nom de l’option" placeholder="Option (ex. supplément)" required maxLength={100}/><input name="price" aria-label="Prix de l’option en DT" type="number" min="0" max="10000" step="0.001" placeholder="DT" required/><button disabled={busy}>Ajouter</button></form>
  {error&&<p className="error" role="alert">{error}</p>}
 </div>
}
