import {useState} from 'react'
import type {FormEvent} from 'react'
import {api,errorText} from './api'
import {useBusinessLocale} from './locale-context'

export default function ManagerInvitationAccept({token,onDone}:{token:string;onDone:()=>void}){
 const {t}=useBusinessLocale()
 const [password,setPassword]=useState('')
 const [pin,setPin]=useState('')
 const [busy,setBusy]=useState(false)
 const [error,setError]=useState('')
 const [accepted,setAccepted]=useState(false)
 async function submit(e:FormEvent<HTMLFormElement>){
  e.preventDefault();setBusy(true);setError('')
  try{await api('/business/manager-invitations/accept','POST',{token,password,approval_pin:pin});setPassword('');setPin('');setAccepted(true)}
  catch(e){setError(errorText(e))}finally{setBusy(false)}
 }
 return <main className="shell"><section className="panel login">
  <div className="eyebrow">{t('invitationLabel')}</div><h1>{t('invitationTitle')}</h1>
  {accepted?<><p>{t('invitationActivated')}</p><button onClick={onDone}>{t('invitationContinue')}</button></>:
   <><p>{t('invitationCredentialsIntro')}</p>
    {error&&<div className="error" role="alert">{error}</div>}
    <form className="stack" onSubmit={submit}>
     <label>{t('invitationPassword')}<input type="password" autoComplete="new-password" minLength={12} maxLength={128} required value={password} onChange={e=>setPassword(e.target.value)}/></label>
     <label>{t('invitationPin')}<input type="password" inputMode="numeric" autoComplete="off" pattern="[0-9]{6}" maxLength={6} required value={pin} onChange={e=>setPin(e.target.value)}/></label>
     <button disabled={busy||token.length!==64}>{t('invitationAccept')}</button>
    </form>
   </>}
 </section></main>
}
