import assert from 'node:assert/strict'
import fs from 'node:fs'
import path from 'node:path'
import test from 'node:test'
import { createRequire, Module } from 'node:module'
import { fileURLToPath } from 'node:url'

const repositoryRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..')
const require = createRequire(path.join(repositoryRoot, 'business-app', 'package.json'))
const ts = require('typescript')
const apps = ['business-app', 'client-app', 'admin-app']
const modules = new Map()
const apiClients = new Map()
const sourceExtensions = new Set(['.html', '.js', '.jsx', '.mjs', '.ts', '.tsx'])

function collectAppSources(directory) {
  return fs.readdirSync(directory, { withFileTypes: true }).flatMap((entry) => {
    const filePath = path.join(directory, entry.name)
    if (entry.isDirectory()) {
      if (['node_modules', 'dist', '.git'].includes(entry.name)) return []
      return collectAppSources(filePath)
    }
    return entry.isFile() && sourceExtensions.has(path.extname(entry.name).toLowerCase()) ? [filePath] : []
  })
}

for (const app of apps) {
  const sourcePath = path.join(repositoryRoot, app, 'src', 'apiErrors.ts')
  const javascript = ts.transpile(fs.readFileSync(sourcePath, 'utf8'), {
    module: ts.ModuleKind.ESNext,
    target: ts.ScriptTarget.ES2023,
  })
  const imported = await import(`data:text/javascript;base64,${Buffer.from(javascript).toString('base64')}`)
  modules.set(app, imported)

  const apiPath = path.join(repositoryRoot, app, 'src', 'api.ts')
  const apiJavascript = ts.transpile(fs.readFileSync(apiPath, 'utf8'), {
    module: ts.ModuleKind.CommonJS,
    target: ts.ScriptTarget.ES2023,
  })
  const apiModule = new Module(apiPath)
  apiModule.filename = apiPath
  apiModule.paths = Module._nodeModulePaths(path.dirname(apiPath))
  const originalRequire = apiModule.require.bind(apiModule)
  apiModule.require = (specifier) => {
    if (specifier === './apiErrors') return imported
    if (specifier === './money') return { money: (amount) => amount }
    if (specifier === './secureUuid') return { secureUuidV4: () => 'test-uuid' }
    return originalRequire(specifier)
  }
  apiModule._compile(apiJavascript, apiPath)
  apiClients.set(app, apiModule.exports)
}

test('sanitizes 5xx response details to localized generic text in all apps', () => {
  const sensitiveBody = 'SQLSTATE failed; Authorization: Bearer secret-value; password=secret-value'
  for (const [app, messages] of modules) {
    const localized = messages.safeApiErrorMessage(500, sensitiveBody, 'en')
    assert.equal(localized, messages.apiErrorMessages.en.serverFailure, app)
    assert.equal(localized.includes('secret-value'), false, app)
    assert.equal(messages.safeApiErrorMessage(503, sensitiveBody, 'ar'), messages.apiErrorMessages.ar.serverFailure, app)
    assert.equal(messages.safeApiErrorMessage(599, sensitiveBody, 'fr'), messages.apiErrorMessages.fr.serverFailure, app)
    for (const locale of ['fr', 'en', 'ar']) {
      assert.equal(messages.safeApiNetworkFailureMessage(locale), messages.apiErrorMessages[locale].networkFailure, app)
    }
    assert.equal(messages.safeApiNetworkFailureMessage('unsupported'), messages.apiErrorMessages.fr.networkFailure, app)
  }
})

test('preserves specific client validation and conflict messages', () => {
  const detail = 'The amount field must be at least 1.'
  for (const [app, messages] of modules) {
    assert.equal(messages.safeApiErrorMessage(422, detail, 'en'), detail, app)
    assert.equal(messages.safeApiErrorMessage(409, 'This operation was already recorded.', 'fr'), 'This operation was already recorded.', app)
    assert.equal(messages.safeApiErrorMessage(499, detail, 'ar'), detail, app)
  }
})

