import assert from 'node:assert/strict'
import {readFileSync} from 'node:fs'
import {createRequire} from 'node:module'
import {resolve} from 'node:path'
import {fileURLToPath} from 'node:url'
import {runInNewContext} from 'node:vm'

const appName=process.argv[2]
const apps={
  'business-app':{source:'src/money.ts',suffix:()=> 'DT'},
  'client-app':{source:'src/api.ts',suffix:locale=>locale==='ar'?'د.ت':'DT'},
  'admin-app':{source:'src/api.ts',suffix:()=> 'DT'},
}
assert.ok(Object.hasOwn(apps,appName),'Choose business-app, client-app, or admin-app.')

const root=fileURLToPath(new URL('../',import.meta.url))
const appRoot=resolve(root,appName)
const requireFromApp=createRequire(resolve(appRoot,'package.json'))
const typescript=requireFromApp('typescript')
const source=readFileSync(resolve(appRoot,apps[appName].source),'utf8')
const compiled=typescript.transpileModule(source,{compilerOptions:{module:typescript.ModuleKind.CommonJS,target:typescript.ScriptTarget.ES2022}}).outputText
const module={exports:{}}
const sandboxRequire=(specifier)=>{
  if(specifier==='./secureUuid'){
    // The formatter guard does not call the re-exported UUID helper; its runtime
    // behavior is covered separately by verify-secure-request-ids.mjs.
    return {secureUuidV4:()=> 'synthetic-test-uuid'}
  }
  if(specifier==='./apiErrors'){
    // Currency formatting is independent of API error rendering.
    return {currentApiErrorLocale:()=> 'fr',safeApiErrorMessage:(_status,detail)=>detail}
  }
  assert.fail(`${appName} currency module imported an unexpected dependency: ${specifier}`)
}
runInNewContext(compiled,{module,exports:module.exports,Intl,require:sandboxRequire},{timeout:1000})

const options={minimumFractionDigits:3,maximumFractionDigits:3}
const tags={fr:'fr-TN',en:'en-TN',ar:'ar-TN'}
for(const locale of Object.keys(tags)){
  const expected=new Intl.NumberFormat(tags[locale],options).format(11.9)+' '+apps[appName].suffix(locale)
  assert.equal(module.exports.money(11900,locale),expected,`${appName} ${locale} money format`)
}
assert.equal(module.exports.money(11900),module.exports.money(11900,'fr'),'default locale remains French')
console.log(`PASS: ${appName} formats French, English, Arabic, and default currency values.`)
