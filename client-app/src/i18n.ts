export type Locale='fr'|'en'|'ar'
export type MessageKey=keyof typeof messages.fr
type Values=Record<string,string|number>

const messages={
  fr:{
  client:'RestoFlow · Client',welcome:'À table !',scan:'Scannez le QR Code de votre table pour ouvrir votre menu.',qrCode:'Code de table (test)',openMenu:'Ouvrir le menu',menu:'Menu',loading:'Chargement…',back:'Retour',ourMenu:'Notre carte',heroTitle:'Un moment à savourer.',orderIntro:'Commandez simplement depuis votre table.',contentLanguageNotice:'Les noms et descriptions des produits sont affichés dans la langue saisie par le restaurant.',askStaffOpen:'Demandez au personnel d’ouvrir votre table.',refresh:'Actualiser',all:'Tous',discover:'À découvrir',prepared:'Préparé à la commande',singleChoice:'choix unique',multipleChoices:'choix multiples',minimum:'min.',maximum:'max.',none:'Aucun',freeExtras:'Suppléments libres (facultatifs)',help:'Besoin d’aide ?',pin:'Code PIN de votre table',pinSix:'PIN 6 chiffres',callWaiter:'Appeler le serveur',requestBill:'Demander l’addition',waiterNotified:'Serveur prévenu.',billRequested:'Demande d’addition envoyée.',tracking:'Suivi de commande',orderNumber:'Commande #{id}',trackingRefresh:'Actualisation toutes les 5 secondes. Gardez cette page ouverte.',cart:'Mon panier · {count}',temporaryPin:'PIN temporaire fourni par le personnel',sending:'Envoi…',confirmOrder:'Confirmer la commande',chooseMin:'Choisissez au moins {count} option(s) dans « {group} ».',chooseMax:'Choisissez au plus {count} option(s) dans « {group} ».',chooseSingle:'Choisissez une seule option dans « {group} ».',language:'Langue',french:'Français',english:'English',arabic:'العربية',pending:'En attente',accepted:'Acceptée',preparing:'En préparation',ready:'Prête',served:'Servie',rejected:'Refusée',addOne:'Ajouter {product}',removeOne:'Retirer un {product}',connectionAvailable:'Serveur local disponible · les opérations restent enregistrées par le serveur.',connectionDeviceOffline:'Appareil hors réseau · aucune commande n’est mise en attente hors ligne.',connectionUnavailable:'Serveur RestoFlow indisponible · vérifiez le statut avant de réessayer une commande.',connectionChecking:'Vérification du serveur local…',
 },
  en:{
  client:'RestoFlow · Customer',welcome:'Welcome!',scan:'Scan your table QR code to open the menu.',qrCode:'Table code (test)',openMenu:'Open menu',menu:'Menu',loading:'Loading…',back:'Back',ourMenu:'Our menu',heroTitle:'A moment to enjoy.',orderIntro:'Order easily from your table.',contentLanguageNotice:'Product names and descriptions appear in the language entered by the restaurant.',askStaffOpen:'Ask the staff to open your table.',refresh:'Refresh',all:'All',discover:'Featured',prepared:'Made to order',singleChoice:'choose one',multipleChoices:'choose multiple',minimum:'min.',maximum:'max.',none:'None',freeExtras:'Optional extras',help:'Need assistance?',pin:'Table PIN',pinSix:'6-digit PIN',callWaiter:'Call the server',requestBill:'Request the bill',waiterNotified:'The server has been notified.',billRequested:'Bill request sent.',tracking:'Order tracking',orderNumber:'Order #{id}',trackingRefresh:'Updates every 5 seconds. Keep this page open.',cart:'My cart · {count}',temporaryPin:'Temporary PIN provided by staff',sending:'Sending…',confirmOrder:'Place order',chooseMin:'Choose at least {count} option(s) in “{group}”.',chooseMax:'Choose at most {count} option(s) in “{group}”.',chooseSingle:'Choose only one option in “{group}”.',language:'Language',french:'Français',english:'English',arabic:'العربية',pending:'Pending',accepted:'Accepted',preparing:'Preparing',ready:'Ready',served:'Served',rejected:'Rejected',addOne:'Add {product}',removeOne:'Remove one {product}',connectionAvailable:'Local server is available · operations are still recorded by the server.',connectionDeviceOffline:'Device is offline · orders are not queued for offline submission.',connectionUnavailable:'RestoFlow is unavailable · check the order status before trying again.',connectionChecking:'Checking the local server…',
 },
  ar:{
  client:'ريستو فلو · الزبون',welcome:'أهلاً وسهلاً!',scan:'امسح رمز الطاولة لفتح قائمة الطعام.',qrCode:'رمز الطاولة (للاختبار)',openMenu:'افتح القائمة',menu:'القائمة',loading:'جارٍ التحميل…',back:'رجوع',ourMenu:'قائمتنا',heroTitle:'لحظة لذيذة.',orderIntro:'اطلب بسهولة من طاولتك.',contentLanguageNotice:'تُعرض أسماء المنتجات وأوصافها باللغة التي أدخلها المطعم.',askStaffOpen:'اطلب من الموظفين فتح الطاولة.',refresh:'تحديث',all:'الكل',discover:'اكتشف',prepared:'يُحضّر عند الطلب',singleChoice:'اختر واحداً',multipleChoices:'اختر عدة خيارات',minimum:'الحد الأدنى',maximum:'الحد الأقصى',none:'بدون',freeExtras:'إضافات اختيارية',help:'هل تحتاج إلى مساعدة؟',pin:'رمز الطاولة السري',pinSix:'رمز من 6 أرقام',callWaiter:'استدعاء النادل',requestBill:'طلب الفاتورة',waiterNotified:'تم إشعار النادل.',billRequested:'تم إرسال طلب الفاتورة.',tracking:'متابعة الطلب',orderNumber:'الطلب رقم {id}',trackingRefresh:'يتم التحديث كل 5 ثوانٍ. اترك هذه الصفحة مفتوحة.',cart:'سلتي · {count}',temporaryPin:'الرمز المؤقت الذي قدمه الموظف',sending:'جارٍ الإرسال…',confirmOrder:'تأكيد الطلب',chooseMin:'اختر {count} خياراً على الأقل في «{group}».',chooseMax:'اختر {count} خيارات كحد أقصى في «{group}».',chooseSingle:'اختر خياراً واحداً فقط في «{group}».',language:'اللغة',french:'Français',english:'English',arabic:'العربية',pending:'قيد الانتظار',accepted:'تم القبول',preparing:'قيد التحضير',ready:'جاهز',served:'تم التقديم',rejected:'مرفوض',addOne:'إضافة {product}',removeOne:'إزالة {product}',connectionAvailable:'الخادم المحلي متاح · يسجل الخادم العمليات كالمعتاد.',connectionDeviceOffline:'الجهاز غير متصل · لا توضع الطلبات في قائمة إرسال دون اتصال.',connectionUnavailable:'خدمة ريستو فلو غير متاحة · تحقق من حالة الطلب قبل إعادة المحاولة.',connectionChecking:'جارٍ التحقق من الخادم المحلي…',
 },
} satisfies Record<Locale,Record<string,string>>