test('localizes exact fixed API errors and preserves unknown 4xx detail', () => {
  const cases = [
    [422, 'Identifiants invalides.', 'invalidCredentials'],
    [401, 'Unauthenticated.', 'sessionExpired'],
    [403, 'This action is unauthorized.', 'notAuthorized'],
    [403, 'Restaurant désactivé', 'restaurantDisabled'],
    [403, 'Restaurant désactivé.', 'restaurantDisabled'],
    [404, 'Invitation invalide ou expirée.', 'invitationUnavailable'],
    [422, 'Invitez un manager et faites-lui activer son compte avec un PIN avant Pack 05.', 'managerRequired'],
    [422, 'Produit indisponible.', 'productUnavailable'],
    [409, 'Transition invalide.', 'invalidOrderTransition'],
    [409, 'Aucune session active pour cette table.', 'tableSessionMissing'],
    [403, 'Cette fonction n’est pas incluse dans l’abonnement attribué.', 'subscriptionFeatureUnavailable'],
  ]
  const baseline = modules.get('business-app').apiErrorMessages
  for (const [app, messages] of modules) {
    assert.deepEqual(messages.apiErrorMessages, baseline, app)
    for (const [status, source, key] of cases) {
      for (const locale of ['fr', 'en', 'ar']) {
        assert.equal(messages.safeApiErrorMessage(status, source, locale), messages.apiErrorMessages[locale][key], app)
      }
    }
    const unknown = 'Validation failed for custom restaurant field.'
    assert.equal(messages.safeApiErrorMessage(422, unknown, 'ar'), unknown, app)
    assert.equal(messages.safeApiErrorMessage(409, 'This operation was already recorded.', 'en'), 'This operation was already recorded.', app)
  }
})

test('API error locale dictionaries expose the same non-empty keys', () => {
  for (const [app, messages] of modules) {
    const baselineKeys = Object.keys(messages.apiErrorMessages.fr).sort()
    for (const locale of ['fr', 'en', 'ar']) {
      const localeMessages = messages.apiErrorMessages[locale]
      assert.deepEqual(Object.keys(localeMessages).sort(), baselineKeys, app)
      for (const key of baselineKeys) {
        assert.equal(typeof localeMessages[key], 'string', `${app} ${locale}.${key}`)
        assert.ok(localeMessages[key].trim().length > 0, `${app} ${locale}.${key}`)
      }
    }
  }
})

test('localized fixed API details still exist in backend source', () => {
  function collectPhpSources(directory) {
    return fs.readdirSync(directory, { withFileTypes: true }).flatMap((entry) => {
      const filePath = path.join(directory, entry.name)
      if (entry.isDirectory()) return collectPhpSources(filePath)
      return entry.isFile() && path.extname(entry.name).toLowerCase() === '.php' ? [filePath] : []
    })
  }

  function getKnownApiDetails(sourcePath) {
    const source = ts.createSourceFile(sourcePath, fs.readFileSync(sourcePath, 'utf8'), ts.ScriptTarget.Latest, true)
    let mapping
    function visit(node) {
      if (ts.isVariableDeclaration(node)
        && ts.isIdentifier(node.name)
        && node.name.text === 'knownApiDetails'
        && node.initializer
        && ts.isObjectLiteralExpression(node.initializer)) {
        mapping = node.initializer.properties
          .filter((property) => ts.isPropertyAssignment(property)
            && ts.isStringLiteral(property.name)
            && ts.isStringLiteral(property.initializer))
          .map((property) => property.name.text)
        return
      }
      if (!mapping) ts.forEachChild(node, visit)
    }
    visit(source)
    assert.ok(mapping, path.relative(repositoryRoot, sourcePath))
    return mapping
  }

  const appSources = apps.map((app) => getKnownApiDetails(path.join(repositoryRoot, app, 'src', 'apiErrors.ts')))
  for (const mappings of appSources.slice(1)) assert.deepEqual(mappings, appSources[0])

  const backendFiles = collectPhpSources(path.join(repositoryRoot, 'backend', 'app'))
  const backendSource = backendFiles.map((filePath) => fs.readFileSync(filePath, 'utf8')).join('\n')
  const frameworkMessages = new Set(['Unauthenticated.', 'This action is unauthorized.'])

  for (const detail of appSources[0]) {
    if (frameworkMessages.has(detail)) continue
    assert.ok(backendSource.includes(detail), `No backend source contains localized API detail: ${detail}`)
  }
})

