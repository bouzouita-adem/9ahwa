import {useState} from 'react'
import type {FormEvent} from 'react'
import {useBusinessLocale} from './locale-context'

type Branch={id:number;name:string}
type Zone={id:number;branch_id:number|null;name:string;color:string;sort_order:number}
type Table={id:number;name:string;branch_id:number|null;zone_id:number|null;layout_x:number|null;layout_y:number|null;visit_id:string|null}
type Product={id:number;name:string;price_millimes:number}
type Draft={zoneId:string;x:string;y:string}
type Props={enabled:boolean;zonePricingEnabled:boolean;tables:Table[];zones:(Zone&{price_overrides?:Record<number,number>})[];branches:Branch[];products:Product[];onAction:(path:string,method:string,payload?:unknown)=>Promise<boolean>}

export default function FloorLayout({enabled,zonePricingEnabled,tables,zones,branches,products,onAction}:Props){
 const {t}=useBusinessLocale()
 const [zoneName,setZoneName]=useState('');const [zoneBranch,setZoneBranch]=useState('');const [zoneColor,setZoneColor]=useState('#176b58')
 const [drafts,setDrafts]=useState<Record<number,Draft>>({});const [zoneDrafts,setZoneDrafts]=useState<Record<number,{name:string;color:string;sort_order:string}>>({})
 const availableZonesFor=(table:Table)=>zones.filter(zone=>zone.branch_id===table.branch_id)
 const draftFor=(table:Table):Draft=>drafts[table.id]??{zoneId:table.zone_id===null?'':String(table.zone_id),x:String(table.layout_x??0),y:String(table.layout_y??0)}
 const branchName=(id:number|null)=>id===null?t('globalRestaurant'):branches.find(branch=>branch.id===id)?.name??t('inactiveBranch')
 async function createZone(event:FormEvent<HTMLFormElement>){event.preventDefault();const ok=await onAction('/business/floor-zones','POST',{name:zoneName,branch_id:zoneBranch?Number(zoneBranch):null,color:zoneColor});if(ok){setZoneName('');setZoneBranch('')}}
 async function saveTable(table:Table){const draft=draftFor(table);const zoneId=draft.zoneId?Number(draft.zoneId):null;const ok=await onAction(`/business/tables/${table.id}/layout`,'PUT',{zone_id:zoneId,layout_x:zoneId?Number(draft.x):null,layout_y:zoneId?Number(draft.y):null});if(ok)setDrafts(current=>{const next={...current};delete next[table.id];return next})}
 async function saveZone(zone:Zone){const draft=zoneDrafts[zone.id]??{name:zone.name,color:zone.color,sort_order:String(zone.sort_order)};const ok=await onAction(`/business/floor-zones/${zone.id}`,'PATCH',{name:draft.name,color:draft.color,sort_order:Number(draft.sort_order)});if(ok)setZoneDrafts(current=>{const next={...current};delete next[zone.id];return next})}
 async function saveZonePrice(event:FormEvent<HTMLFormElement>,zone:Zone,product:Product){event.preventDefault();const value=new FormData(event.currentTarget).get('price_dt');await onAction(`/business/floor-zones/${zone.id}/prices/${product.id}`,'PATCH',{price_millimes:value===''?null:Math.round(Number(value)*1000)})}
 if(!enabled)return <section className="panel"><h2>{t('floorPlan')}</h2><p>{t('floorInstall')}</p></section>
 return <section className="panel stack" aria-labelledby="floor-plan-title">
  <div><h2 id="floor-plan-title">{t('floorPlan')}</h2><p>{t('floorIntro')}</p></div>
  <form className="row" onSubmit={event=>void createZone(event)}>
   <label>{t('zoneName')}<input required maxLength={80} value={zoneName} onChange={event=>setZoneName(event.target.value)} placeholder="Terrasse"/></label>
   <label>{t('branch')}<select value={zoneBranch} onChange={event=>setZoneBranch(event.target.value)}><option value="">{t('globalRestaurant')}</option>{branches.map(branch=><option key={branch.id} value={branch.id}>{branch.name}</option>)}</select></label>
   <label>{t('zoneColor')}<input aria-label={`${t('zoneColor')} ${t('zone')}`} type="color" value={zoneColor} onChange={event=>setZoneColor(event.target.value)}/></label>
   <button disabled={!zoneName.trim()}>{t('addZone')}</button>
  </form>
  {zones.length===0?<p>{t('noZones')}</p>:<div className="grid">
   {zones.map(zone=>{
    const draft=zoneDrafts[zone.id]??{name:zone.name,color:zone.color,sort_order:String(zone.sort_order)}
    const placed=tables.filter(table=>table.zone_id===zone.id&&table.layout_x!==null&&table.layout_y!==null)
    return <article className="panel stack" key={zone.id}>
      <div className="row"><h3 style={{borderInlineStart:`0.45rem solid ${zone.color}`,paddingInlineStart:'.6rem'}}>{zone.name}</h3><small>{branchName(zone.branch_id)}</small></div>
     <div className="row">
      <label>{t('name')}<input maxLength={80} value={draft.name} onChange={event=>setZoneDrafts(current=>({...current,[zone.id]:{...draft,name:event.target.value}}))}/></label>
      <label>{t('zoneColor')}<input aria-label={`${t('zoneColor')} ${zone.name}`} type="color" value={draft.color} onChange={event=>setZoneDrafts(current=>({...current,[zone.id]:{...draft,color:event.target.value}}))}/></label>
      <label>{t('order')}<input type="number" min="0" max="1000" value={draft.sort_order} onChange={event=>setZoneDrafts(current=>({...current,[zone.id]:{...draft,sort_order:event.target.value}}))}/></label>
      <button disabled={!draft.name.trim()} onClick={()=>void saveZone(zone)}>{t('save')}</button>
      <button className="secondary" onClick={()=>{if(window.confirm(t('deleteZoneConfirm',{name:zone.name})))void onAction(`/business/floor-zones/${zone.id}`,'DELETE')}}>{t('delete')}</button>
     </div>
     <div role="img" aria-label={t('zonePlan',{name:zone.name})} style={{display:'grid',gridTemplateColumns:'repeat(4,minmax(4rem,1fr))',gridTemplateRows:'repeat(6,minmax(3.4rem,auto))',gap:'.4rem',overflowX:'auto'}}>
      {Array.from({length:24},(_,index)=><div key={`slot-${index}`} aria-hidden="true" style={{gridColumn:index%4+1,gridRow:Math.floor(index/4)+1,minWidth:0,border:'1px dashed #d5ddd9',borderRadius:'.5rem'}}/>)}
      {placed.map(table=><div key={table.id} style={{gridColumn:table.layout_x!+1,gridRow:table.layout_y!+1,minWidth:0,background:zone.color,color:'#fff',borderRadius:'.5rem',padding:'.6rem',textAlign:'center',zIndex:1}} title={table.visit_id?t('activeSession'):''}>{table.name}{table.visit_id?' · active':''}</div>)}
     </div>
     <small>{placed.length} {t('positioned')} {tables.filter(table=>table.zone_id===zone.id).length} {t('assigned')}</small>
     <details className="stack"><summary>{t('zonePrices')}</summary><p>{zonePricingEnabled?t('zonePriceHelp'):t('zonePriceInstall')}</p>
      {zonePricingEnabled&&
      <div className="grid">{products.map(product=>{
       const configured=zone.price_overrides?.[product.id]
       return <form className="row" key={`${zone.id}-${product.id}-${configured??'inherit'}`} onSubmit={event=>void saveZonePrice(event,zone,product)}>
        <strong>{product.name}</strong><label>{t('zonePrice')}<input name="price_dt" type="number" min="0" max="10000" step="0.001" required defaultValue={configured===undefined?'':(configured/1000).toFixed(3)}/></label>
        <button>{t('saveZonePrice')}</button>
        {configured!==undefined&&<button type="button" className="secondary" onClick={()=>void onAction(`/business/floor-zones/${zone.id}/prices/${product.id}`,'PATCH',{price_millimes:null})}>{t('resetZonePrice')}</button>}
       </form>
      })}</div>
      }
     </details>
    </article>
   })}
  </div>}
  <div className="stack"><h3>{t('tableAssignment')}</h3>{tables.map(table=>{
   const draft=draftFor(table);const candidates=availableZonesFor(table)
   return <article className="row" key={table.id} style={{borderTop:'1px solid #e5e9e7',paddingTop:'.7rem'}}>
    <strong>{table.name}</strong><small>{branchName(table.branch_id)}</small>
    <label>{t('zone')}<select disabled={Boolean(table.visit_id)} value={draft.zoneId} onChange={event=>setDrafts(current=>({...current,[table.id]:{...draft,zoneId:event.target.value}}))}><option value="">{t('noZone')}</option>{candidates.map(zone=><option key={zone.id} value={zone.id}>{zone.name}</option>)}</select></label>
    <label>{t('column')}<select disabled={Boolean(table.visit_id)||!draft.zoneId} value={draft.x} onChange={event=>setDrafts(current=>({...current,[table.id]:{...draft,x:event.target.value}}))}>{[0,1,2,3].map(value=><option key={value} value={value}>{value+1}</option>)}</select></label>
    <label>{t('row')}<select disabled={Boolean(table.visit_id)||!draft.zoneId} value={draft.y} onChange={event=>setDrafts(current=>({...current,[table.id]:{...draft,y:event.target.value}}))}>{[0,1,2,3,4,5].map(value=><option key={value} value={value}>{value+1}</option>)}</select></label>
    {table.visit_id?<small>{t('closeSessionToMove')}</small>:<button disabled={!draft.zoneId&&!table.zone_id} onClick={()=>void saveTable(table)}>{t('savePosition')}</button>}
   </article>
  })}</div>
 </section>
}
