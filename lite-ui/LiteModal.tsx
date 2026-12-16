import {useId,useLayoutEffect,useRef} from 'react'
import type {MouseEvent,PointerEvent,ReactNode,RefObject} from 'react'
import './lite-modal.css'

type Props={
 id?:string
 title:string
 closeLabel:string
 open:boolean
 onClose:()=>void
 returnFocus:RefObject<HTMLElement|null>
 size?:'standard'|'workspace'
 keepMounted?:boolean
 dismissible?:boolean
 dismissOnBackdrop?:boolean
 children:ReactNode
}

let scrollLocks=0
let restorePageScroll:(()=>void)|undefined

function lockPageScroll(){
 if(scrollLocks===0){
  const root=document.documentElement
  const {scrollX,scrollY,innerWidth}=window
  const {overflow,overscrollBehavior,scrollbarGutter}=root.style
  if(innerWidth>root.clientWidth&&getComputedStyle(root).scrollbarGutter==='auto'){
   root.style.scrollbarGutter='stable'
  }
  root.style.overscrollBehavior='none'
  root.style.overflow='hidden'
  restorePageScroll=()=>{
   root.style.overflow=overflow
   root.style.overscrollBehavior=overscrollBehavior
   root.style.scrollbarGutter=scrollbarGutter
   window.scrollTo({left:scrollX,top:scrollY,behavior:'instant'})
  }
 }
 scrollLocks++
 return ()=>{
  if(--scrollLocks===0){
   restorePageScroll?.()
   restorePageScroll=undefined
  }
 }
}

function isBackdrop(event:PointerEvent<HTMLDialogElement>|MouseEvent<HTMLDialogElement>){
 if(event.target!==event.currentTarget)return false
 const {left,right,top,bottom}=event.currentTarget.getBoundingClientRect()
 return event.clientX<left||event.clientX>right||event.clientY<top||event.clientY>bottom
}

export default function LiteModal({
 id,title,closeLabel,open,onClose,returnFocus,size='standard',keepMounted=false,
 dismissible=true,dismissOnBackdrop=true,children,
}:Props){
 const titleId=useId()
 const dialog=useRef<HTMLDialogElement>(null)
 const closeButton=useRef<HTMLButtonElement>(null)
 const pressedBackdrop=useRef(false)

 useLayoutEffect(()=>{
  if(!open||!dialog.current)return
  const element=dialog.current
  const opener=returnFocus.current
  const unlock=lockPageScroll()
  element.showModal()
  closeButton.current?.focus({preventScroll:true})
  return ()=>{
   element.close()
   unlock()
   if(opener?.isConnected)opener.focus({preventScroll:true})
  }
 },[open,returnFocus])

 return <dialog id={id} ref={dialog} className={size==='workspace'?'lite-modal lite-modal--workspace':'lite-modal'} aria-modal="true" aria-labelledby={titleId}
  onCancel={event=>{
   if(event.target!==event.currentTarget)return
   event.preventDefault()
   event.stopPropagation()
   if(dismissible)onClose()
  }}
  onPointerDown={event=>{pressedBackdrop.current=isBackdrop(event)}}
  onClick={event=>{
   const backdropClick=pressedBackdrop.current&&isBackdrop(event)
   pressedBackdrop.current=false
   if(dismissible&&dismissOnBackdrop&&backdropClick)onClose()
  }}>
  {(open||keepMounted)&&<>
   <div className="lite-modal__header">
    <h2 id={titleId} className="lite-modal__title">{title}</h2>
    <button ref={closeButton} type="button" className="lite-modal__close" aria-label={closeLabel}
     disabled={!dismissible} onClick={onClose}>×</button>
   </div>
   <div className="lite-modal__body" tabIndex={size==='workspace'?0:undefined}>{children}</div>
  </>}
 </dialog>
}
