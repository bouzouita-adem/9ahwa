import {useEffect,useState} from 'react'
import type {FormEvent} from 'react'
import {api,errorText,secureUuidV4} from './api'
import type {BusinessLocale} from './i18n'
import {useBusinessLocale} from './locale-context'

type Table={id:number;name:string}
type Reservation={id:number;table_id:number;table_name:string;starts_at:string;ends_at:string;party_size:number;status:'booked'|'cancelled';created_by:number;cancelled_by:number|null;cancelled_at:string|null}
type Props={token:string;tables:Table[]}
const displayDate=(value:string,locale:BusinessLocale)=>new Intl.DateTimeFormat(locale==='fr'?'fr-TN':locale==='en'?'en-TN':'ar-TN',{dateStyle:'medium',timeStyle:'short'}).format(new Date(value+'Z'))

export default function ReservationsView({token,tables}:Props){
 const {t,locale}=useBusinessLocale()
 const [reservations,setReservations]=useState<Reservation[]>([]);const [loading,setLoading]=useState(true);const [busy,setBusy]=useState(false);const [error,setError]=useState('');const [notice,setNotice]=useState('');const [requestId,setRequestId]=useState(()=>secureUuidV4())
 async function refresh(){setError('');try{const result=await api<{reservations:Reservation[]}>('/business/reservations','GET',undefined,token);setReservations(result.reservations)}catch(e){setError(errorText(e))}finally{setLoading(false)}}
 useEffect(()=>{let active=true;api<{reservations:Reservation[]}>('/business/reservations','GET',undefined,token).then(result=>{if(active)setReservations(result.reservations)}).catch(e=>{if(active)setError(errorText(e))}).finally(()=>{if(active)setLoading(false)});return()=>{active=false}},[token])
 async function create(event:FormEvent<HTMLFormElement>){event.preventDefault();const form=event.currentTarget;const values=new FormData(form);const start=new Date(String(values.get('starts_at')));const end=new Date(String(values.get('ends_at')));if(!Number.isFinite(start.getTime())||!Number.isFinite(end.getTime())||end<=start){setError(t('endAfterStart'));return}setBusy(true);setError('');setNotice('');try{await api('/business/reservations','POST',{table_id:Number(values.get('table_id')),starts_at:start.toISOString(),ends_at:end.toISOString(),party_size:Number(values.get('party_size')),request_id:requestId},token);form.reset();setRequestId(secureUuidV4());setNotice(t('reservationSaved'));await refresh()}catch(e){setError(errorText(e))}finally{setBusy(false)}}
 async function cancel(reservation:Reservation){if(!window.confirm(t('cancelReservationConfirm',{table:reservation.table_name})))return;setBusy(true);setError('');setNotice('');try{await api(`/business/reservations/${reservation.id}/cancel`,'POST',undefined,token);setNotice(t('reservationCancelled'));await refresh()}catch(e){setError(errorText(e))}finally{setBusy(false)}}
 return <div className="stack">
  <section className="panel stack"><h2>{t('newReservation')}</h2><p>{t('reservationIntro')}</p>
   <form className="stack" onSubmit={event=>void create(event)}>
    <label>{t('table')}<select name="table_id" required defaultValue=""><option value="" disabled>{t('chooseTable')}</option>{tables.map(table=><option key={table.id} value={table.id}>{table.name}</option>)}</select></label>
    <div className="row"><label>{t('start')}<input name="starts_at" type="datetime-local" required/></label><label>{t('end')}<input name="ends_at" type="datetime-local" required/></label><label>{t('covers')}<input name="party_size" type="number" min="1" max="65535" required/></label></div>
    <button disabled={busy||tables.length===0}>{t('createReservation')}</button>{tables.length===0&&<small>{t('createTableFirst')}</small>}
   </form>
  </section>
  {error&&<div className="error" role="alert">{error}</div>}{notice&&<div className="success" role="status">{notice}</div>}
  <section className="panel stack"><div className="row"><h2>{t('recentUpcoming')}</h2><button className="secondary" disabled={busy} onClick={()=>void refresh()}>{t('refresh')}</button></div>
   {loading?<p>{t('loading')}</p>:reservations.length===0?<p>{t('noReservations')}</p>:<div className="grid">{reservations.map(reservation=><article className="panel stack" key={reservation.id}><div className="row"><h3>{reservation.table_name} · {reservation.party_size} {t('covers')}</h3><span className="pill">{reservation.status==='booked'?t('reserved'):t('cancelled')}</span></div><p>{displayDate(reservation.starts_at,locale)} — {displayDate(reservation.ends_at,locale)}</p><small>{reservation.status==='booked'?t('createdBy',{id:reservation.created_by}):t('cancelledBy',{id:reservation.cancelled_by??''})}</small>{reservation.status==='booked'&&<button className="danger" disabled={busy} onClick={()=>void cancel(reservation)}>{t('cancel')}</button>}</article>)}</div>}
  </section>
 </div>
}
