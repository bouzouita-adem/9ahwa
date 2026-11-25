import {useState} from 'react'
import type {FormEvent} from 'react'
import {api,errorText} from './api'

export default function ManagerInvitationAccept({token,onDone}:{token:string;onDone:()=>void}){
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
  <div className="eyebrow">RestoFlow · Invitation manager</div><h1>Activer votre compte</h1>
  {accepted?<><p>Votre compte manager et votre PIN sont configurés. Vous pouvez maintenant vous connecter.</p><button onClick={onDone}>Continuer vers la connexion</button></>:
   <><p>Choisissez un mot de passe privé et un PIN d’approbation à six chiffres. Cette invitation ne peut être utilisée qu’une fois.</p>
    {error&&<div className="error" role="alert">{error}</div>}
    <form className="stack" onSubmit={submit}>
     <label>Mot de passe (12 caractères minimum)<input type="password" autoComplete="new-password" minLength={12} maxLength={128} required value={password} onChange={e=>setPassword(e.target.value)}/></label>
     <label>PIN d’approbation à 6 chiffres<input type="password" inputMode="numeric" autoComplete="off" pattern="[0-9]{6}" maxLength={6} required value={pin} onChange={e=>setPin(e.target.value)}/></label>
     <button disabled={busy||token.length!==64}>Accepter l’invitation</button>
    </form>
   </>}
 </section></main>
}
