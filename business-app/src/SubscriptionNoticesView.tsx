import {useEffect,useState} from 'react'
import {api,errorText} from './api'
import {useBusinessLocale} from './locale-context'

type Notice={id:number;event_type:string;from_status:string|null;to_status:string;created_at:string}
type Page={data:Notice[];current_page:number;last_page:number}

const eventKeys:Record<string,string>={
  subscription_created:'subscriptionNoticeCreated',
  subscription_status_changed:'subscriptionNoticeStatus',
  subscription_plan_changed:'subscriptionNoticePlan',
  subscription_terms_changed:'subscriptionNoticeTerms',
  subscription_expired:'subscriptionNoticeExpired',
}

export default function SubscriptionNoticesView({token}:{token:string}){
  const {locale,t}=useBusinessLocale()
  const [page,setPage]=useState(1)
  const [refreshKey,setRefreshKey]=useState(0)
  const [result,setResult]=useState<Page|null>(null)
  const [error,setError]=useState('')

  useEffect(()=>{
    let active=true
    api<Page>(`/business/subscription/notices?page=${page}`,'GET',undefined,token)
      .then(value=>{if(active){setResult(value);setError('')}})
      .catch(reason=>{if(active)setError(errorText(reason))})
    return()=>{active=false}
  },[page,refreshKey,token])

  const statusName=(value:string|null)=>value===null?t('subscriptionNoticeNew'):t(`subStatus_${value}`)
  const currentResult=result?.current_page===page?result:null
  const dateLocale=locale==='fr'?'fr-TN':locale==='ar'?'ar-TN':'en-GB'

  return <section className="panel stack" aria-live="polite">
    <div className="row"><div><h2>{t('subscriptionNoticesTitle')}</h2><p>{t('subscriptionNoticesHelp')}</p></div>
      <button className="secondary" onClick={()=>{setError('');setRefreshKey(value=>value+1)}}>{t('refresh')}</button></div>
    {error&&<div className="error" role="alert">{error}</div>}
    {!currentResult&&!error&&<p>{t('loading')}</p>}
    {currentResult?.data.length===0&&<p>{t('subscriptionNoticesEmpty')}</p>}
    {currentResult?.data.map(notice=><article className="line" key={notice.id}>
      <div className="row"><strong>{t(eventKeys[notice.event_type]??'subscriptionNoticeUpdated')}</strong>
        <span className="pill">{statusName(notice.to_status)}</span></div>
      {notice.from_status!==null&&<small>{t('subscriptionNoticeTransition',{from:statusName(notice.from_status),to:statusName(notice.to_status)})}</small>}
      <small>{new Date(notice.created_at).toLocaleString(dateLocale)}</small>
    </article>)}
    {currentResult&&currentResult.last_page>1&&<div className="row">
      <button className="secondary" disabled={page<=1} onClick={()=>{setError('');setPage(value=>value-1)}}>{t('previous')}</button>
      <small>{t('page',{current:currentResult.current_page,last:currentResult.last_page})}</small>
      <button className="secondary" disabled={page>=currentResult.last_page} onClick={()=>{setError('');setPage(value=>value+1)}}>{t('next')}</button>
    </div>}
  </section>
}
