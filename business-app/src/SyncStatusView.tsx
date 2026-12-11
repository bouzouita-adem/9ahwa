import {useCallback,useEffect,useState} from 'react'
import {api,errorText} from './api'
import {useBusinessLocale} from './locale-context'
import {money} from './money'

type SyncApprover={id:number;name:string}
type SyncBranch={
  branch_id:number
  branch_uuid:string|null
  branch_name:string
  active:boolean
  active_device_uuid:string|null
  pending_outbox:number
  pending_control_events:number
  pending_financial_events:number
  acknowledged_events:number
  events_needing_attention:number
  control_events_needing_attention:number
  financial_events_needing_attention:number
  financial_reported_sequence:number
  financial_watermark_acknowledged_sequence:number
  financial_watermark_acknowledged_at:string|null
  financial_watermark_error_code:string|null
  pending_conflicts:number
  assigned_approvers:SyncApprover[]
  last_acknowledged_at:string|null
  last_financial_acknowledged_at:string|null
}
type ManagerOption={id:number;name:string;role:string;is_active:boolean|number}
type OverrideState={
  version:number
  name_override:string|null
  description_override:string|null
  price_override_millimes:number|null
  available_override:boolean|null
}
type SyncConflict={
  event_uuid:string
  branch_id:number
  branch_name:string
  product_uuid:string
  product_name:string
  base_version:number
  incoming_version:number
  observed_version:number
  current:OverrideState
  incoming:Omit<OverrideState,'version'>
  reviewable:boolean
  created_at:string
}

