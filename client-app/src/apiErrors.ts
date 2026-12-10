export type ApiErrorLocale = 'fr' | 'en' | 'ar'

export const apiErrorMessages: Record<ApiErrorLocale, Record<string, string>> = {
  fr: { serverFailure: 'Une erreur interne est survenue. Réessayez plus tard.', networkFailure: 'Impossible de joindre le serveur. Vérifiez l’état de l’opération avant de la soumettre à nouveau.' },
  en: { serverFailure: 'An internal server error occurred. Please try again later.', networkFailure: 'Could not reach the server. Check the operation status before submitting it again.' },
  ar: { serverFailure: 'حدث خطأ داخلي في الخادم. يُرجى المحاولة لاحقاً.', networkFailure: 'تعذر الاتصال بالخادم. تحقق من حالة العملية قبل إرسالها مجدداً.' },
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

export function safeApiNetworkFailureMessage(locale: string): string {
  const selected = locale === 'en' || locale === 'ar' || locale === 'fr' ? locale : 'fr'
  return apiErrorMessages[selected].networkFailure
}