test('preserves dynamic domain details and sanitizes setup failures', () => {
  const dynamicMessages = [
    [409, 'Clôture refusée : 2 commande(s) non terminée(s)'],
    [422, 'Sélection invalide pour le groupe « Boissons ».'],
  ]
  const setupFailure = 'Le plan de salle n’est pas encore installé.'

  for (const [app, messages] of modules) {
    for (const [status, detail] of dynamicMessages) {
      assert.equal(messages.safeApiErrorMessage(status, detail, 'en'), detail, app)
    }
    for (const locale of ['fr', 'en', 'ar']) {
      assert.equal(messages.safeApiErrorMessage(503, setupFailure, locale), messages.apiErrorMessages[locale].serverFailure, app)
    }
  }
})

test('localizes exact financial, reservation, and order workflow errors', () => {
  const cases = [
    [422, 'La succursale sélectionnée est inactive.', 'branchInactive'],
    [409, 'La succursale de cette table est inactive.', 'tableBranchInactive'],
    [422, 'Un produit n’est pas disponible dans cette succursale.', 'branchProductUnavailable'],
    [422, 'Le total dépasse la limite autorisée.', 'totalLimitExceeded'],
    [409, 'Numérotation de retrait indisponible.', 'pickupNumberUnavailable'],
    [409, 'Le paiement intégral est requis avant la remise au client.', 'paymentBeforeHandover'],
    [409, 'Une commande partiellement ou totalement payée ne peut pas être annulée ici. Utilisez la procédure financière autorisée.', 'paidOrderCannotCancel'],
    [409, 'Les lignes ne peuvent plus être modifiées à cette étape.', 'orderLinesLocked'],
    [409, 'Une commande déjà encaissée ne peut pas être modifiée.', 'paidOrderCannotEdit'],
    [409, 'Un article déjà préparé ne peut pas être modifié.', 'preparedItemCannotEdit'],
    [422, 'Une commande doit conserver au moins un article.', 'orderMustKeepItem'],
    [409, 'La commande doit être acceptée avant préparation.', 'orderMustBeAccepted'],
    [409, 'L’article doit être en préparation avant d’être marqué prêt.', 'itemMustBePreparing'],
    [409, 'Le paiement intégral est requis avant la préparation.', 'paymentBeforePreparation'],
    [409, 'La commande doit être acceptée avant encaissement.', 'orderMustBeAcceptedBeforePayment'],
    [422, 'Un paiement TPE ne peut pas être affecté à une caisse espèces.', 'cardPaymentCashDrawer'],
    [422, 'Montant supérieur au reste dû.', 'amountExceedsDue'],
    [422, 'Maximum de 20 caisses par établissement.', 'drawerLimitReached'],
    [422, 'Caisses source/destination incompatibles avec cette opération.', 'incompatibleDrawers'],
    [422, 'Catégorie obligatoire pour une dépense.', 'expenseCategoryRequired'],
    [422, 'Catégorie réservée aux dépenses.', 'categoryOnlyForExpenses'],
    [403, 'Approbation manager requise.', 'managerApprovalRequired'],
    [403, 'Approbation manager refusée.', 'managerApprovalDenied'],
    [404, 'Caisse introuvable ou inactive pour cet établissement.', 'drawerUnavailable'],
    [422, 'Solde théorique insuffisant dans cette caisse.', 'insufficientDrawerBalance'],
    [409, 'Une réservation existe déjà sur cette table pendant cette période.', 'reservationConflict'],
    [409, 'Cette réservation ne peut plus être annulée.', 'reservationCannotCancel'],
    [409, 'Horaire verrouillé après la première clôture.', 'scheduleLocked'],
    [422, 'Mot de passe incorrect.', 'incorrectPassword'],
    [409, 'Cette journée commerciale n’est pas terminée.', 'businessDayNotComplete'],
    [409, 'La session de table est terminée.', 'tableSessionFinished'],
    [409, 'Une session a expiré; aucune table n’a été modifiée.', 'expiredSessionNoTableChange'],
    [409, 'La table de destination est réservée pendant cette session.', 'destinationTableReserved'],
    [409, 'Identifiant de requête utilisé pour une autre opération.', 'requestIdConflict'],
    [409, 'Identifiant de requête déjà utilisé avec un autre comptage.', 'countRequestIdConflict'],
    [409, 'Journée déjà clôturée.', 'dayAlreadyClosed'],
    [422, 'Un comptage est requis pour chaque caisse, sans caisse supplémentaire.', 'cashCountRequired'],
    [422, 'Un produit est indisponible ou n’appartient pas à ce restaurant.', 'productUnavailable'],
    [403, 'La succursale est inactive.', 'branchInactiveGeneric'],
    [422, 'Aucun changement fourni.', 'floorPlanNoChanges'],
    [422, 'Indiquez les deux coordonnées ou aucune.', 'floorPlanCoordinatesPair'],
    [422, 'Une position doit appartenir à une zone.', 'floorPlanRequiresZone'],
    [409, 'Fermez la session avant de modifier le plan.', 'floorPlanSessionOpen'],
    [422, 'La zone et la table doivent appartenir au même périmètre de succursale.', 'floorPlanBranchMismatch'],
    [409, 'Cet emplacement est déjà occupé dans la zone.', 'floorPlanPositionOccupied'],
    [409, 'Une succursale utilisée ne peut pas être désactivée; préservez son historique et ses tables.', 'branchCannotDeactivate'],
    [409, 'Traitez la file d’impression avant de désactiver la succursale.', 'branchPrintQueueNotEmpty'],
    [422, 'Un routage de poste ne nécessite pas d’identifiant.', 'printerStationRouteNoId'],
    [422, 'Un produit ou une catégorie doit être sélectionné.', 'printerRouteSelectionRequired'],
    [422, 'Le poste du produit et celui de la règle doivent correspondre.', 'printerProductStationMismatch'],
    [422, 'La catégorie ne contient aucun produit pour ce poste.', 'printerCategoryHasNoStationProducts'],
    [422, 'Choisissez une imprimante active compatible avec le même établissement, poste et périmètre.', 'printerUnavailableForScope'],
    [409, 'Seuls les tickets bloqués ou en échec peuvent être relancés.', 'printerJobNotRetryable'],
    [422, 'Sélectionnez une imprimante active.', 'activePrinterRequired'],
    [422, 'L’imprimante doit appartenir au même poste et périmètre.', 'printerScopeMismatch'],
    [403, 'Réauthentification propriétaire invalide.', 'ownerReauthenticationInvalid'],
    [422, 'Cette adresse appartient déjà à un compte actif ou à un autre rôle.', 'managerEmailUnavailable'],
    [403, 'Vous pourrez donner votre avis après le service de la commande.', 'feedbackAfterService'],
    [409, 'Un avis a déjà été enregistré pour cette commande.', 'feedbackAlreadyRecorded'],
    [422, 'Les fonctions doivent être fournies sous forme de liste.', 'featureFlagsMustBeList'],
    [422, 'Une clé de fonction est inconnue.', 'featureFlagUnknown'],
    [422, 'Chaque fonction doit être activée ou désactivée.', 'featureFlagBooleanRequired'],
    [422, 'La période de rapport doit être valide et ne pas dépasser 366 jours.', 'reportPeriodInvalid'],
    [422, 'Un abonnement actif exige un plan et une période cohérente.', 'activeSubscriptionInvalid'],
    [422, 'Une résiliation doit conserver sa date de fin de période.', 'cancellationPeriodRequired'],
    [409, 'Cette clé de requête a déjà été utilisée pour une autre modification.', 'subscriptionRequestConflict'],
    [422, 'Un nouveau contrat ne peut pas être attribué à un plan désactivé.', 'inactivePlanAssignment'],
    [422, 'Plan introuvable.', 'planNotFound'],
    [422, 'Le mot de passe ne peut pas être utilisé avec la configuration actuelle.', 'passwordPolicyRejected'],
    [422, 'Le nouveau mot de passe ne peut pas être utilisé avec la configuration actuelle.', 'passwordPolicyRejected'],
    [422, 'Les managers doivent être intégrés par invitation sécurisée.', 'secureManagerInvitationRequired'],
    [422, 'Mot de passe propriétaire incorrect.', 'incorrectPassword'],
    [409, 'Transition non autorisée.', 'orderTransitionUnauthorized'],
    [409, 'Demande déjà transmise.', 'serviceRequestAlreadySubmitted'],
    [409, 'Cette clé de paiement appartient à une autre table.', 'paymentKeyOtherTable'],
    [422, 'Écart constaté : indiquer un motif (10 caractères minimum).', 'closingVarianceReasonRequired'],
    [422, 'Le maximum doit être supérieur ou égal au minimum.', 'optionMaximumBelowMinimum'],
    [422, 'Un groupe à choix unique autorise au plus une option.', 'singleChoiceOptionLimit'],
    [422, 'Le minimum doit être inférieur ou égal au nombre d’options disponibles dans le groupe.', 'optionMinimumExceedsAvailable'],
    [409, 'Cet article est déjà importé dans la carte du restaurant.', 'productAlreadyInMenu'],
    [409, 'Impossible de retirer la dernière option requise de ce groupe.', 'requiredOptionCannotBeRemoved'],
    [409, 'Cette table est réservée pendant les quatre prochaines heures.', 'tableReservedSoon'],
    [409, 'Addition non réglée.', 'unsettledBill'],
    [422, 'Session fermée ou PIN incorrect.', 'tableSessionOrPinInvalid'],
    [409, 'Cette clé de commande a déjà été utilisée avec un autre panier.', 'takeawayRequestConflict'],
    [403, 'L’abonnement doit être actif pour utiliser cette fonction.', 'subscriptionNotActive'],
    [403, 'La période d’essai est terminée.', 'trialExpired'],
    [403, 'La période de licence n’a pas encore commencé.', 'licensePeriodNotStarted'],
    [403, 'La période de licence est terminée.', 'licensePeriodEnded'],
    [422, 'Une option est indisponible ou ne correspond pas au produit sélectionné.', 'optionUnavailableForProduct'],
    [422, 'Le groupe de cette option ne correspond pas au produit sélectionné.', 'optionGroupProductMismatch'],
    [404, 'Article central indisponible.', 'centralProductUnavailable'],
    [409, 'Fermez la session avant de changer de succursale.', 'closeSessionBeforeBranchChange'],
    [409, 'Fermez d’abord la session existante.', 'closeExistingSessionFirst'],
    [409, 'Commandes en cours.', 'ordersStillInProgress'],
    [409, 'Commandes non servies : encaissement impossible.', 'unservedOrdersCannotBePaid'],
    [422, 'Choisissez deux tables différentes.', 'differentTablesRequired'],
    [409, 'Cette clé de demande a déjà été utilisée pour une autre opération.', 'tableOperationRequestConflict'],
    [409, 'Cette session a changé depuis l’opération initiale; le PIN précédent n’est plus valable.', 'tableSessionChanged'],
    [409, 'Les tables doivent appartenir à la même succursale.', 'tablesMustShareBranch'],
    [409, 'La zone de cette table est inactive ou incompatible avec sa succursale.', 'tableZoneBranchMismatch'],
    [409, 'La table de destination est déjà occupée ou contient une session incohérente.', 'destinationSessionConflict'],
    [409, 'Les deux sessions ont une clé de commande en conflit; aucune table n’a été modifiée.', 'mergedOrderKeyConflict'],
    [409, 'Le solde de cette session est incohérent; aucune table n’a été modifiée.', 'inconsistentSessionBalance'],
    [409, 'Les tables doivent avoir une session active et cohérente.', 'activeTableSessionRequired'],
    [422, 'La réservation doit commencer dans le futur et finir après son début.', 'reservationTimeInvalid'],
    [409, 'La succursale de cette table a changé; réessayez.', 'reservationBranchChanged'],
    [409, 'Cette clé de demande a déjà été utilisée avec d’autres données.', 'reservationRequestConflict'],
    [409, 'Fermez la session active avant de réserver cette table.', 'closeSessionBeforeReservation'],
    [409, 'La table a une session active pendant cette période.', 'tableSessionConflictsWithReservation'],
  ]

  for (const [app, messages] of modules) {
    for (const [status, source, key] of cases) {
      for (const locale of ['fr', 'en', 'ar']) {
        assert.equal(typeof messages.apiErrorMessages[locale][key], 'string', `${app} ${locale}.${key}`)
        assert.equal(messages.safeApiErrorMessage(status, source, locale), messages.apiErrorMessages[locale][key], app)
      }
      assert.equal(messages.safeApiErrorMessage(status, `${source} Additional context.`, 'en'), `${source} Additional context.`, app)
    }
  }
})

