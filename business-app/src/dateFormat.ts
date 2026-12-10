import type {BusinessLocale} from './qrPageLocale'

export function businessDateLocale(locale: BusinessLocale): string {
 return locale==='fr'?'fr-TN':locale==='ar'?'ar-TN':'en-GB'
}

export function formatBusinessDateTime(value: string, locale: BusinessLocale): string {
 return new Date(value).toLocaleString(businessDateLocale(locale))
}
