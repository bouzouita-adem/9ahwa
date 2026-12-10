import fs from 'node:fs'
import path from 'node:path'
import { createRequire } from 'node:module'
import { fileURLToPath } from 'node:url'
import { inspectLocaleSource } from './locale-key-parity.mjs'

const appSources = {
  'business-app': 'src/i18n.tsx',
  'client-app': 'src/i18n.ts',
  'admin-app': 'src/admin-locale.ts',
}
const appName = process.argv[2]

if (!Object.hasOwn(appSources, appName)) {
  console.error('Usage: node scripts/verify-locale-key-parity.mjs <business-app|client-app|admin-app>')
  process.exit(2)
}

const repositoryRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..')
const appRoot = path.join(repositoryRoot, appName)
const sourcePath = path.join(appRoot, appSources[appName])
const require = createRequire(path.join(appRoot, 'package.json'))
const ts = require('typescript')
const { dictionaryNames, failures } = inspectLocaleSource(sourcePath, fs.readFileSync(sourcePath, 'utf8'), ts)

if (failures.length) {
  console.error(`Locale key parity failed for ${appName}:`)
  for (const failure of failures) console.error(`- ${failure}`)
  process.exit(1)
}

console.log(`PASS: ${appName} message dictionaries have matching fr/en/ar keys and placeholders (${dictionaryNames.join(', ')}).`)
