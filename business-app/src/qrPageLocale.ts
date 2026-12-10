export type BusinessLocale = 'fr' | 'en' | 'ar'

export const qrPageMessages: Record<BusinessLocale, Record<string, string>> = {
  fr: {
    pageTitle: 'RestoFlow — QR table',
    heading: 'RestoFlow · Menu',
    menuAddress: 'Adresse du menu',
    generate: 'Générer',
    print: 'Imprimer',
    invalidTable: 'Code QR de table invalide.',
    invalidAddress: 'Adresse du menu invalide.',
    drawFailure: 'Impossible de dessiner le QR code.',
    generateFailure: 'Impossible de générer le QR code.',
  },
  en: {
    pageTitle: 'RestoFlow — Table QR',
    heading: 'RestoFlow · Menu',
    menuAddress: 'Menu address',
    generate: 'Generate',
    print: 'Print',
    invalidTable: 'Invalid table QR code.',
    invalidAddress: 'Invalid menu address.',
    drawFailure: 'The QR code could not be drawn on this device.',
    generateFailure: 'Unable to generate the QR code.',
  },
  ar: {
    pageTitle: 'ريستو فلو — رمز الطاولة',
    heading: 'ريستو فلو · القائمة',
    menuAddress: 'عنوان القائمة',
    generate: 'إنشاء',
    print: 'طباعة',
    invalidTable: 'رمز QR للطاولة غير صالح.',
    invalidAddress: 'عنوان القائمة غير صالح.',
    drawFailure: 'تعذر رسم رمز QR على هذا الجهاز.',
    generateFailure: 'تعذر إنشاء رمز QR.',
  },
}

export function resolveLocale(saved: string | null | undefined, browserLanguage: string | null | undefined): BusinessLocale {
  if (saved === 'fr' || saved === 'en' || saved === 'ar') return saved
  const language = (browserLanguage || 'fr').toLowerCase()
  return language.startsWith('ar') ? 'ar' : language.startsWith('en') ? 'en' : 'fr'
}

export function detectLocale(): BusinessLocale {
  let saved: string | null = null
  try {
    saved = localStorage.getItem('restoflow-business-locale')
  } catch {
    // Keep the QR page usable when browser storage is unavailable.
  }

  const language = typeof navigator === 'undefined' ? 'fr' : navigator.language
  return resolveLocale(saved, language)
}
