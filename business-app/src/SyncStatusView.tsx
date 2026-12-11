import {useCallback,useEffect,useState} from 'react'
import {api,errorText} from './api'
import {useBusinessLocale} from './locale-context'

type SyncBranch={
  branch_id:number
  branch_uuid:string|null
  branch_name:string
  active:boolean
  active_device_uuid:string|null
  pending_outbox:number
  acknowledged_events:number
  events_needing_attention:number
  last_acknowledged_at:string|null
}

export default function SyncStatusView({token}:{token:string}){
  const {t}=useBusinessLocale()
  const [branches,setBranches]=useState<SyncBranch[]>([])
  const [error,setError]=useState('')
  const [notice,setNotice]=useState('')
  const [loaded,setLoaded]=useState(false)
  const [currentPassword,setCurrentPassword]=useState('')
  const [busyAction,setBusyAction]=useState('')
  const [oneTimeDeviceToken,setOneTimeDeviceToken]=useState('')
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

  const manageDevice=async(branch:SyncBranch,action:'provision'|'revoke'|'rotate')=>{
    if(!branch.branch_uuid)return
    if(!currentPassword){setError(t('syncReauthRequired'));return}
    setBusyAction(`${action}:${branch.branch_uuid}`)
    setError('')
    setNotice('')
    setOneTimeDeviceToken('')
    try{
      if(action==='provision'){
        const result=await api<{device_token:string}>(`/business/sync/branches/${branch.branch_id}/devices`,'POST',{current_password:currentPassword},token)
        setOneTimeDeviceToken(result.device_token)
      }else if(action==='revoke'){
        await api(`/business/sync/devices/${encodeURIComponent(branch.active_device_uuid??'')}/revoke`,'POST',{current_password:currentPassword},token)
      }else{
        await api(`/business/sync/branches/${branch.branch_id}/rotate-key`,'POST',{current_password:currentPassword},token)
      }
      setCurrentPassword('')
      setNotice(t('syncUpdated'))
      await refresh()
    }catch(e){setError(errorText(e))}finally{setCurrentPassword('');setBusyAction('')}
  }

  return <section className="stack" aria-live="polite">
    <div className="panel">
      <h2>{t('syncStatusTitle')}</h2>
      <p>{t('syncStatusDescription')}</p>
      <p className="notice">{t('syncNoSilentApply')}</p>
      <button className="secondary" onClick={()=>void refresh()}>{t('syncRefresh')}</button>
    </div>
    {error&&<div className="error" role="alert">{error}</div>}
    {notice&&<div className="success" role="status">{notice}</div>}
    {oneTimeDeviceToken&&<div className="panel stack" role="status">
      <strong>{t('syncTokenOnce')}</strong>
      <code>{oneTimeDeviceToken}</code>
      <p>{t('syncTokenStore')}</p>
      <button className="secondary" onClick={()=>setOneTimeDeviceToken('')}>{t('syncHideToken')}</button>
    </div>}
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
        <div className="stack">
          <strong>{t('syncDeviceAuthority')}</strong>
          <small>{branch.active_device_uuid?`${t('syncActiveDevice')}: ${branch.active_device_uuid}`:t('syncNoDevice')}</small>
          <label htmlFor={`sync-owner-password-${branch.branch_uuid}`}>{t('syncOwnerReauth')}</label>
          <input id={`sync-owner-password-${branch.branch_uuid}`} type="password" autoComplete="current-password"
            value={currentPassword} onChange={event=>setCurrentPassword(event.target.value)}/>
          {!branch.active_device_uuid
            ? <button disabled={busyAction!==''||!currentPassword} onClick={()=>void manageDevice(branch,'provision')}>{t('syncProvision')}</button>
            : <div className="row">
              <button className="secondary" disabled={busyAction!==''||!currentPassword} onClick={()=>void manageDevice(branch,'revoke')}>{t('syncRevoke')}</button>
              <button className="secondary" disabled={busyAction!==''||!currentPassword} onClick={()=>void manageDevice(branch,'rotate')}>{t('syncRotateKey')}</button>
            </div>}
        </div>
      </article>)}
    </div>
  </section>
}
