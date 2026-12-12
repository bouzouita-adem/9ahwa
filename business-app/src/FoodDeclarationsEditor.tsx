import {useState} from 'react'
import type {FormEvent} from 'react'
import {api,errorText} from './api'
import {useBusinessLocale} from './locale-context'
import {foodDeclarationsText} from './foodDeclarationsText'

type Locale='fr'|'en'|'ar'
type Declarations=Record<Locale,string|null>|null
type Props={endpoint:string;token:string;foodInformation:Declarations;allergens:Declarations;onSaved:()=>void}

const languages:Locale[]=['fr','en','ar']

export default function FoodDeclarationsEditor({endpoint,token,foodInformation,allergens,onSaved}:Props){
 const {locale}=useBusinessLocale()
 const [open,setOpen]=useState(false)
 const [busy,setBusy]=useState(false)
 const [error,setError]=useState('')
 const [notice,setNotice]=useState('')
 const value=(source:Declarations,locale:Locale)=>source?.[locale]??''
 async function save(event:FormEvent<HTMLFormElement>){
  event.preventDefault();const form=new FormData(event.currentTarget)
  const localized=(prefix:string)=>Object.fromEntries(languages.map(locale=>[locale,String(form.get(`${prefix}_${locale}`)??'').trim()||null]))
  setBusy(true);setError('');setNotice('')
  try{await api(endpoint,'PATCH',{food_information:localized('food'),allergen_declarations:localized('allergen')},token);setNotice(foodDeclarationsText(locale,'saved'));onSaved()}
  catch(failure){setError(errorText(failure))}finally{setBusy(false)}
 }
 return <section className="stack">
  <button type="button" className="secondary" aria-expanded={open} onClick={()=>setOpen(value=>!value)}>{foodDeclarationsText(locale,'edit')}</button>
  {open&&<form className="stack" onSubmit={event=>void save(event)}>
   <p>{foodDeclarationsText(locale,'help')}</p>
   {languages.map(locale=><fieldset className="stack" key={locale}>
    <legend>{locale.toUpperCase()}</legend>
    <label>{foodDeclarationsText(locale,'food')}<textarea name={`food_${locale}`} maxLength={1000} defaultValue={value(foodInformation,locale)}/></label>
    <label>{foodDeclarationsText(locale,'allergens')}<textarea name={`allergen_${locale}`} maxLength={1000} defaultValue={value(allergens,locale)}/></label>
   </fieldset>)}
   <button disabled={busy}>{foodDeclarationsText(locale,'save')}</button>
   {notice&&<p className="success" role="status">{notice}</p>}
   {error&&<p className="error" role="alert">{error}</p>}
  </form>}
 </section>
}