test('uses the active document locale and falls back safely', () => {
  const previous = Object.getOwnPropertyDescriptor(globalThis, 'document')
  try {
    Object.defineProperty(globalThis, 'document', { configurable: true, value: { documentElement: { lang: 'ar' } } })
    for (const [app, messages] of modules) assert.equal(messages.currentApiErrorLocale(), 'ar', app)

    Object.defineProperty(globalThis, 'document', { configurable: true, value: { documentElement: { lang: 'de' } } })
    for (const [app, messages] of modules) assert.equal(messages.currentApiErrorLocale(), 'fr', app)
  } finally {
    if (previous) Object.defineProperty(globalThis, 'document', previous)
    else delete globalThis.document
  }
})

test('does not parse 5xx response bodies in any frontend API client', async () => {
  const previousFetch = globalThis.fetch
  const previousWindow = globalThis.window
  const previousDocument = Object.getOwnPropertyDescriptor(globalThis, 'document')
  try {
    Object.defineProperty(globalThis, 'document', { configurable: true, value: { documentElement: { lang: 'en' } } })
    globalThis.window = { setTimeout, clearTimeout }

    for (const [app, client] of apiClients) {
      let bodyRead = false
      globalThis.fetch = async () => ({
        ok: false,
        status: 500,
        json: async () => {
          bodyRead = true
          throw new Error('This body must not be read')
        },
      })

      await assert.rejects(client.api('/failure'), (error) => {
        assert.equal(error.message, modules.get(app).apiErrorMessages.en.serverFailure, app)
        assert.equal(bodyRead, false, app)
        if (error.status !== undefined) assert.equal(error.status, 500, app)
        return true
      })
    }
  } finally {
    globalThis.fetch = previousFetch
    if (previousWindow === undefined) delete globalThis.window
    else globalThis.window = previousWindow
    if (previousDocument) Object.defineProperty(globalThis, 'document', previousDocument)
    else delete globalThis.document
  }
})

