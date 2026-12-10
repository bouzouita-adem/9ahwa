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
  const staticStringValue = item => {
    if (item?.initializer && ts.isStringLiteralLike(item.initializer)) return item.initializer.text
    if (item?.initializer && ts.isJsxExpression(item.initializer)
      && item.initializer.expression && ts.isStringLiteralLike(item.initializer.expression)) {
      return item.initializer.expression.text
    }
    return null
  }
  const isHidden = node => {
    const item = attribute(node, 'aria-hidden')
    if (!item) return false
    if (!item.initializer) return true
    if (ts.isStringLiteralLike(item.initializer)) return item.initializer.text.toLowerCase() === 'true'
    if (ts.isJsxExpression(item.initializer) && item.initializer.expression) {
      return item.initializer.expression.kind === ts.SyntaxKind.TrueKeyword
        || (ts.isStringLiteralLike(item.initializer.expression)
          && item.initializer.expression.text.toLowerCase() === 'true')
    }
    return false
  }
  function mayHaveText(node) {
    if (!node) return false
    if (ts.isJsxText(node)) return node.text.trim() !== ''
    if (ts.isStringLiteralLike(node) || ts.isNoSubstitutionTemplateLiteral(node)) return node.text.trim() !== ''
    if (ts.isNumericLiteral(node)) return true
    if (ts.isJsxExpression(node)) {
      const expression = node.expression
      if (!expression || expression.kind === ts.SyntaxKind.NullKeyword || expression.kind === ts.SyntaxKind.FalseKeyword
        || expression.kind === ts.SyntaxKind.TrueKeyword) return false
      if (ts.isStringLiteralLike(expression)) return expression.text.trim() !== ''
      return true
    }
    if (ts.isJsxElement(node)) return !isHidden(node) && node.children.some(mayHaveText)
    if (ts.isJsxSelfClosingElement(node)) {
      const name = tagName(node)
      return (name === 'img' && hasValue(attribute(node, 'alt')))
        || hasValue(attribute(node, 'aria-label'))
    }
    return false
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

  const staticNamedIds = new Set()
  function collectNamedIds(node) {
    if (ts.isJsxElement(node) || ts.isJsxSelfClosingElement(node)) {
      const id = staticStringValue(attribute(node, 'id'))?.trim()
      let hidden = false
      for (let current = node; current; current = current.parent) {
        if ((ts.isJsxElement(current) || ts.isJsxSelfClosingElement(current)) && isHidden(current)) {
          hidden = true
          break
        }
      }
      if (id && !hidden && (mayHaveText(node) || hasValue(attribute(node, 'aria-label')))) staticNamedIds.add(id)
    }
    ts.forEachChild(node, collectNamedIds)
  }
  collectNamedIds(source)

  function hasResolvedLabelledByName(item) {
    if (!item?.initializer) return false
    const value = staticStringValue(item)
    if (value === null) return hasValue(item)
    return value.trim().split(/\s+/).some(id => id && staticNamedIds.has(id))
  }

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
        const ariaNamed = hasValue(attribute(node, 'aria-label'))
          || hasResolvedLabelledByName(attribute(node, 'aria-labelledby'))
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

export function inspectInteractiveNames(sourcePath, sourceText, ts) {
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

  const openingElement = node => ts.isJsxElement(node) ? node.openingElement : node
  const tagName = node => {
    const opening = openingElement(node)
    return ts.isIdentifier(opening.tagName) ? opening.tagName.text.toLowerCase() : null
  }
  const attrs = node => openingElement(node).attributes.properties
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
  const isHidden = node => {
    const item = attribute(node, 'aria-hidden')
    if (!item) return false
    if (!item.initializer) return true
    if (ts.isStringLiteralLike(item.initializer)) return item.initializer.text.toLowerCase() === 'true'
    if (ts.isJsxExpression(item.initializer) && item.initializer.expression) {
      return item.initializer.expression.kind === ts.SyntaxKind.TrueKeyword
        || (ts.isStringLiteralLike(item.initializer.expression)
          && item.initializer.expression.text.toLowerCase() === 'true')
    }
    return false
  }

  function hasText(node) {
    if (!node) return false
    if (ts.isJsxText(node)) return node.text.trim() !== ''
    if (ts.isStringLiteralLike(node) || ts.isNoSubstitutionTemplateLiteral(node)) return node.text.trim() !== ''
    if (ts.isNumericLiteral(node)) return true

    if (ts.isJsxExpression(node)) return expressionHasText(node.expression)
    if (ts.isJsxElement(node)) {
      if (isHidden(node)) return false
      return node.children.some(hasText)
    }
    if (ts.isJsxSelfClosingElement(node)) {
      return tagName(node) === 'img' && hasValue(attribute(node, 'alt'))
    }
    return false
  }

  function expressionHasText(node) {
    if (!node) return false
    if (ts.isStringLiteralLike(node) || ts.isNoSubstitutionTemplateLiteral(node) || ts.isNumericLiteral(node)) {
      return String(node.text).trim() !== ''
    }
    if (ts.isIdentifier(node) || ts.isPropertyAccessExpression(node) || ts.isElementAccessExpression(node)
      || ts.isCallExpression(node) || ts.isTemplateExpression(node)) return true
    if (ts.isParenthesizedExpression(node) || ts.isAsExpression(node) || ts.isTypeAssertionExpression(node)
      || ts.isNonNullExpression(node) || ts.isSatisfiesExpression(node)) return expressionHasText(node.expression)
    if (ts.isConditionalExpression(node)) return expressionHasText(node.whenTrue) || expressionHasText(node.whenFalse)
    if (ts.isBinaryExpression(node)) {
      if ([ts.SyntaxKind.AmpersandAmpersandToken, ts.SyntaxKind.BarBarToken, ts.SyntaxKind.QuestionQuestionToken].includes(node.operatorToken.kind)) {
        return expressionHasText(node.right)
      }
      if ([ts.SyntaxKind.EqualsEqualsToken, ts.SyntaxKind.EqualsEqualsEqualsToken,
        ts.SyntaxKind.ExclamationEqualsToken, ts.SyntaxKind.ExclamationEqualsEqualsToken,
        ts.SyntaxKind.LessThanToken, ts.SyntaxKind.LessThanEqualsToken,
        ts.SyntaxKind.GreaterThanToken, ts.SyntaxKind.GreaterThanEqualsToken].includes(node.operatorToken.kind)) return false
      return true
    }
    if (ts.isJsxElement(node) || ts.isJsxSelfClosingElement(node) || ts.isJsxText(node)) return hasText(node)
    return false
  }

  const staticNamedIds = new Set()
  function staticStringValue(item) {
    if (item?.initializer && ts.isStringLiteralLike(item.initializer)) return item.initializer.text
    if (item?.initializer && ts.isJsxExpression(item.initializer)
      && item.initializer.expression && ts.isStringLiteralLike(item.initializer.expression)) {
      return item.initializer.expression.text
    }
    return null
  }
  function isHiddenByAncestor(node) {
    for (let current = node; current; current = current.parent) {
      if ((ts.isJsxElement(current) || ts.isJsxSelfClosingElement(current)) && isHidden(current)) return true
    }
    return false
  }
  function collectStaticNames(node) {
    if (ts.isJsxElement(node) || ts.isJsxSelfClosingElement(node)) {
      const id = staticStringValue(attribute(node, 'id'))?.trim()
      if (id && !isHiddenByAncestor(node)
        && (hasText(node) || hasValue(attribute(node, 'aria-label')))) {
        staticNamedIds.add(id)
      }
    }
    ts.forEachChild(node, collectStaticNames)
  }
  collectStaticNames(source)

  function hasResolvedLabelledByName(item) {
    if (!item?.initializer) return false
    const value = staticStringValue(item)
    if (value === null) return hasValue(item)
    return value.trim().split(/\s+/).some(id => id && staticNamedIds.has(id))
  }

  function visit(node) {
    const isElement = ts.isJsxElement(node) || ts.isJsxSelfClosingElement(node)
    if (isElement) {
      const name = tagName(node)
      const anchor = name === 'a' && hasValue(attribute(node, 'href'))
      const button = name === 'button'
      if (anchor || button) {
        const ariaNamed = hasValue(attribute(node, 'aria-label'))
          || hasResolvedLabelledByName(attribute(node, 'aria-labelledby'))
        const children = ts.isJsxElement(node) ? node.children : []
        const namedByContent = children.some(hasText)
        if (!ariaNamed && !namedByContent) {
          const position = source.getLineAndCharacterOfPosition(node.getStart(source))
          failures.push(`Interactive <${name}> in ${sourcePath}:${position.line + 1} has no accessible name.`)
        }
      }
    }
    ts.forEachChild(node, visit)
  }
  visit(source)

  return failures
}
