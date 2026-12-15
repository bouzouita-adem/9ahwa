import {useState} from 'react'
import type {FormEvent} from 'react'
import {api,errorText,money} from './api'
import {useBusinessLocale} from './locale-context'
import FoodDeclarationsEditor from './FoodDeclarationsEditor'

type LocalizedDeclaration={fr:string|null;en:string|null;ar:string|null}|null
type Option={id:number;name:string;price_delta_millimes:number;available:boolean|number;group_id:number|null;food_information:LocalizedDeclaration;allergen_declarations:LocalizedDeclaration}
type Group={id:number;name:string;selection_mode:'single'|'multiple';min_selections:number;max_selections:number|null;options:Option[]}
type Props={productId:number;options:Option[];groups:Group[];token:string;lite?:boolean;onChange:()=>void}

export default function ProductOptions({productId,options,groups,token,lite=false,onChange}:Props){
 const {locale,t}=useBusinessLocale()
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
  try{await api(`/business/product-options/${option.id}`,'PATCH',{available:!option.available},token);onChange()}
  catch(e){setError(errorText(e))}finally{setBusy(false)}
 }
 function optionRows(items:Option[]){return items.map(option=><div className="panel stack" key={option.id}>
  <div className="row"><span>{option.name} · {money(option.price_delta_millimes,locale)}{!option.available&&<small> · {t('option_hidden')}</small>}</span>
   <button type="button" className="secondary" disabled={busy} onClick={()=>void toggle(option)}>{option.available?t('option_hide'):t('option_reactivate')}</button></div>
  <FoodDeclarationsEditor lite={lite} endpoint={`/business/product-options/${option.id}/food-info`} token={token}
   foodInformation={option.food_information} allergens={option.allergen_declarations} onSaved={onChange}/>
 </div>)}
 function optionForm(groupId:number|null){return <form className="row" onSubmit={e=>void add(e,groupId)}>
  <input name="name" aria-label={t('option_name')} placeholder={t('option_placeholder')} required maxLength={100}/>
  <input name="price" aria-label={t('option_price')} type="number" min="0" max="10000" step="0.001" placeholder={t('option_currency')} required/>
  <button disabled={busy}>{t('option_add')}</button>
 </form>}
 return <div className="stack">
  <small>{t('product_options_title')}</small>
  {options.filter(option=>option.group_id===null).length>0&&<section className="stack"><strong>{t('option_free_addons')}</strong>{optionRows(options.filter(option=>option.group_id===null))}{optionForm(null)}</section>}
  {groups.map(group=><section className="panel stack" key={group.id}>
   <div><strong>{group.name}</strong><p>{t(group.selection_mode==='single'?'option_single':'option_multiple')} · {t('option_minimum')} {group.min_selections} · {t('option_maximum')} {group.max_selections??t('option_unlimited')}</p></div>
   <form className="stack" onSubmit={e=>void saveGroup(e,group)}>
    <label>{t('option_group_name')}<input name="name" defaultValue={group.name} required maxLength={100}/></label>
    <label>{t('option_mode')}<select name="selection_mode" defaultValue={group.selection_mode} onChange={e=>{
     const max=e.currentTarget.form?.elements.namedItem('max_selections') as HTMLInputElement|null
     if(e.currentTarget.value==='single'&&max)max.value='1'
    }}><option value="single">{t('option_single')}</option><option value="multiple">{t('option_multiple')}</option></select></label>
    <div className="row"><label>{t('option_min')}<input name="min_selections" type="number" min="0" max="20" defaultValue={group.min_selections} required/></label>
     <label>{t('option_max')}<input name="max_selections" type="number" min="1" max="20" defaultValue={group.max_selections??''} placeholder={t('option_unlimited_placeholder')}/></label>
     <button disabled={busy}>{t('option_save_group')}</button>
    </div>
   </form>
   {optionRows(group.options)}{optionForm(group.id)}
  </section>)}
  <form className="panel stack" onSubmit={e=>void createGroup(e)}>
   <strong>{t('option_create_group')}</strong><small>{t('option_group_help')}</small>
   <label>{t('option_group_name')}<input name="name" placeholder={t('option_group_placeholder')} required maxLength={100}/></label>
   <div className="row"><label>{t('option_mode')}<select name="selection_mode"><option value="multiple">{t('option_multiple')}</option><option value="single">{t('option_single')}</option></select></label>
    <label>{t('option_min')}<input name="min_selections" type="number" min="0" max="20" defaultValue="0" required/></label>
    <label>{t('option_max')}<input name="max_selections" type="number" min="1" max="20" placeholder={t('option_unlimited_placeholder')}/></label>
    <button disabled={busy}>{t('option_create')}</button>
   </div>
  </form>
  {error&&<p className="error" role="alert">{error}</p>}
 </div>
}
