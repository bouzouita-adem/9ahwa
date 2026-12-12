import type {BusinessLocale} from './qrPageLocale'

const messages:Record<BusinessLocale,Record<string,string>>={
 fr:{title:'Alertes de service',visualOn:'Alertes visuelles activées',visualOff:'Activer les alertes visuelles',soundOn:'Son activé',soundOff:'Activer le son',newItems:'Nouvelle activité de service : {count}',newOrder:'nouvelle commande',newRequest:'nouvelle demande client'},
 en:{title:'Service alerts',visualOn:'Visual alerts are on',visualOff:'Turn on visual alerts',soundOn:'Sound is on',soundOff:'Turn on sound',newItems:'New service activity: {count}',newOrder:'new order',newRequest:'new customer request'},
 ar:{title:'تنبيهات الخدمة',visualOn:'التنبيهات المرئية مفعّلة',visualOff:'تفعيل التنبيهات المرئية',soundOn:'الصوت مفعّل',soundOff:'تفعيل الصوت',newItems:'نشاط خدمة جديد: {count}',newOrder:'طلب جديد',newRequest:'طلب عميل جديد'},
}

export function operationsAlertText(locale:BusinessLocale,key:string,values:Record<string,string|number>={}):string{
 const template=messages[locale][key]??messages.fr[key]??key
 return template.replace(/\{(\w+)\}/g,(_match,name:string)=>String(values[name]??''))
}
