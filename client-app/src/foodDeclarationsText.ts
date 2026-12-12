import type {Locale} from './i18n'

const copy:Record<Locale,Record<string,string>>={
 fr:{title:'Informations alimentaires',food:'Informations sur le plat',allergens:'Allergènes déclarés',foodUnknown:'Informations non renseignées dans cette langue. Demandez confirmation au personnel.',allergensUnknown:'Allergènes non déclarés dans cette langue. Vérifiez auprès du personnel avant de commander.'},
 en:{title:'Food information',food:'About this item',allergens:'Declared allergens',foodUnknown:'Information is not provided in this language. Please ask staff to confirm.',allergensUnknown:'Allergens are not declared in this language. Please check with staff before ordering.'},
 ar:{title:'معلومات الطعام',food:'معلومات عن المنتج',allergens:'مسببات الحساسية المعلنة',foodUnknown:'المعلومات غير متوفرة بهذه اللغة. يرجى التأكد من الموظفين.',allergensUnknown:'لم تُذكر مسببات الحساسية بهذه اللغة. تحقق من الموظفين قبل الطلب.'},
}

export function foodDeclarationsText(locale:Locale,key:string):string{return copy[locale][key]??copy.fr[key]??key}
