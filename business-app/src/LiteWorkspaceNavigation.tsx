import {useId,useRef,useState} from 'react'
import type {ReactNode} from 'react'
import LiteModal from '../../lite-ui/LiteModal'
import {useBusinessLocale} from './locale-context'

const sectionLabels={
 dashboard:'liteDashboard',
 orders:'orders',
 tables:'tablesQr',
 takeaway:'takeaway',
 menu:'menu',
 cash:'cash',
 printing:'printing',
 settings:'settings',
} as const

export type LiteSection=keyof typeof sectionLabels
type Props={renderSection:(section:LiteSection,active:boolean)=>ReactNode}

export default function LiteWorkspaceNavigation({renderSection}:Props){
 const {t}=useBusinessLocale()
 const id=useId()
 const opener=useRef<HTMLButtonElement>(null)
 const [active,setActive]=useState<LiteSection|null>(null)
 const [visited,setVisited]=useState<ReadonlySet<LiteSection>>(()=>new Set())
 const sections=Object.keys(sectionLabels) as LiteSection[]

 return <>
  <nav className="tabs lite-workspace-nav" aria-label={t('liteWorkspaceNavigation')}>
   {sections.map(section=><button key={section} type="button" aria-haspopup="dialog" aria-controls={id+'-'+section}
    onClick={event=>{
     opener.current=event.currentTarget
     setVisited(current=>current.has(section)?current:new Set([...current,section]))
     setActive(section)
    }}>{t(sectionLabels[section])}</button>)}
  </nav>
  {sections.map(section=><LiteModal key={section} id={id+'-'+section} title={t(sectionLabels[section])}
   closeLabel={t('liteCloseWindow')} size="workspace" open={active===section} keepMounted={visited.has(section)}
   returnFocus={opener} onClose={()=>setActive(null)}>
   {visited.has(section)&&renderSection(section,active===section)}
  </LiteModal>)}
 </>
}
