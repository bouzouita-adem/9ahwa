import type {BusinessLocale} from './qrPageLocale'

const copy:Record<BusinessLocale,Record<string,string>>={
 fr:{discard:'Effacer le brouillon',edit:'Informations alimentaires',close:'Fermer',help:'Saisissez uniquement les informations vérifiées par le restaurant. Laissez vide si elles sont inconnues.',food:'Informations sur le plat',allergens:'Allergènes déclarés',unknown:'Non renseigné — vérifier auprès du responsable.',save:'Enregistrer les informations',saved:'Informations enregistrées.'},
 en:{discard:'Discard draft',edit:'Food information',close:'Close',help:'Enter only information verified by the restaurant. Leave a field empty when unknown.',food:'About this item',allergens:'Declared allergens',unknown:'Not provided — confirm with the restaurant.',save:'Save information',saved:'Information saved.'},
 ar:{discard:'تجاهل المسودة',edit:'معلومات الطعام',close:'إغلاق',help:'أدخل المعلومات التي تحقق منها المطعم فقط. اترك الحقل فارغاً إذا كانت المعلومة غير معروفة.',food:'معلومات عن المنتج',allergens:'مسببات الحساسية المعلنة',unknown:'غير متوفر — يرجى التأكد من المطعم.',save:'حفظ المعلومات',saved:'تم حفظ المعلومات.'},
}

export function foodDeclarationsText(locale:BusinessLocale,key:string):string{return copy[locale][key]??copy.fr[key]??key}
