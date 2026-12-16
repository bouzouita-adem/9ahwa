import {useId,useRef,useState} from 'react'
import type {FormEvent} from 'react'
import {api,errorText} from './api'
import {useBusinessLocale} from './locale-context'
import {foodDeclarationsText} from './foodDeclarationsText'
import LiteModal from '../../lite-ui/LiteModal'

type Locale='fr'|'en'|'ar'
type Declarations=Record<Locale,string|null>|null
type Props={endpoint:string;token:string;foodInformation:Declarations;allergens:Declarations;lite?:boolean;onSaved:()=>void}

const languages:Locale[]=['fr','en','ar']

export default function FoodDeclarationsEditor({endpoint,token,foodInformation,allergens,lite=false,onSaved}:Props){
 const {locale}=useBusinessLocale()
 const id=useId()
 const trigger=useRef<HTMLButtonElement>(null)
 const [open,setOpen]=useState(false)
 const [dirty,setDirty]=useState(false)
 const [busy,setBusy]=useState(false)
 const [error,setError]=useState('')
 const [notice,setNotice]=useState('')
 const value=(source:Declarations,locale:Locale)=>source?.[locale]??''
 async function save(event:FormEvent<HTMLFormElement>){
  event.preventDefault();const form=new FormData(event.currentTarget)
  const localized=(prefix:string)=>Object.fromEntries(languages.map(locale=>[locale,String(form.get(`${prefix}_${locale}`)??'').trim()||null]))
  setBusy(true);setError('');setNotice('')
  try{await api(endpoint,'PATCH',{food_information:localized('food'),allergen_declarations:localized('allergen')},token);setNotice(foodDeclarationsText(locale,'saved'));setDirty(false);onSaved()}
  catch(failure){setError(errorText(failure))}finally{setBusy(false)}
 }
 const title=foodDeclarationsText(locale,'edit')
 function close(){
  setOpen(false)
  if(!lite)setDirty(false)
 }
 const saveButton=<button disabled={busy}>{foodDeclarationsText(locale,'save')}</button>
 const form=<form className="stack" onSubmit={event=>void save(event)} onChange={()=>setDirty(true)} onReset={()=>{setDirty(false);setNotice('');setError('')}}>
  <p>{foodDeclarationsText(locale,'help')}</p>
  {languages.map(locale=><fieldset className="stack" key={locale}>
   <legend>{locale.toUpperCase()}</legend>
   <label>{foodDeclarationsText(locale,'food')}<textarea name={'food_'+locale} maxLength={1000} defaultValue={value(foodInformation,locale)}/></label>
   <label>{foodDeclarationsText(locale,'allergens')}<textarea name={'allergen_'+locale} maxLength={1000} defaultValue={value(allergens,locale)}/></label>
  </fieldset>)}
  {lite?<div className="row">
   {saveButton}
   {dirty&&<button type="reset" className="secondary" disabled={busy}>{foodDeclarationsText(locale,'discard')}</button>}
  </div>:saveButton}
  {notice&&<p className="success" role="status">{notice}</p>}
  {error&&<p className="error" role="alert">{error}</p>}
 </form>
 return <section className="stack">
  <button ref={trigger} type="button" className="secondary" aria-expanded={open}
   aria-haspopup={lite?'dialog':undefined} aria-controls={lite?id:undefined}
   onClick={()=>open?close():setOpen(true)}>{title}</button>
  {lite?<LiteModal id={id} title={title} closeLabel={foodDeclarationsText(locale,'close')} open={open}
   returnFocus={trigger} onClose={close} keepMounted={dirty} dismissible={!busy} dismissOnBackdrop={!dirty}>{form}</LiteModal>:open&&form}
 </section>
}
