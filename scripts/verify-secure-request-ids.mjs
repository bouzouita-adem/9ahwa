import assert from 'node:assert/strict'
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
