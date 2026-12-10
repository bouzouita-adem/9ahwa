import { readdirSync, readFileSync, statSync } from 'node:fs'
import path from 'node:path'
import { createRequire } from 'node:module'
import { fileURLToPath } from 'node:url'
import { inspectFormControlLabels, inspectInteractiveNames } from './form-control-labels.mjs'

const repositoryRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..')
const supportedApps = ['business-app', 'client-app', 'admin-app']
const selectedApps = process.argv.slice(2)
const apps = selectedApps.length ? selectedApps : supportedApps
const invalidApps = apps.filter(app => !supportedApps.includes(app))

if (invalidApps.length) {
  console.error(`Unsupported app name(s): ${invalidApps.join(', ')}`)
  process.exit(2)
}

let failed = false
for (const app of apps) {
  const appRoot = path.join(repositoryRoot, app)
  const sourceRoot = path.join(appRoot, 'src')
  if (!statSync(sourceRoot, { throwIfNoEntry: false })?.isDirectory()) {
    console.error(`${app}: source directory is unavailable.`)
    failed = true
    continue
  }

  let ts
  try {
    ts = createRequire(path.join(appRoot, 'package.json'))('typescript')
  } catch {
    console.error(`${app}: TypeScript is unavailable. Install this app's locked dependencies before running the check.`)
    failed = true
    continue
  }

  const files = []
  function collect(directory) {
    for (const entry of readdirSync(directory, { withFileTypes: true })) {
      const filename = path.join(directory, entry.name)
      if (entry.isDirectory()) collect(filename)
      else if (entry.isFile() && /\.(tsx|jsx)$/i.test(entry.name)) files.push(filename)
    }
  }
  collect(sourceRoot)

  if (!files.length) {
    console.error(`${app}: no JSX source files found.`)
    failed = true
    continue
  }

  const appFailures = files.flatMap(filename => {
    const relativePath = path.relative(repositoryRoot, filename).replaceAll(path.sep, '/')
    const source = readFileSync(filename, 'utf8')
    return [
      ...inspectFormControlLabels(relativePath, source, ts),
      ...inspectInteractiveNames(relativePath, source, ts),
    ]
  })
  if (appFailures.length) {
    failed = true
    for (const failure of appFailures) console.error(failure)
  } else {
    console.log(`${app}: form controls and action buttons/links have accessible names (${files.length} JSX files).`)
  }
}

process.exitCode = failed ? 1 : 0
