export type ApiErrorLocale = 'fr' | 'en' | 'ar'

export const apiErrorMessages: Record<ApiErrorLocale, Record<string, string>> = {
  fr: { serverFailure: 'Une erreur interne est survenue. Réessayez plus tard.', networkFailure: 'Impossible de joindre le serveur. Vérifiez l’état de l’opération avant de la soumettre à nouveau.', invalidCredentials: 'Identifiants invalides.', sessionExpired: 'Votre session a expiré. Reconnectez-vous pour continuer.', notAuthorized: 'Vous n’êtes pas autorisé à effectuer cette action.', restaurantDisabled: 'Restaurant désactivé.', invitationUnavailable: 'Invitation invalide ou expirée.', managerRequired: 'Invitez un manager et faites-lui activer son compte avec un PIN avant Pack 05.', productUnavailable: 'Produit indisponible.', invalidOrderTransition: 'Transition de commande invalide.', tableSessionMissing: 'Aucune session active pour cette table.', subscriptionFeatureUnavailable: 'Cette fonction n’est pas incluse dans l’abonnement attribué.' },
  en: { serverFailure: 'An internal server error occurred. Please try again later.', networkFailure: 'Could not reach the server. Check the operation status before submitting it again.', invalidCredentials: 'The email or password is incorrect.', sessionExpired: 'Your session has expired. Sign in again to continue.', notAuthorized: 'You are not authorized to perform this action.', restaurantDisabled: 'This restaurant is disabled.', invitationUnavailable: 'The invitation is invalid or has expired.', managerRequired: 'Invite a manager and have them activate their account with a PIN before enabling Pack 05.', productUnavailable: 'This product is unavailable.', invalidOrderTransition: 'This order status transition is invalid.', tableSessionMissing: 'There is no active session for this table.', subscriptionFeatureUnavailable: 'This feature is not included in the assigned subscription.' },
  ar: { serverFailure: 'حدث خطأ داخلي في الخادم. يُرجى المحاولة لاحقاً.', networkFailure: 'تعذر الاتصال بالخادم. تحقق من حالة العملية قبل إرسالها مجدداً.', invalidCredentials: 'البريد الإلكتروني أو كلمة المرور غير صحيحة.', sessionExpired: 'انتهت جلستك. سجّل الدخول مجدداً للمتابعة.', notAuthorized: 'غير مصرح لك بتنفيذ هذا الإجراء.', restaurantDisabled: 'هذا المطعم معطّل.', invitationUnavailable: 'الدعوة غير صالحة أو منتهية الصلاحية.', managerRequired: 'ادعُ مديراً واطلب منه تفعيل حسابه وإعداد رقم PIN قبل تفعيل Pack 05.', productUnavailable: 'المنتج غير متاح.', invalidOrderTransition: 'انتقال حالة الطلب غير صالح.', tableSessionMissing: 'لا توجد جلسة نشطة لهذه الطاولة.', subscriptionFeatureUnavailable: 'هذه الميزة غير مشمولة في الاشتراك المعيّن.' },
}

const knownApiDetails: Record<string, string> = {
  'Identifiants invalides.': 'invalidCredentials',
  'Unauthenticated.': 'sessionExpired',
  'This action is unauthorized.': 'notAuthorized',
  'Restaurant désactivé': 'restaurantDisabled',
  'Restaurant désactivé.': 'restaurantDisabled',
  'Invitation invalide ou expirée.': 'invitationUnavailable',
  'Invitez un manager et faites-lui activer son compte avec un PIN avant Pack 05.': 'managerRequired',
  'Produit indisponible.': 'productUnavailable',
  'Transition invalide.': 'invalidOrderTransition',
  'Aucune session active pour cette table.': 'tableSessionMissing',
  'Cette fonction n’est pas incluse dans l’abonnement attribué.': 'subscriptionFeatureUnavailable',
}

export function currentApiErrorLocale(): ApiErrorLocale {
  const language = typeof document === 'undefined' ? '' : document.documentElement.lang.toLowerCase()
  return language === 'en' || language === 'ar' || language === 'fr' ? language : 'fr'
}

export function safeApiErrorMessage(status: number, detail: string, locale: string): string {
  const selected = locale === 'en' || locale === 'ar' || locale === 'fr' ? locale : 'fr'
  if (status >= 500 && status <= 599) return apiErrorMessages[selected].serverFailure
  if (status < 400 || status > 499) return detail
  const messageKey = knownApiDetails[detail]
  return messageKey ? apiErrorMessages[selected][messageKey] : detail
}

export function safeApiNetworkFailureMessage(locale: string): string {
  const selected = locale === 'en' || locale === 'ar' || locale === 'fr' ? locale : 'fr'
  return apiErrorMessages[selected].networkFailure
}
