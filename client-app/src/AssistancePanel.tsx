import {useId,useRef,useState} from 'react'
import {translate} from './i18n'
import type {Locale} from './i18n'
import LiteModal from '../../lite-ui/LiteModal'

export type ServiceRequestType='call_server'|'request_bill'

type Props={
 locale:Locale
 lite:boolean
 busy:boolean
 status:string
 onRequest:(type:ServiceRequestType,pin:string)=>Promise<void>
}

export default function AssistancePanel({locale,lite,busy,status,onRequest}:Props){
 const id=useId()
 const triggerId=id+'-help'
 const panelId=id+'-panel'
 const pinId=id+'-pin'
 const trigger=useRef<HTMLButtonElement>(null)
 const [expanded,setExpanded]=useState(false)
 const [pin,setPin]=useState('')
 const canRequest=!busy&&pin.length===6

 function close(){
  setPin('')
  setExpanded(false)
  if(!lite)trigger.current?.focus()
 }

 const title=translate(locale,'help')
 const fields=<>
  <div className="assistance-pin">
   <label htmlFor={pinId}>{translate(locale,'pin')}</label>
   <input id={pinId} type="password" inputMode="numeric" autoComplete="off" dir="ltr"
    placeholder={translate(locale,'pinSix')} maxLength={6} value={pin}
    onChange={event=>setPin(event.target.value.replace(/\D/g,'').slice(0,6))}/>
  </div>
  <div className="assistance-actions">
   <button type="button" className="secondary" disabled={!canRequest}
    onClick={()=>void onRequest('call_server',pin)}>{translate(locale,'callWaiter')}</button>
   <button type="button" className="secondary" disabled={!canRequest}
    onClick={()=>void onRequest('request_bill',pin)}>{translate(locale,'requestBill')}</button>
  </div>
  <div role="status" className={status?'success':undefined}>{status}</div>
 </>

 return <div className="assistance" onKeyDown={event=>{
  if(!lite&&expanded&&event.key==='Escape'){
   event.preventDefault()
   close()
  }
 }}>
  <button ref={trigger} id={triggerId} type="button" className="secondary assistance-toggle"
   aria-haspopup={lite?'dialog':undefined} aria-expanded={expanded} aria-controls={panelId}
   onClick={()=>expanded?close():setExpanded(true)}>
   <span className="assistance-icon" aria-hidden="true">?</span>
   {title}
  </button>
  {lite?<LiteModal id={panelId} title={title} closeLabel={translate(locale,'closeDialog')} open={expanded}
   returnFocus={trigger} onClose={close} dismissOnBackdrop={!busy}>
   <div className="stack assistance-content">{fields}</div>
  </LiteModal>:<div id={panelId} role="region" aria-labelledby={triggerId} hidden={!expanded}>
   {expanded&&<div className="panel stack assistance-panel assistance-content">{fields}</div>}
  </div>}
 </div>
}