test('preserves parsed 4xx validation details in any frontend API client', async () => {
  const previousFetch = globalThis.fetch
  const previousWindow = globalThis.window
  const previousDocument = Object.getOwnPropertyDescriptor(globalThis, 'document')
  try {
    Object.defineProperty(globalThis, 'document', { configurable: true, value: { documentElement: { lang: 'en' } } })
    globalThis.window = { setTimeout, clearTimeout }

    for (const [app, client] of apiClients) {
      let bodyRead = false
      globalThis.fetch = async () => ({
        ok: false,
        status: 422,
        json: async () => {
          bodyRead = true
          return { message: 'Validation failed.', errors: { amount: ['Amount must be positive.'] } }
        },
      })

      await assert.rejects(client.api('/validation'), (error) => {
        assert.equal(error.message, 'Amount must be positive.', app)
        assert.equal(bodyRead, true, app)
        if (error.status !== undefined) assert.equal(error.status, 422, app)
        return true
      })
    }
  } finally {
    globalThis.fetch = previousFetch
    if (previousWindow === undefined) delete globalThis.window
    else globalThis.window = previousWindow
    if (previousDocument) Object.defineProperty(globalThis, 'document', previousDocument)
    else delete globalThis.document
  }
})

test('API clients localize known fixed 4xx messages without discarding unknown detail', async () => {
  const previousFetch = globalThis.fetch
  const previousWindow = globalThis.window
  const previousDocument = Object.getOwnPropertyDescriptor(globalThis, 'document')
  try {
    Object.defineProperty(globalThis, 'document', { configurable: true, value: { documentElement: { lang: 'en' } } })
    globalThis.window = { setTimeout, clearTimeout }

    for (const [app, client] of apiClients) {
      globalThis.fetch = async () => ({
        ok: false,
        status: 422,
        json: async () => ({ errors: { email: ['Identifiants invalides.'] } }),
      })
      await assert.rejects(client.api('/login'), (error) => {
        assert.equal(error.message, modules.get(app).apiErrorMessages.en.invalidCredentials, app)
        return true
      })

      const unknown = 'A custom tenant validation message.'
      globalThis.fetch = async () => ({
        ok: false,
        status: 422,
        json: async () => ({ errors: { custom: [unknown] } }),
      })
      await assert.rejects(client.api('/validation'), (error) => {
        assert.equal(error.message, unknown, app)
        return true
      })
    }
  } finally {
    globalThis.fetch = previousFetch
    if (previousWindow === undefined) delete globalThis.window
    else globalThis.window = previousWindow
    if (previousDocument) Object.defineProperty(globalThis, 'document', previousDocument)
    else delete globalThis.document
  }
})

