export type ApiErrorLocale = 'fr' | 'en' | 'ar'

export const apiErrorMessages: Record<ApiErrorLocale, Record<string, string>> = {
  fr: { serverFailure: 'Une erreur interne est survenue. Réessayez plus tard.' },
  en: { serverFailure: 'An internal server error occurred. Please try again later.' },
  ar: { serverFailure: 'حدث خطأ داخلي في الخادم. يُرجى المحاولة لاحقاً.' },
}

export function currentApiErrorLocale(): ApiErrorLocale {
  const language = typeof document === 'undefined' ? '' : document.documentElement.lang.toLowerCase()
  return language === 'en' || language === 'ar' || language === 'fr' ? language : 'fr'
}

export function safeApiErrorMessage(status: number, detail: string, locale: string): string {
  if (status < 500 || status > 599) return detail
  const selected = locale === 'en' || locale === 'ar' || locale === 'fr' ? locale : 'fr'
  return apiErrorMessages[selected].serverFailure
}
