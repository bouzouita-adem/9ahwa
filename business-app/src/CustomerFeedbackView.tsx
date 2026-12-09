import {useEffect,useState} from 'react'
import {api,errorText} from './api'

type Summary={period_days:number;total:number;average:number;distribution:{rating:number;count:number}[]}
export default function CustomerFeedbackView({token}:{token:string}){
 const [summary,setSummary]=useState<Summary|null>(null);const [error,setError]=useState('')
 useEffect(()=>{let active=true;api<Summary>('/business/feedback','GET',undefined,token).then(result=>{if(active)setSummary(result)}).catch(cause=>{if(active)setError(errorText(cause))});return()=>{active=false}},[token])
 return <section className="panel stack"><div><h2>Avis clients</h2><p>Notes des commandes servies au cours des 30 derniers jours. Aucun nom, commentaire ni contact client n’est collecté; la note reste rattachée à la commande pour éviter les doublons.</p></div>
  {error&&<div className="error" role="alert">{error}</div>}
  {!summary&&!error?<p>Chargement…</p>:summary&&<><div className="row"><div><small>Note moyenne</small><div className="metric">{summary.total?summary.average.toFixed(1):'—'} / 5</div></div><div><small>Notes reçues</small><div className="metric">{summary.total}</div></div><small>{summary.period_days} derniers jours</small></div>
   <div className="stack">{[5,4,3,2,1].map(rating=>{const count=summary.distribution.find(row=>row.rating===rating)?.count??0;const width=summary.total?Math.round(count/summary.total*100)+'%':'0%';return <div className="row" key={rating} aria-label={rating+'/5 : '+count}><strong>{rating} / 5</strong><div style={{flex:1,minWidth:'6rem',height:'.65rem',background:'#e8eeeb',borderRadius:99,overflow:'hidden'}}><div style={{width,height:'100%',background:'#176b58'}}/></div><span>{count}</span></div>})}</div>
  </>}
 </section>
}
