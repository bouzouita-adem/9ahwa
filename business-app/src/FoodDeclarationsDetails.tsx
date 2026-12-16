import {useId,useRef,useState} from 'react'
import {foodDeclarationsText} from './foodDeclarationsText'
import {useBusinessLocale} from './locale-context'
import LiteModal from '../../lite-ui/LiteModal'

type Declarations={food_information:Record<string,string|null>|null;allergen_declarations:Record<string,string|null>|null}
export type DeclarationsSnapshot={product:Declarations;options:(Declarations&{id:number})[]}
type Props={snapshot:DeclarationsSnapshot;options:{name:string}[];itemName:string;lite:boolean;compact?:boolean}

export default function FoodDeclarationsDetails({snapshot,options,itemName,lite,compact=false}:Props){
 const {locale}=useBusinessLocale()
 const [open,setOpen]=useState(false)
 const trigger=useRef<HTMLButtonElement>(null)
 const id=useId()
 const label=foodDeclarationsText(locale,'edit')
 const unknown=foodDeclarationsText(locale,'unknown')

 function information(declarations:Declarations){
  return <>
   <p>{foodDeclarationsText(locale,'food')}: {declarations.food_information?.[locale]||unknown}</p>
   <p>{foodDeclarationsText(locale,'allergens')}: {declarations.allergen_declarations?.[locale]||unknown}</p>
  </>
 }

 const details=<>
  {information(snapshot.product)}
  {snapshot.options.map((option,index)=><div key={option.id}>
   <strong>{options[index]?.name??label}</strong>
   {information(option)}
  </div>)}
 </>

 if(!lite)return <details><summary>{label}</summary>{details}</details>

 return <>
  <button ref={trigger} type="button" className={compact?"secondary lite-order-info":"secondary"} aria-haspopup="dialog"
   aria-label={compact?label+' · '+itemName:undefined} title={compact?label:undefined}
   aria-controls={id} onClick={()=>setOpen(true)}>{compact?<span aria-hidden="true">i</span>:label}</button>
  <LiteModal id={id} title={label+' · '+itemName} closeLabel={foodDeclarationsText(locale,'close')}
   open={open} returnFocus={trigger} onClose={()=>setOpen(false)}>
   <div className="stack">{details}</div>
  </LiteModal>
 </>
}
