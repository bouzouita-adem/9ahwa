export type MoneyLocale='fr'|'en'|'ar'

const intlLocales:Record<MoneyLocale,string>={fr:'fr-TN',en:'en-TN',ar:'ar-TN'}

export function money(amountMillimes:number,locale:MoneyLocale='fr'):string{
 const amount=new Intl.NumberFormat(intlLocales[locale],{minimumFractionDigits:3,maximumFractionDigits:3}).format(amountMillimes/1000)
 return `${amount} DT`
}
