import {useCallback,useEffect,useState} from 'react'
import {api,errorText} from './api'
import {useBusinessLocale} from './locale-context'

type SyncBranch={
  branch_uuid:string|null
  branch_name:string
  active:boolean
  pending_outbox:number
  acknowledged_events:number
  events_needing_attention:number
  last_acknowledged_at:string|null
}

export default function SyncStatusView({token}:{token:string}){
  const {t}=useBusinessLocale()
  const [branches,setBranches]=useState<SyncBranch[]>([])
  const [error,setError]=useState('')
  const [loaded,setLoaded]=useState(false)
  const refresh=useCallback(async()=>{
    try{
      const result=await api<{branches:SyncBranch[]}>('/business/sync/status','GET',undefined,token)
      setBranches(result.branches)
      setError('')
    }catch(e){setError(errorText(e))}finally{setLoaded(true)}
  },[token])

  useEffect(()=>{
    const initial=window.setTimeout(()=>void refresh(),0)
    const timer=window.setInterval(()=>void refresh(),15000)
    return ()=>{window.clearTimeout(initial);window.clearInterval(timer)}
  },[refresh])

  return <section className="stack" aria-live="polite">
    <div className="panel">
      <h2>{t('syncStatusTitle')}</h2>
      <p>{t('syncStatusDescription')}</p>
      <p className="notice">{t('syncNoSilentApply')}</p>
      <button className="secondary" onClick={()=>void refresh()}>{t('syncRefresh')}</button>
    </div>
    {error&&<div className="error" role="alert">{error}</div>}
    {!loaded&&!error&&<p>{t('loading')}</p>}
    {loaded&&branches.length===0&&<div className="panel">{t('syncNoBranches')}</div>}
    <div className="grid">
      {branches.map(branch=><article className="panel stack" key={branch.branch_uuid??branch.branch_name}>
        <div className="row"><h3>{branch.branch_name}</h3><span className="pill">{branch.active?t('syncBranchActive'):t('syncBranchInactive')}</span></div>
        <div className="row"><span>{t('syncPending')}</span><strong>{branch.pending_outbox}</strong></div>
        <div className="row"><span>{t('syncAcknowledged')}</span><strong>{branch.acknowledged_events}</strong></div>
        <div className="row"><span>{t('syncNeedsAttention')}</span><strong>{branch.events_needing_attention}</strong></div>
        <small>{branch.last_acknowledged_at
          ? `${t('syncLastAcknowledged')}: ${new Date(branch.last_acknowledged_at).toLocaleString()}`
          : t('syncNoAcknowledgement')}</small>
      </article>)}
    </div>
  </section>
}