test('normalizes fetch transport failures without exposing browser error text', async () => {
  const previousFetch = globalThis.fetch
  const previousWindow = globalThis.window
  const previousDocument = Object.getOwnPropertyDescriptor(globalThis, 'document')
  try {
    Object.defineProperty(globalThis, 'document', { configurable: true, value: { documentElement: { lang: 'en' } } })
    globalThis.window = { setTimeout, clearTimeout }
    globalThis.fetch = async () => { throw new TypeError('Failed to fetch; secret-token-value') }

    for (const [app, client] of apiClients) {
      await assert.rejects(client.api('/unreachable'), (error) => {
        assert.equal(error.message.includes('secret-token-value'), false, app)
        if (app === 'client-app') {
          assert.equal(error.message, 'request-network-failure', app)
          assert.equal(error.status, 0, app)
          assert.equal(modules.get(app).apiErrorMessages.en.networkFailure.includes('secret-token-value'), false, app)
        } else {
          assert.equal(error.message, modules.get(app).apiErrorMessages.en.networkFailure, app)
        }
        return true
      })
    }
  } finally {
    globalThis.fetch = previousFetch
    if (previousWindow === undefined) delete globalThis.window
    else globalThis.window = previousWindow
    if (previousDocument) Object.defineProperty(globalThis, 'document', previousDocument)
    else delete globalThis.document
  }
})

