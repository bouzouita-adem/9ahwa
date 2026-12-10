import fs from 'node:fs'
import path from 'node:path'
import { createRequire } from 'node:module'
import { fileURLToPath } from 'node:url'

const appName = process.argv[2]
const appSources = {
  'business-app': 'src/i18n.tsx',
  'client-app': 'src/i18n.ts',
  'admin-app': 'src/admin-locale.ts',
}

if (!Object.hasOwn(appSources, appName)) {
  console.error('Usage: node scripts/verify-locale-key-parity.mjs <business-app|client-app|admin-app>')
  process.exit(2)
}

const repositoryRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..')
const appRoot = path.join(repositoryRoot, appName)
const sourcePath = path.join(appRoot, appSources[appName])
const require = createRequire(path.join(appRoot, 'package.json'))
const ts = require('typescript')
const localeNames = ['fr', 'en', 'ar']
const source = ts.createSourceFile(
  sourcePath,
  fs.readFileSync(sourcePath, 'utf8'),
  ts.ScriptTarget.Latest,
  true,
  sourcePath.endsWith('.tsx') ? ts.ScriptKind.TSX : ts.ScriptKind.TS,
)
if (source.parseDiagnostics.length) {
  const diagnostics = source.parseDiagnostics.map(diagnostic => {
    const { line, character } = source.getLineAndCharacterOfPosition(diagnostic.start ?? 0)
    return `${line + 1}:${character + 1} ${ts.flattenDiagnosticMessageText(diagnostic.messageText, '\n')}`
  })
  console.error(`Could not parse ${appSources[appName]}:`)
  for (const diagnostic of diagnostics) console.error(`- ${diagnostic}`)
  process.exit(1)
}

function unwrapExpression(node) {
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

function propertyName(property) {
  const name = property.name
  if (name && (ts.isIdentifier(name) || ts.isStringLiteral(name) || ts.isNumericLiteral(name))) {
    return name.text
  }
  return null
}

function objectProperties(node) {
  node = unwrapExpression(node)
  if (!node || !ts.isObjectLiteralExpression(node)) return null

  const properties = new Map()
  for (const property of node.properties) {
    if (!ts.isPropertyAssignment(property)) {
      return { error: 'contains a spread or non-literal property' }
    }
    const key = propertyName(property)
    if (key === null) return { error: 'contains a computed property' }
    properties.set(key, unwrapExpression(property.initializer))
  }
  return { properties }
}

function literalText(node) {
  if (ts.isStringLiteral(node) || ts.isNoSubstitutionTemplateLiteral(node)) return node.text
  return null
}

function placeholders(value) {
  return [...new Set([...value.matchAll(/\{(\w+)\}/g)].map(match => match[1]))].sort()
}

const dictionaries = []
const failures = []
function visit(node) {
  if (
    ts.isVariableDeclaration(node)
    && ts.isIdentifier(node.name)
    && /messages$/i.test(node.name.text)
  ) {
    const candidate = objectProperties(node.initializer)
    if (!candidate?.properties) {
      failures.push(`${node.name.text} ${candidate?.error ?? 'is not a literal locale object'}`)
    } else {
      const presentLocales = localeNames.filter(locale => candidate.properties.has(locale))
      if (presentLocales.length !== localeNames.length) {
        const missingLocales = localeNames.filter(locale => !candidate.properties.has(locale))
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
  console.error(`No French/English/Arabic message dictionaries found in ${appSources[appName]}.`)
  process.exit(1)
}

for (const dictionary of dictionaries) {
  const localeKeys = new Map()
  const localeValues = new Map()
  let parseFailure = false

  for (const locale of localeNames) {
    const parsed = objectProperties(dictionary.locales.get(locale))
    if (!parsed?.properties) {
      failures.push(`${dictionary.name}.${locale} ${parsed?.error ?? 'is not a literal message object'}`)
      parseFailure = true
      continue
    }
    localeKeys.set(locale, new Set(parsed.properties.keys()))
    localeValues.set(locale, parsed.properties)
  }
  if (parseFailure) continue

  const allKeys = new Set(localeNames.flatMap(locale => [...localeKeys.get(locale)]))
  for (const locale of localeNames) {
    const missing = [...allKeys].filter(key => !localeKeys.get(locale).has(key)).sort()
    if (missing.length) failures.push(`${dictionary.name}.${locale} is missing: ${missing.join(', ')}`)
  }

  for (const key of allKeys) {
    const localizedText = localeNames.map(locale => literalText(localeValues.get(locale).get(key)))
    if (localizedText.some(value => value === null)) continue
    const expected = placeholders(localizedText[0])
    const mismatches = localeNames.filter((_locale, index) => JSON.stringify(placeholders(localizedText[index])) !== JSON.stringify(expected))
    if (mismatches.length) {
      const descriptions = localeNames.map((locale, index) => `${locale}: {${placeholders(localizedText[index]).join(', ')}}`)
      failures.push(`${dictionary.name}.${key} placeholder names differ (${descriptions.join('; ')})`)
    }
  }
}

if (failures.length) {
  console.error(`Locale key parity failed for ${appName}:`)
  for (const failure of failures) console.error(`- ${failure}`)
  process.exit(1)
}

console.log(`PASS: ${appName} message dictionaries have matching fr/en/ar keys and placeholders (${dictionaries.map(({ name }) => name).join(', ')}).`)
