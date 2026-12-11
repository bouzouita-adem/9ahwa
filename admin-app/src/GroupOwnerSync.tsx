import {useCallback,useEffect,useMemo,useState} from 'react'
import {api,errorText,money,secureUuidV4} from './api'
import {useAdminLocale} from './locale-context'

type Group={id:number;name:string;slug:string}
type Branch={restaurant_id:number;restaurant_name:string;branch_id:number;branch_uuid:string|null;branch_name:string;active:boolean;installation_uuid:string|null;installation_status:string|null;last_sync_at:string|null;sync_stale:boolean;enrollment_pending:boolean;pending_cloud_events:number;pending_conflicts:number}
type Product={id:number;uuid:string|null;name:string;base_price_millimes:number;version:number;price_override_millimes:number|null}
type Override={version:number;name_override:string|null;price_override_millimes:number|null;available_override:boolean|null}
type Conflict={event_uuid:string;branch_id:number;branch_name:string;product_name:string;base_version:number;incoming_version:number;current:Override;incoming:Omit<Override,'version'>;reviewable:boolean}
type FinancialReconciliation={event_count:number;sequence_high_watermark:number;contiguous_through:number;missing_sequence_count:number;reported_sequence_high_watermark:number|null;reported_sequence_not_yet_received:number|null;missing_event_count:number;reconciliation_status:'not_reported'|'events_not_yet_received'|'in_sync';watermark_last_received_at:string|null;gaps:{from:number;to:number}[];payments:{count:number;total_millimes:number};cash_movements:{count:number;gross_total_millimes:number};last_received_at:string|null}

