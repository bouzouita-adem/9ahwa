import {useEffect, useState} from 'react'
import {api, errorText, money} from './api'
import {useBusinessLocale} from './locale-context'

type Summary = {
 business_date:string
 orders_count:number
 sales_millimes:number
 cash_received_millimes:number
 card_terminal_millimes:number
 other_payments_millimes:number
}

export default function DailySummary({token,active=true}:{token:string;active?:boolean}){
 const {locale,t}=useBusinessLocale()
 const [summary,setSummary]=useState<Summary|null>(null)
 const [error,setError]=useState('')
 useEffect(()=>{
  if(!active)return
  let live=true
  async function reload(){
   try{
    const result=await api<Summary>('/business/daily-summary','GET',undefined,token)
    if(live){setSummary(result);setError('')}
   }catch(reason){
    if(live)setError(errorText(reason))
   }
  }
  void reload()
  const timer=window.setInterval(()=>void reload(),15000)
  return()=>{live=false;window.clearInterval(timer)}
 },[active,token])
 return <section className="stack">
  <div className="row"><h2>{t('liteDashboard')}</h2>{summary&&<time dateTime={summary.business_date}>{summary.business_date}</time>}</div>
  {error&&<p className="error" role="alert">{error}</p>}
  {summary?<div className="grid">
   <div className="panel"><small>{t('summarySales')}</small><div className="metric">{money(summary.sales_millimes,locale)}</div></div>
   <div className="panel"><small>{t('summaryOrders')}</small><div className="metric">{summary.orders_count}</div></div>
   <div className="panel"><small>{t('summaryCash')}</small><div className="metric">{money(summary.cash_received_millimes,locale)}</div></div>
   <div className="panel"><small>{t('summaryCard')}</small><div className="metric">{money(summary.card_terminal_millimes,locale)}</div></div>
   {summary.other_payments_millimes!==0&&<div className="panel"><small>{t('summaryOther')}</small><div className="metric">{money(summary.other_payments_millimes,locale)}</div></div>}
  </div>:!error&&<p role="status">{t('loading')}</p>}
 </section>
}
