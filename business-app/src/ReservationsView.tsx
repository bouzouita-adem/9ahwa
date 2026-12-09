import {useEffect,useState} from 'react'
import type {FormEvent} from 'react'
import {api,errorText} from './api'

type Table={id:number;name:string}
type Reservation={id:number;table_id:number;table_name:string;starts_at:string;ends_at:string;party_size:number;status:'booked'|'cancelled';created_by:number;cancelled_by:number|null;cancelled_at:string|null}
type Props={token:string;tables:Table[]}
const displayDate=(value:string)=>new Intl.DateTimeFormat(undefined,{dateStyle:'medium',timeStyle:'short'}).format(new Date(value+'Z'))

export default function ReservationsView({token,tables}:Props){
 const [reservations,setReservations]=useState<Reservation[]>([]);const [loading,setLoading]=useState(true);const [busy,setBusy]=useState(false);const [error,setError]=useState('');const [notice,setNotice]=useState('');const [requestId,setRequestId]=useState(()=>crypto.randomUUID())
 async function refresh(){setError('');try{const result=await api<{reservations:Reservation[]}>('/business/reservations','GET',undefined,token);setReservations(result.reservations)}catch(e){setError(errorText(e))}finally{setLoading(false)}}
 useEffect(()=>{let active=true;api<{reservations:Reservation[]}>('/business/reservations','GET',undefined,token).then(result=>{if(active)setReservations(result.reservations)}).catch(e=>{if(active)setError(errorText(e))}).finally(()=>{if(active)setLoading(false)});return()=>{active=false}},[token])
 async function create(event:FormEvent<HTMLFormElement>){event.preventDefault();const form=event.currentTarget;const values=new FormData(form);const start=new Date(String(values.get('starts_at')));const end=new Date(String(values.get('ends_at')));if(!Number.isFinite(start.getTime())||!Number.isFinite(end.getTime())||end<=start){setError('La fin doit être après le début.');return}setBusy(true);setError('');setNotice('');try{await api('/business/reservations','POST',{table_id:Number(values.get('table_id')),starts_at:start.toISOString(),ends_at:end.toISOString(),party_size:Number(values.get('party_size')),request_id:requestId},token);form.reset();setRequestId(crypto.randomUUID());setNotice('Réservation enregistrée.');await refresh()}catch(e){setError(errorText(e))}finally{setBusy(false)}}
 async function cancel(reservation:Reservation){if(!window.confirm(`Annuler la réservation de ${reservation.table_name} ?`))return;setBusy(true);setError('');setNotice('');try{await api(`/business/reservations/${reservation.id}/cancel`,'POST',undefined,token);setNotice('Réservation annulée.');await refresh()}catch(e){setError(errorText(e))}finally{setBusy(false)}}
 return <div className="stack">
  <section className="panel stack"><h2>Nouvelle réservation</h2><p>Les heures sont saisies dans le fuseau horaire de cet appareil. Seuls la table, la période et le nombre de couverts sont enregistrés; gérez les coordonnées client par votre procédure habituelle.</p>
   <form className="stack" onSubmit={event=>void create(event)}>
    <label>Table<select name="table_id" required defaultValue=""><option value="" disabled>Choisir une table</option>{tables.map(table=><option key={table.id} value={table.id}>{table.name}</option>)}</select></label>
    <div className="row"><label>Début<input name="starts_at" type="datetime-local" required/></label><label>Fin<input name="ends_at" type="datetime-local" required/></label><label>Couverts<input name="party_size" type="number" min="1" max="65535" required/></label></div>
    <button disabled={busy||tables.length===0}>Créer la réservation</button>{tables.length===0&&<small>Créez une table avant d’ajouter une réservation.</small>}
   </form>
  </section>
  {error&&<div className="error" role="alert">{error}</div>}{notice&&<div className="success" role="status">{notice}</div>}
  <section className="panel stack"><div className="row"><h2>Réservations récentes et à venir</h2><button className="secondary" disabled={busy} onClick={()=>void refresh()}>Actualiser</button></div>
   {loading?<p>Chargement…</p>:reservations.length===0?<p>Aucune réservation à afficher.</p>:<div className="grid">{reservations.map(reservation=><article className="panel stack" key={reservation.id}><div className="row"><h3>{reservation.table_name} · {reservation.party_size} couvert(s)</h3><span className="pill">{reservation.status==='booked'?'Réservée':'Annulée'}</span></div><p>{displayDate(reservation.starts_at)} — {displayDate(reservation.ends_at)}</p><small>{reservation.status==='booked'?`Créée par l’employé #${reservation.created_by}`:`Annulée par l’employé #${reservation.cancelled_by}`}</small>{reservation.status==='booked'&&<button className="danger" disabled={busy} onClick={()=>void cancel(reservation)}>Annuler</button>}</article>)}</div>}
  </section>
 </div>
}