const text={
 en:{title:'Group Owner synchronization',description:'Manage branch enrollment, central prices and synchronization conflicts for your assigned groups.',groups:'Groups',branches:'Branches',refresh:'Refresh',noGroups:'No groups are assigned to this account.',noBranches:'No active branches are available.',status:'Status',active:'Active',inactive:'Inactive',installation:'Installation',notEnrolled:'Not enrolled',enrollmentPending:'Enrollment pending',pendingCloud:'Pending central events',pendingConflicts:'Pending conflicts',password:'Re-enter your password for this action',invite:'Create branch enrollment',oneTime:'Copy this one-time code into the branch owner’s enrollment form.',cloudAddress:'Cloud server URL',copyCode:'Enrollment code',revoke:'Revoke installation',revokeConfirm:'Revoke this branch installation? Sync will stop until a new one is enrolled.',products:'Branch products',selectBranch:'Select a branch',selectProduct:'Select a product',basePrice:'Base price',currentPrice:'Current branch price',newPrice:'New central price (millimes)',publishPrice:'Publish price for future orders',conflicts:'Price conflicts',noConflicts:'No conflicts need review.',incoming:'Incoming branch value',current:'Current cloud value',approve:'Approve incoming value',reject:'Reject incoming value',approveConfirm:'Approve this value for the branch?',rejectConfirm:'Reject this branch event?',actionDone:'The synchronization action was recorded.',saving:'Saving…'},
 fr:{title:'Synchronisation du propriétaire de groupe',description:'Gérez l’inscription des succursales, les prix centraux et les conflits des groupes attribués.',groups:'Groupes',branches:'Succursales',refresh:'Actualiser',noGroups:'Aucun groupe n’est attribué à ce compte.',noBranches:'Aucune succursale active disponible.',status:'État',active:'Actif',inactive:'Inactif',installation:'Installation',notEnrolled:'Non inscrite',enrollmentPending:'Inscription en attente',pendingCloud:'Événements centraux en attente',pendingConflicts:'Conflits en attente',password:'Confirmez votre mot de passe pour cette action',invite:'Créer une inscription de succursale',oneTime:'Copiez ce code à usage unique dans le formulaire de la succursale.',cloudAddress:'Adresse du serveur cloud',copyCode:'Code d’inscription',revoke:'Révoquer l’installation',revokeConfirm:'Révoquer cette installation ? La synchronisation s’arrêtera jusqu’à une nouvelle inscription.',products:'Produits de la succursale',selectBranch:'Choisir une succursale',selectProduct:'Choisir un produit',basePrice:'Prix de base',currentPrice:'Prix actuel de la succursale',newPrice:'Nouveau prix central (millimes)',publishPrice:'Publier le prix pour les prochaines commandes',conflicts:'Conflits de prix',noConflicts:'Aucun conflit à examiner.',incoming:'Valeur reçue de la succursale',current:'Valeur actuelle du cloud',approve:'Approuver la valeur reçue',reject:'Rejeter l’événement',approveConfirm:'Approuver cette valeur pour la succursale ?',rejectConfirm:'Rejeter cet événement ?',actionDone:'Action de synchronisation enregistrée.',saving:'Enregistrement…'},
 ar:{title:'مزامنة مالك المجموعة',description:'إدارة تسجيل الفروع والأسعار المركزية والتعارضات للمجموعات المسندة.',groups:'المجموعات',branches:'الفروع',refresh:'تحديث',noGroups:'لا توجد مجموعة مسندة لهذا الحساب.',noBranches:'لا توجد فروع نشطة.',status:'الحالة',active:'نشط',inactive:'غير نشط',installation:'التثبيت',notEnrolled:'غير مسجل',enrollmentPending:'التسجيل قيد الانتظار',pendingCloud:'أحداث مركزية معلقة',pendingConflicts:'تعارضات معلقة',password:'أعد إدخال كلمة المرور لهذا الإجراء',invite:'إنشاء تسجيل فرع',oneTime:'انسخ الرمز لمرة واحدة إلى نموذج تسجيل مالك الفرع.',cloudAddress:'عنوان خادم السحابة',copyCode:'رمز التسجيل',revoke:'إلغاء التثبيت',revokeConfirm:'إلغاء تثبيت هذا الفرع؟ ستتوقف المزامنة حتى تسجيل تثبيت جديد.',products:'منتجات الفرع',selectBranch:'اختر فرعاً',selectProduct:'اختر منتجاً',basePrice:'السعر الأساسي',currentPrice:'سعر الفرع الحالي',newPrice:'السعر المركزي الجديد (بالمليم)',publishPrice:'نشر السعر للطلبات المستقبلية',conflicts:'تعارضات الأسعار',noConflicts:'لا توجد تعارضات للمراجعة.',incoming:'القيمة القادمة من الفرع',current:'قيمة السحابة الحالية',approve:'اعتماد القيمة القادمة',reject:'رفض الحدث',approveConfirm:'اعتماد هذه القيمة للفرع؟',rejectConfirm:'رفض حدث الفرع؟',actionDone:'تم تسجيل إجراء المزامنة.',saving:'جارٍ الحفظ…'},
}
const financialText={
 en:{reconciliation:'Financial event reconciliation',financialEvents:'Received financial events',paymentTotal:'Payment event total',movementTotal:'Cash movement gross total',sequence:'Cloud sequence',missingSequence:'Missing sequence entries',lastFinancialReceipt:'Last financial receipt',noFinancialEvents:'No financial events have been received.',reportedSequence:'Branch-reported sequence',unreported:'No branch watermark reported',notReceived:'Events not yet received',reconciliationStatus:'Reconciliation state',inSync:'In sync',needsSync:'Events not yet received',watermarkReceived:'Last branch watermark received'},
 fr:{reconciliation:'Rapprochement des événements financiers',financialEvents:'Événements financiers reçus',paymentTotal:'Total des paiements reçus',movementTotal:'Total brut des mouvements de caisse',sequence:'Séquence cloud',missingSequence:'Événements manquants dans la séquence',lastFinancialReceipt:'Dernière réception financière',noFinancialEvents:'Aucun événement financier reçu.',reportedSequence:'Séquence annoncée par la succursale',unreported:'Aucun état de séquence reçu',notReceived:'Événements pas encore reçus',reconciliationStatus:'État du rapprochement',inSync:'Synchronisé',needsSync:'Événements pas encore reçus',watermarkReceived:'Dernier état reçu de la succursale'},
 ar:{reconciliation:'مطابقة الأحداث المالية',financialEvents:'الأحداث المالية المستلمة',paymentTotal:'إجمالي أحداث الدفع',movementTotal:'إجمالي حركات الصندوق',sequence:'تسلسل السحابة',missingSequence:'أحداث مفقودة من التسلسل',lastFinancialReceipt:'آخر استلام مالي',noFinancialEvents:'لم يتم استلام أحداث مالية.',reportedSequence:'التسلسل المعلن من الفرع',unreported:'لم يتم استلام تقرير تسلسل',notReceived:'أحداث لم تصل بعد',reconciliationStatus:'حالة المطابقة',inSync:'متزامن',needsSync:'أحداث لم تصل بعد',watermarkReceived:'آخر تقرير تسلسل من الفرع'},
}
const syncStatusText={
 en:{lastSync:'Last branch contact',neverSynced:'No branch contact recorded',stale:'Branch has not checked in recently'},
 fr:{lastSync:'Dernier contact de la succursale',neverSynced:'Aucun contact de succursale enregistré',stale:'La succursale ne s’est pas connectée récemment'},
 ar:{lastSync:'آخر اتصال بالفرع',neverSynced:'لم يتم تسجيل اتصال بالفرع',stale:'لم يتصل الفرع مؤخراً'},
}

