const locales = ['fr', 'en', 'ar']

function unwrap(node, ts) {
  while (
    node && (
      ts.isAsExpression(node)
      || ts.isSatisfiesExpression(node)
      || ts.isParenthesizedExpression(node)
      || ts.isTypeAssertionExpression(node)
    )
  ) {
    node = node.expression
  }
  return node
}

function propertyName(property, ts) {
  const name = property.name
  if (name && (ts.isIdentifier(name) || ts.isStringLiteral(name) || ts.isNumericLiteral(name))) {
    return name.text
  }
  return null
}

function objectProperties(node, ts) {
  node = unwrap(node, ts)
  if (!node || !ts.isObjectLiteralExpression(node)) return null

  const properties = new Map()
  for (const property of node.properties) {
    if (!ts.isPropertyAssignment(property)) {
      return { error: 'contains a spread or non-literal property' }
    }
    const key = propertyName(property, ts)
    if (key === null) return { error: 'contains a computed property' }
    properties.set(key, unwrap(property.initializer, ts))
  }
  return { properties }
}

function literalText(node, ts) {
  if (!node) return null
  if (ts.isStringLiteral(node) || ts.isNoSubstitutionTemplateLiteral(node)) return node.text
  return null
}

function placeholders(value) {
  return [...new Set([...value.matchAll(/\{(\w+)\}/g)].map(match => match[1]))].sort()
}

export function inspectLocaleSource(sourcePath, sourceText, ts) {
  const source = ts.createSourceFile(
    sourcePath,
    sourceText,
    ts.ScriptTarget.Latest,
    true,
    sourcePath.endsWith('.tsx') ? ts.ScriptKind.TSX : ts.ScriptKind.TS,
  )
  const failures = []

  if (source.parseDiagnostics.length) {
    for (const diagnostic of source.parseDiagnostics) {
      const { line, character } = source.getLineAndCharacterOfPosition(diagnostic.start ?? 0)
      const message = ts.flattenDiagnosticMessageText(diagnostic.messageText, '\n')
      failures.push(`Could not parse ${sourcePath}:${line + 1}:${character + 1} ${message}`)
    }
    return { dictionaryNames: [], failures }
  }

  const dictionaries = []
  function visit(node) {
    if (
      ts.isVariableDeclaration(node)
      && ts.isIdentifier(node.name)
      && /messages$/i.test(node.name.text)
    ) {
      const candidate = objectProperties(node.initializer, ts)
      if (!candidate?.properties) {
        failures.push(`${node.name.text} ${candidate?.error ?? 'is not a literal locale object'}`)
      } else {
        const missingLocales = locales.filter(locale => !candidate.properties.has(locale))
        if (missingLocales.length) {
          failures.push(`${node.name.text} is missing locale dictionaries: ${missingLocales.join(', ')}`)
        } else {
          dictionaries.push({ name: node.name.text, locales: candidate.properties })
        }
      }
    }
    ts.forEachChild(node, visit)
  }
  visit(source)

  if (!dictionaries.length && !failures.length) {
    failures.push(`No French/English/Arabic message dictionaries found in ${sourcePath}.`)
  }

  for (const dictionary of dictionaries) {
    const localeValues = new Map()
    let parseFailure = false

    for (const locale of locales) {
      const parsed = objectProperties(dictionary.locales.get(locale), ts)
      if (!parsed?.properties) {
        failures.push(`${dictionary.name}.${locale} ${parsed?.error ?? 'is not a literal message object'}`)
        parseFailure = true
        continue
      }
      localeValues.set(locale, parsed.properties)
    }
    if (parseFailure) continue

    const allKeys = new Set(locales.flatMap(locale => [...localeValues.get(locale).keys()]))
    for (const locale of locales) {
      const missing = [...allKeys].filter(key => !localeValues.get(locale).has(key)).sort()
      if (missing.length) failures.push(`${dictionary.name}.${locale} is missing: ${missing.join(', ')}`)
    }

    for (const key of allKeys) {
      const localizedText = locales.map(locale => literalText(localeValues.get(locale).get(key), ts))
      if (localizedText.some(value => value === null)) continue
      const expected = placeholders(localizedText[0])
      const mismatches = locales.filter((_locale, index) => JSON.stringify(placeholders(localizedText[index])) !== JSON.stringify(expected))
      if (mismatches.length) {
        const descriptions = locales.map((locale, index) => `${locale}: {${placeholders(localizedText[index]).join(', ')}}`)
        failures.push(`${dictionary.name}.${key} placeholder names differ (${descriptions.join('; ')})`)
      }
    }
  }

  return { dictionaryNames: dictionaries.map(({ name }) => name), failures }
}
