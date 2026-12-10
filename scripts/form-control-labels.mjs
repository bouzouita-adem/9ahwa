export function inspectFormControlLabels(sourcePath, sourceText, ts) {
  const source = ts.createSourceFile(
    sourcePath,
    sourceText,
    ts.ScriptTarget.Latest,
    true,
    sourcePath.endsWith('.tsx') ? ts.ScriptKind.TSX : ts.ScriptKind.JSX,
  )
  const failures = []

  if (source.parseDiagnostics.length) {
    for (const diagnostic of source.parseDiagnostics) {
      const position = source.getLineAndCharacterOfPosition(diagnostic.start ?? 0)
      const message = ts.flattenDiagnosticMessageText(diagnostic.messageText, '\n')
      failures.push(`Could not parse ${sourcePath}:${position.line + 1}:${position.character + 1} ${message}`)
    }
    return failures
  }

  const tagName = node => ts.isIdentifier(node.tagName) ? node.tagName.text.toLowerCase() : null
  const attrs = node => ts.isJsxElement(node) ? node.openingElement.attributes.properties : node.attributes.properties
  const attribute = (node, name) => attrs(node).find(item =>
    ts.isJsxAttribute(item) && item.name.getText(source) === name,
  )
  const hasValue = item => {
    if (!item?.initializer) return false
    if (ts.isStringLiteralLike(item.initializer)) return item.initializer.text.trim() !== ''
    if (!ts.isJsxExpression(item.initializer) || !item.initializer.expression) return false
    const expression = item.initializer.expression
    if (expression.kind === ts.SyntaxKind.NullKeyword || expression.kind === ts.SyntaxKind.FalseKeyword) return false
    if (ts.isStringLiteralLike(expression)) return expression.text.trim() !== ''
    return true
  }

  function targetKey(item) {
    if (!item?.initializer) return null
    if (ts.isStringLiteralLike(item.initializer)) {
      return item.initializer.text.trim() !== '' ? `static:${item.initializer.text}` : null
    }
    if (ts.isJsxExpression(item.initializer) && item.initializer.expression) {
      return `expression:${item.initializer.expression.getText(source).trim()}`
    }
    return null
  }

  const labeledIds = new Set()
  function collectLabels(node) {
    if (ts.isJsxElement(node) && tagName(node.openingElement) === 'label') {
      const target = targetKey(attribute(node, 'htmlFor'))
      if (target) labeledIds.add(target)
    }
    ts.forEachChild(node, collectLabels)
  }
  collectLabels(source)

  function hasLabelAncestor(node) {
    for (let parent = node.parent; parent; parent = parent.parent) {
      if (ts.isJsxElement(parent) && tagName(parent.openingElement) === 'label') return true
    }
    return false
  }

  function visit(node) {
    const selfClosingControl = ts.isJsxSelfClosingElement(node)
    const regularControl = ts.isJsxElement(node)
    if (selfClosingControl || regularControl) {
      const name = tagName(selfClosingControl ? node : node.openingElement)
      if (['input', 'select', 'textarea'].includes(name)) {
        const type = attribute(node, 'type')
        const hidden = name === 'input' && type?.initializer && ts.isStringLiteralLike(type.initializer)
          && type.initializer.text.toLowerCase() === 'hidden'
        const ariaNamed = hasValue(attribute(node, 'aria-label')) || hasValue(attribute(node, 'aria-labelledby'))
        const linkedLabel = labeledIds.has(targetKey(attribute(node, 'id')))

        if (!hidden && !ariaNamed && !linkedLabel && !hasLabelAncestor(node)) {
          const position = source.getLineAndCharacterOfPosition(node.getStart(source))
          failures.push(`Form control <${name}> in ${sourcePath}:${position.line + 1} has no associated label or accessible name.`)
        }
      }
    }
    ts.forEachChild(node, visit)
  }
  visit(source)

  return failures
}