export default function GroupOwnerSync({token}:{token:string}){
 const {locale}=useAdminLocale()
 const t=(key:string)=>text[locale][key as keyof typeof text.en]??financialText[locale][key as keyof typeof financialText.en]??syncStatusText[locale][key as keyof typeof syncStatusText.en]??text.fr[key as keyof typeof text.fr]??financialText.fr[key as keyof typeof financialText.fr]??syncStatusText.fr[key as keyof typeof syncStatusText.fr]??key
 const [groups,setGroups]=useState<Group[]>([]),[groupId,setGroupId]=useState<number|null>(null)
 const [branches,setBranches]=useState<Branch[]>([]),[branchId,setBranchId]=useState<number|null>(null)
 const [products,setProducts]=useState<Product[]>([]),[productScope,setProductScope]=useState<string|null>(null),[productId,setProductId]=useState<number|null>(null)
 const [conflicts,setConflicts]=useState<Conflict[]>([]),[password,setPassword]=useState('')
 const [financialResult,setFinancialResult]=useState<{scopeKey:string;value:FinancialReconciliation}|null>(null)
 const [newPrice,setNewPrice]=useState(''),[oneTimeCode,setOneTimeCode]=useState('')
 const [error,setError]=useState(''),[notice,setNotice]=useState(''),[busy,setBusy]=useState(false)
 const branch=branches.find(row=>row.branch_id===branchId)??null
 const financialScopeKey=groupId!==null&&branchId!==null?`${groupId}:${branchId}`:null
 const financial=financialResult?.scopeKey===financialScopeKey?financialResult.value:null
 const productScopeKey=groupId!==null&&branchId!==null?`${groupId}:${branchId}`:null
 const visibleProducts=productScope===productScopeKey?products:[]
 const product=visibleProducts.find(row=>row.id===productId)??null
 const cloudAddress=useMemo(()=>window.location.origin,[ ])

 const loadGroups=useCallback(()=>api<{groups:Group[]}>('/group-owner/groups','GET',undefined,token),[token])
 const applyGroups=useCallback((response:{groups:Group[]})=>{setGroups(response.groups);setGroupId(current=>response.groups.some(row=>row.id===current)?current:(response.groups[0]?.id??null));setError('')},[])
 const refreshGroups=useCallback(async()=>{
  try{applyGroups(await loadGroups())}
  catch(e){setError(errorText(e))}
 },[applyGroups,loadGroups])
 useEffect(()=>{
  let live=true
  loadGroups().then(response=>{if(live)applyGroups(response)}).catch(e=>{if(live)setError(errorText(e))})
  return()=>{live=false}
 },[applyGroups,loadGroups])

 const loadScope=useCallback(async()=>{
  if(groupId===null)return {branches:[] as Branch[],conflicts:[] as Conflict[]}
  const [branchResponse,conflictResponse]=await Promise.all([
   api<{branches:Branch[]}>(`/group-owner/groups/${groupId}/branches`,'GET',undefined,token),
   api<{conflicts:Conflict[]}>(`/group-owner/groups/${groupId}/sync/conflicts`,'GET',undefined,token),
  ])
  return {branches:branchResponse.branches,conflicts:conflictResponse.conflicts}
 },[groupId,token])
 const applyScope=useCallback((scope:{branches:Branch[];conflicts:Conflict[]})=>{
  setBranches(scope.branches);setConflicts(scope.conflicts)
  setBranchId(current=>scope.branches.some(row=>row.branch_id===current)?current:(scope.branches[0]?.branch_id??null))
  setError('')
 },[])
 const refreshScope=useCallback(async()=>{
  try{applyScope(await loadScope())}
  catch(e){setError(errorText(e))}
 },[applyScope,loadScope])

 useEffect(()=>{
  if(groupId===null||branchId===null)return
  const scopeKey=`${groupId}:${branchId}`
  let live=true
  api<FinancialReconciliation>(`/group-owner/groups/${groupId}/branches/${branchId}/financial-reconciliation`,'GET',undefined,token)
   .then(result=>{if(live)setFinancialResult({scopeKey,value:result})})
   .catch(e=>{if(live)setError(errorText(e))})
  return()=>{live=false}
 },[groupId,branchId,token])
 useEffect(()=>{
  let live=true
  loadScope().then(scope=>{if(live)applyScope(scope)}).catch(e=>{if(live)setError(errorText(e))})
  return()=>{live=false}
 },[applyScope,loadScope])

 useEffect(()=>{
  if(groupId===null||branchId===null)return
  let live=true
  api<{products:Product[]}>(`/group-owner/groups/${groupId}/branches/${branchId}/products`,'GET',undefined,token)
   .then(result=>{if(live){setProducts(result.products);setProductScope(`${groupId}:${branchId}`);setProductId(current=>result.products.some(row=>row.id===current)?current:(result.products[0]?.id??null))}})
   .catch(e=>{if(live)setError(errorText(e))})
  return()=>{live=false}
 },[groupId,branchId,token])

 async function act(action:()=>Promise<void>){setBusy(true);setError('');setNotice('');try{await action();setPassword('');setNotice(t('actionDone'));await refreshScope()}catch(e){setError(errorText(e))}finally{setBusy(false);setPassword('')}}
 async function enroll(){if(!branch||!password)return;setOneTimeCode('');await act(async()=>{const result=await api<{code:string}>(`/group-owner/groups/${groupId}/sync/enrollments`,'POST',{branch_id:branch.branch_id,current_password:password},token);setOneTimeCode(result.code)})}
 async function revoke(){if(!branch?.installation_uuid||!password||!window.confirm(t('revokeConfirm')))return;await act(async()=>{await api(`/group-owner/groups/${groupId}/branches/${branch.branch_id}/installations/${branch.installation_uuid}/revoke`,'POST',{current_password:password},token)})}
 async function publishPrice(){if(!branch||!product?.uuid||!password||newPrice==='')return;await act(async()=>{await api(`/group-owner/groups/${groupId}/branches/${branch.branch_id}/products/${product.uuid}/price`,'PUT',{current_password:password,expected_version:product.version,price_override_millimes:Number(newPrice),idempotency_key:secureUuidV4()},token);setNewPrice('')})}
 async function decide(conflict:Conflict,decision:'approve'|'reject'){
  const confirmation=decision==='approve'?t('approveConfirm'):t('rejectConfirm')
  if(!password||!window.confirm(confirmation))return
  await act(async()=>{await api(`/group-owner/groups/${groupId}/sync/conflicts/${conflict.event_uuid}/decision`,'POST',{current_password:password,decision,reviewed_version:conflict.current.version},token)})
 }

 return <section className="stack">
  <header className="row"><div><h2>{t('title')}</h2><p>{t('description')}</p></div><button className="secondary" disabled={busy} onClick={()=>void Promise.all([refreshGroups(),refreshScope()])}>{t('refresh')}</button></header>
  {error&&<div className="error" role="alert">{error}</div>}{notice&&<div className="success" role="status">{notice}</div>}
  {groups.length===0?<div className="panel">{t('noGroups')}</div>:<>
   <section className="panel stack"><label>{t('groups')}<select value={groupId??''} onChange={event=>setGroupId(event.target.value?Number(event.target.value):null)}>{groups.map(row=><option key={row.id} value={row.id}>{row.name}</option>)}</select></label>
    {branches.length===0?<p>{t('noBranches')}</p>:<label>{t('branches')}<select value={branchId??''} onChange={event=>setBranchId(event.target.value?Number(event.target.value):null)}>{branches.map(row=><option key={row.branch_id} value={row.branch_id}>{row.restaurant_name} · {row.branch_name}</option>)}</select></label>}
    {branch&&<div className="grid"><div className="panel"><small>{t('status')}</small><strong>{branch.active?t('active'):t('inactive')}</strong></div><div className="panel"><small>{t('installation')}</small><strong>{branch.installation_uuid??(branch.enrollment_pending?t('enrollmentPending'):t('notEnrolled'))}</strong></div><div className="panel"><small>{t('pendingCloud')}</small><strong>{branch.pending_cloud_events}</strong></div><div className="panel"><small>{t('pendingConflicts')}</small><strong>{branch.pending_conflicts}</strong></div><div className="panel"><small>{t('lastSync')}</small><strong>{branch.last_sync_at?new Date(branch.last_sync_at).toLocaleString():t('neverSynced')}</strong>{branch.sync_stale&&<p role="status">{t('stale')}</p>}</div></div>}
   </section>
   {branch&&financial&&<section className="panel stack"><h3>{t('reconciliation')}</h3>
    <div className="row"><span>{t('reconciliationStatus')}</span><strong>{financial.reconciliation_status==='in_sync'?t('inSync'):financial.reconciliation_status==='not_reported'?t('unreported'):t('needsSync')}</strong></div>
    <div className="row"><span>{t('reportedSequence')}</span><strong>{financial.reported_sequence_high_watermark??'—'}</strong></div>
    <div className="row"><span>{t('notReceived')}</span><strong>{financial.reported_sequence_not_yet_received??'—'}</strong></div>
    {financial.watermark_last_received_at&&<small>{t('watermarkReceived')}: {new Date(financial.watermark_last_received_at).toLocaleString()}</small>}
    {financial.event_count===0?<p>{t('noFinancialEvents')}</p>:<>
     <div className="row"><span>{t('financialEvents')}</span><strong>{financial.event_count}</strong></div>
     <div className="row"><span>{t('paymentTotal')} · {financial.payments.count}</span><strong>{money(financial.payments.total_millimes,locale)}</strong></div>
     <div className="row"><span>{t('movementTotal')} · {financial.cash_movements.count}</span><strong>{money(financial.cash_movements.gross_total_millimes,locale)}</strong></div>
     <div className="row"><span>{t('sequence')}</span><strong>{financial.contiguous_through}/{financial.sequence_high_watermark}</strong></div>
     <div className="row"><span>{t('missingSequence')}</span><strong>{financial.missing_sequence_count}</strong></div>
     {financial.gaps.map(gap=><small key={`${gap.from}-${gap.to}`}>{gap.from}–{gap.to}</small>)}
     {financial.last_received_at&&<small>{t('lastFinancialReceipt')}: {new Date(financial.last_received_at).toLocaleString()}</small>}
    </>}
   </section>}
   {branch&&<section className="panel stack"><h3>{t('invite')}</h3><label>{t('password')}<input type="password" autoComplete="current-password" value={password} onChange={event=>setPassword(event.target.value)}/></label><button disabled={busy||!password||Boolean(branch.installation_uuid)||branch.enrollment_pending} onClick={()=>void enroll()}>{busy?t('saving'):t('invite')}</button>
    {oneTimeCode&&<div className="notice stack"><strong>{t('oneTime')}</strong><small>{t('cloudAddress')}: <code>{cloudAddress}</code></small><label>{t('copyCode')}<input readOnly value={oneTimeCode} onFocus={event=>event.currentTarget.select()}/></label></div>}
    {branch.installation_uuid&&<button className="danger" disabled={busy||!password} onClick={()=>void revoke()}>{t('revoke')}</button>}
   </section>}
   {branch&&<section className="panel stack"><h3>{t('products')}</h3><label>{t('selectProduct')}<select value={productId??''} onChange={event=>setProductId(event.target.value?Number(event.target.value):null)}>{visibleProducts.map(row=><option key={row.id} value={row.id}>{row.name}</option>)}</select></label>{product&&<><div className="row"><span>{t('basePrice')}</span><strong>{money(product.base_price_millimes,locale)}</strong></div><div className="row"><span>{t('currentPrice')}</span><strong>{product.price_override_millimes===null?'—':money(product.price_override_millimes,locale)}</strong></div><label>{t('newPrice')}<input type="number" min="0" max="10000000" step="1" value={newPrice} onChange={event=>setNewPrice(event.target.value)}/></label><label>{t('password')}<input type="password" autoComplete="current-password" value={password} onChange={event=>setPassword(event.target.value)}/></label><button disabled={busy||!password||newPrice===''} onClick={()=>void publishPrice()}>{t('publishPrice')}</button></>}</section>}
   <section className="panel stack"><h3>{t('conflicts')}</h3>{conflicts.length===0?<p>{t('noConflicts')}</p>:conflicts.map(conflict=><article className="panel stack" key={conflict.event_uuid}><strong>{conflict.product_name} · {conflict.branch_name}</strong><small>Version {conflict.base_version} → {conflict.incoming_version}</small><div className="two"><div><strong>{t('current')}</strong><p>{conflict.current.price_override_millimes===null?'—':money(conflict.current.price_override_millimes,locale)}</p></div><div><strong>{t('incoming')}</strong><p>{conflict.incoming.price_override_millimes===null?'—':money(conflict.incoming.price_override_millimes,locale)}</p></div></div><label>{t('password')}<input type="password" autoComplete="current-password" value={password} onChange={event=>setPassword(event.target.value)}/></label><div className="row"><button disabled={busy||!password||!conflict.reviewable} onClick={()=>void decide(conflict,'approve')}>{t('approve')}</button><button className="secondary" disabled={busy||!password} onClick={()=>void decide(conflict,'reject')}>{t('reject')}</button></div></article>)}</section>
  </>}</section>
}