test('keeps API fetches behind shared clients except read-only health probes', () => {
  const actual = []
  for (const app of apps) {
    const appRoot = path.join(repositoryRoot, app)
    const files = [
      ...collectAppSources(path.join(appRoot, 'src')),
      ...collectAppSources(path.join(appRoot, 'public')),
      ...['index.html', 'qr.html'].map((entry) => path.join(appRoot, entry)).filter((entry) => fs.existsSync(entry)),
    ]
    for (const filePath of files) {
      if (/\bfetch\s*\(/.test(fs.readFileSync(filePath, 'utf8'))) {
        actual.push(path.relative(repositoryRoot, filePath).split(path.sep).join('/'))
      }
    }
  }

  const expected = [
    'admin-app/src/api.ts',
    'business-app/src/ConnectionStatus.tsx',
    'business-app/src/api.ts',
    'client-app/src/ConnectionStatus.tsx',
    'client-app/src/api.ts',
  ]
  assert.deepEqual(actual.sort(), expected.sort())

  for (const relativePath of ['business-app/src/ConnectionStatus.tsx', 'client-app/src/ConnectionStatus.tsx']) {
    const source = fs.readFileSync(path.join(repositoryRoot, relativePath), 'utf8')
    assert.match(source, /fetch\(['"]\/api\/health['"]/, relativePath)
    assert.match(source, /response\.ok\s*\?\s*await\s+response\.json\(\)/, relativePath)
    assert.doesNotMatch(source, /Authorization\s*:/, relativePath)
  }
})