export default function SyncStatusView({token,role}:{token:string;role:string}){
  const {t,locale}=useBusinessLocale()
  const [branches,setBranches]=useState<SyncBranch[]>([])
  const [conflicts,setConflicts]=useState<SyncConflict[]>([])
  const [managers,setManagers]=useState<ManagerOption[]>([])
  const [selectedManager,setSelectedManager]=useState<Record<number,string>>({})
  const [error,setError]=useState('')
  const [notice,setNotice]=useState('')
  const [loaded,setLoaded]=useState(false)
  const [currentPassword,setCurrentPassword]=useState('')
  const [busyAction,setBusyAction]=useState('')
  const [oneTimeDeviceToken,setOneTimeDeviceToken]=useState('')
  const [cloudUrl,setCloudUrl]=useState('')
  const [enrollmentCode,setEnrollmentCode]=useState('')

  const refresh=useCallback(async()=>{
    try{
      const [status,review]=await Promise.all([
        api<{branches:SyncBranch[]}>('/business/sync/status','GET',undefined,token),
        api<{conflicts:SyncConflict[]}>('/business/sync/conflicts','GET',undefined,token),
      ])
      setBranches(status.branches)
      setConflicts(review.conflicts)
      if(role==='owner'){
        const employees=await api<ManagerOption[]>('/business/employees','GET',undefined,token)
        setManagers(employees.filter(employee=>employee.role==='manager'&&Boolean(employee.is_active)))
      }
      setError('')
    }catch(e){setError(errorText(e))}finally{setLoaded(true)}
  },[token,role])

  useEffect(()=>{
    const initial=window.setTimeout(()=>void refresh(),0)
    const timer=window.setInterval(()=>void refresh(),15000)
    return ()=>{window.clearTimeout(initial);window.clearInterval(timer)}
  },[refresh])

  const manageDevice=async(branch:SyncBranch,action:'provision'|'enroll'|'revoke'|'rotate')=>{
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
      }else if(action==='enroll'){
        await api(`/business/sync/branches/${branch.branch_id}/enroll`,'POST',{
          current_password:currentPassword,cloud_url:cloudUrl,code:enrollmentCode,
        },token)
        setEnrollmentCode('')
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

  const manageApprover=async(branch:SyncBranch,managerId:number,action:'assign'|'revoke')=>{
    if(!currentPassword){setError(t('syncReauthRequired'));return}
    setBusyAction(`approver:${branch.branch_id}:${managerId}`)
    setError('')
    setNotice('')
    try{
      const path=action==='assign'
        ? `/business/sync/branches/${branch.branch_id}/approvers`
        : `/business/sync/branches/${branch.branch_id}/approvers/${managerId}`
      const method=action==='assign'?'POST':'DELETE'
      const payload=action==='assign'
        ? {current_password:currentPassword,manager_user_id:managerId}
        : {current_password:currentPassword}
      await api(path,method,payload,token)
      setCurrentPassword('')
      setNotice(t('syncApproverUpdated'))
      await refresh()
    }catch(e){setError(errorText(e))}finally{setCurrentPassword('');setBusyAction('')}
  }

  const decideConflict=async(conflict:SyncConflict,decision:'approve'|'reject')=>{
    const confirmation=decision==='approve'?t('syncConflictApproveConfirm'):t('syncConflictRejectConfirm')
    if(!window.confirm(confirmation))return
    setBusyAction(`conflict:${conflict.event_uuid}`)
    setError('')
    setNotice('')
    try{
      await api(`/business/sync/conflicts/${encodeURIComponent(conflict.event_uuid)}/decision`,'POST',{
        decision,reviewed_version:conflict.current.version,
      },token)
      setNotice(t('syncConflictUpdated'))
      await refresh()
    }catch(e){setError(errorText(e))}finally{setBusyAction('')}
  }

  const displayPrice=(price:number|null)=>price===null?t('syncInheritedPrice'):money(price,locale)
  const displayName=(name:string|null)=>name===null?t('syncInheritedName'):name
  const displayAvailability=(available:boolean|null)=>available===null?t('syncInheritedAvailability')
    :available?t('syncAvailable'):t('syncUnavailable')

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

    <div className="panel stack">
      <h3>{t('syncConflictsTitle')}</h3>
      <p>{t('syncConflictsHelp')}</p>
      {conflicts.length===0?<p>{t('syncNoConflicts')}</p>:conflicts.map(conflict=><article className="panel stack" key={conflict.event_uuid}>
        <div className="row"><strong>{conflict.product_name}</strong><span className="pill">{conflict.branch_name}</span></div>
        <small>{t('syncConflictVersions',{base:conflict.base_version,incoming:conflict.incoming_version,current:conflict.current.version})}</small>
        {!conflict.reviewable&&<div className="error" role="alert">{t('syncConflictUnreadable')}</div>}
        {conflict.reviewable&&conflict.incoming&&<div className="grid">
          <div><strong>{t('syncConflictCurrent')}</strong><p>{displayName(conflict.current.name_override)}</p>
            <p>{displayPrice(conflict.current.price_override_millimes)}</p><p>{displayAvailability(conflict.current.available_override)}</p></div>
          <div><strong>{t('syncConflictIncoming')}</strong><p>{displayName(conflict.incoming.name_override)}</p>
            <p>{displayPrice(conflict.incoming.price_override_millimes)}</p><p>{displayAvailability(conflict.incoming.available_override)}</p></div>
        </div>}
        <div className="row">
          <button disabled={!conflict.reviewable||busyAction!==''} onClick={()=>void decideConflict(conflict,'approve')}>{t('syncConflictApprove')}</button>
          <button className="secondary" disabled={busyAction!==''} onClick={()=>void decideConflict(conflict,'reject')}>{t('syncConflictReject')}</button>
        </div>
      </article>)}
    </div>

    {!loaded&&!error&&<p>{t('loading')}</p>}
    {loaded&&branches.length===0&&<div className="panel">{t('syncNoBranches')}</div>}
    <div className="grid">
      {branches.map(branch=><article className="panel stack" key={branch.branch_uuid??branch.branch_name}>
        <div className="row"><h3>{branch.branch_name}</h3><span className="pill">{branch.active?t('syncBranchActive'):t('syncBranchInactive')}</span></div>
        <div className="row"><span>{t('syncPending')}</span><strong>{branch.pending_outbox}</strong></div>
        <div className="row"><span>{t('syncPendingControl')}</span><strong>{branch.pending_control_events}</strong></div>
        <div className="row"><span>{t('syncFinancialPending')}</span><strong>{branch.pending_financial_events}</strong></div>
        <div className="row"><span>{t('syncFinancialWatermark')}</span><strong>{branch.financial_watermark_acknowledged_sequence}/{branch.financial_reported_sequence}</strong></div>
        {branch.financial_watermark_error_code&&<div className="error" role="alert">{t('syncFinancialWatermarkError')}</div>}
        <div className="row"><span>{t('syncAcknowledged')}</span><strong>{branch.acknowledged_events}</strong></div>
        <div className="row"><span>{t('syncNeedsAttention')}</span><strong>{branch.events_needing_attention}</strong></div>
        {branch.control_events_needing_attention>0&&<div className="error" role="alert">{t('syncControlNeedsAttention',{count:branch.control_events_needing_attention})}</div>}
        {branch.financial_events_needing_attention>0&&<div className="error" role="alert">{t('syncFinancialAttention')}: {branch.financial_events_needing_attention}</div>}
        <div className="row"><span>{t('syncPendingConflicts')}</span><strong>{branch.pending_conflicts}</strong></div>
        <small>{branch.last_acknowledged_at
          ? `${t('syncLastAcknowledged')}: ${new Date(branch.last_acknowledged_at).toLocaleString()}`
          : t('syncNoAcknowledgement')}</small>
        {branch.last_financial_acknowledged_at&&<small>{t('syncFinancialLastAck')}: {new Date(branch.last_financial_acknowledged_at).toLocaleString()}</small>}
        <div className="stack">
          <strong>{t('syncApprovers')}</strong>
          {branch.assigned_approvers.length===0&&<small>{t('syncNoApprovers')}</small>}
          {branch.assigned_approvers.map(approver=><div className="row" key={approver.id}>
            <span>{approver.name}</span>
            {role==='owner'&&<button className="secondary" disabled={busyAction!==''||!currentPassword}
              onClick={()=>void manageApprover(branch,approver.id,'revoke')}>{t('syncRemoveManager')}</button>}
          </div>)}
          {role==='owner'&&<>
            <label htmlFor={`sync-manager-${branch.branch_id}`}>{t('syncChooseManager')}</label>
            <select id={`sync-manager-${branch.branch_id}`} value={selectedManager[branch.branch_id]??''}
              onChange={event=>setSelectedManager(current=>({...current,[branch.branch_id]:event.target.value}))}>
              <option value="">{t('syncChooseManager')}</option>
              {managers.filter(manager=>!branch.assigned_approvers.some(assigned=>assigned.id===manager.id))
                .map(manager=><option key={manager.id} value={manager.id}>{manager.name}</option>)}
            </select>
            <button className="secondary" disabled={busyAction!==''||!currentPassword||!selectedManager[branch.branch_id]}
              onClick={()=>void manageApprover(branch,Number(selectedManager[branch.branch_id]),'assign')}>{t('syncAssignManager')}</button>
          </>}
        </div>
        {role==='owner'&&<div className="stack">
          <strong>{t('syncDeviceAuthority')}</strong>
          <small>{branch.active_device_uuid?`${t('syncActiveDevice')}: ${branch.active_device_uuid}`:t('syncNoDevice')}</small>
          <label htmlFor={`sync-owner-password-${branch.branch_id}`}>{t('syncOwnerReauth')}</label>
          <input id={`sync-owner-password-${branch.branch_id}`} type="password" autoComplete="current-password"
            value={currentPassword} onChange={event=>setCurrentPassword(event.target.value)}/>
          {!branch.active_device_uuid
            ? <div className="stack">
              <button disabled={busyAction!==''||!currentPassword} onClick={()=>void manageDevice(branch,'provision')}>{t('syncProvision')}</button>
              <strong>{t('syncCloudEnrollment')}</strong>
              <label htmlFor={`sync-cloud-url-${branch.branch_id}`}>{t('syncCloudAddress')}</label>
              <input id={`sync-cloud-url-${branch.branch_id}`} type="url" autoComplete="url" value={cloudUrl}
                onChange={event=>setCloudUrl(event.target.value)}/>
              <label htmlFor={`sync-enrollment-code-${branch.branch_id}`}>{t('syncOneTimeEnrollmentCode')}</label>
              <input id={`sync-enrollment-code-${branch.branch_id}`} type="password" autoComplete="off"
                value={enrollmentCode} onChange={event=>setEnrollmentCode(event.target.value)}/>
              <button className="secondary" disabled={busyAction!==''||!currentPassword||!cloudUrl||!enrollmentCode}
                onClick={()=>void manageDevice(branch,'enroll')}>{t('syncEnroll')}</button>
            </div>
            : <div className="row">
              <button className="secondary" disabled={busyAction!==''||!currentPassword} onClick={()=>void manageDevice(branch,'revoke')}>{t('syncRevoke')}</button>
              <button className="secondary" disabled={busyAction!==''||!currentPassword} onClick={()=>void manageDevice(branch,'rotate')}>{t('syncRotateKey')}</button>
            </div>}
        </div>}
      </article>)}
    </div>
  </section>
}
