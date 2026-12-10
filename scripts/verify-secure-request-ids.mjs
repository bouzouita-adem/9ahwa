import assert from 'node:assert/strict'
import { readdir, readFile } from 'node:fs/promises'
import path from 'node:path'
import { secureUuidV4 as businessUuid } from '../business-app/src/secureUuid.ts'
import { secureUuidV4 as clientUuid } from '../client-app/src/secureUuid.ts'
import { secureUuidV4 as adminUuid } from '../admin-app/src/secureUuid.ts'

const uuidV4 = /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/
const apps = [
  ['Business', businessUuid],
  ['Client', clientUuid],
  ['Admin', adminUuid],
]

for (const [name, createUuid] of apps) {
  const ids = Array.from({ length: 1000 }, createUuid)
  assert(ids.every((id) => uuidV4.test(id)), `${name} generated an invalid UUID v4`)
  assert.equal(new Set(ids).size, ids.length, `${name} generated duplicate UUIDs`)
  console.log(`${name}: 1,000 unique RFC 4122 v4 UUIDs passed`)
}

const root = path.resolve(import.meta.dirname, '..')
const forbiddenGenerators = [
  ['Math.random', /\bMath\s*\.\s*random\s*\(/],
  ['crypto.randomUUID', /\bcrypto\s*\.\s*randomUUID\s*\(/],
]
const sourceExtensions = new Set(['.html', '.js', '.jsx', '.mjs', '.ts', '.tsx'])

async function sourceFiles(directory) {
  const entries = await readdir(directory, { withFileTypes: true })
  const collected = []
  for (const entry of entries) {
    const file = path.join(directory, entry.name)
    if (entry.isDirectory()) {
      if (!['node_modules', 'dist', '.git'].includes(entry.name)) collected.push(...await sourceFiles(file))
    } else if (entry.isFile() && sourceExtensions.has(path.extname(entry.name).toLowerCase())) {
      collected.push(file)
    }
  }
  return collected
}

for (const app of ['business-app', 'client-app', 'admin-app']) {
  const apiSource = await readFile(path.join(root, app, 'src', 'api.ts'), 'utf8')
  const helperSource = await readFile(path.join(root, app, 'src', 'secureUuid.ts'), 'utf8')
  assert.match(apiSource, /export\s*\{\s*secureUuidV4\s*\}\s*from\s*['"]\.\/secureUuid['"]/, `${app} API must expose the reviewed helper`)
  assert.match(helperSource, /crypto\.getRandomValues\s*\(\s*new Uint8Array\s*\(\s*16\s*\)\s*\)/, `${app} helper must use cryptographic randomness`)

  for (const sourceRoot of ['src', 'public']) {
    for (const file of await sourceFiles(path.join(root, app, sourceRoot).replaceAll('\\', '/')).catch((error) => {
      if (error?.code === 'ENOENT') return []
      throw error
    })) {
      const source = await readFile(file, 'utf8')
      for (const [name, pattern] of forbiddenGenerators) {
        assert.doesNotMatch(source, pattern, `${path.relative(root, file)} must not call ${name}`)
      }
    }
  }
}

console.log('All app request IDs use the reviewed cryptographic helper; no weaker generator calls found.')