const feedbackMessages:Record<Locale,Record<string,string>>={
 fr:{feedbackTitle:'Votre avis',feedbackPrompt:'Comment s’est passée votre visite ?',ratingLabel:'Note {rating} sur 5',feedbackSend:'Envoyer la note',feedbackThanks:'Merci pour votre avis.'},
 en:{feedbackTitle:'Your feedback',feedbackPrompt:'How was your visit?',ratingLabel:'Rate {rating} out of 5',feedbackSend:'Send rating',feedbackThanks:'Thank you for your feedback.'},
 ar:{feedbackTitle:'رأيك يهمنا',feedbackPrompt:'كيف كانت زيارتك؟',ratingLabel:'التقييم {rating} من 5',feedbackSend:'إرسال التقييم',feedbackThanks:'شكراً على رأيك.'},
}

export function translate(locale:Locale,key:string,values:Values={}):string{
 const localized=messages[locale] as Record<string,string>
 const fallback=messages.fr as Record<string,string>
 const template=localized[key]??feedbackMessages[locale][key]??fallback[key]??key
 return template.replace(/\{(\w+)\}/g,(_match:string,name:string)=>String(values[name]??''))
}

export function initialLocale():Locale{
 try{
  const saved=localStorage.getItem('restoflow-client-locale')
  if(saved==='fr'||saved==='en'||saved==='ar')return saved
 }catch{/* Browser storage may be unavailable; use the browser language. */}
 const language=typeof navigator==='undefined'?'fr':navigator.language.toLowerCase()
 return language.startsWith('ar')?'ar':language.startsWith('en')?'en':'fr'
}
