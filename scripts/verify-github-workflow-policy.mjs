import { readFileSync, readdirSync } from 'node:fs';
import { join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const workflowDirectory = '.github/workflows';

export function findWorkflowPolicyViolations(source, file = 'workflow.yml') {
  const violations = [];
  const lines = source.split(/\r?\n/);
  const permissionsIndexes = lines.flatMap((line, index) => /^permissions:\s*$/.test(line) ? [index] : []);
  const permissionsIndex = permissionsIndexes[0] ?? -1;

  if (permissionsIndexes.length > 1) {
    violations.push(`${file}: workflow must declare token permissions only once at the top level`);
  }
  lines.forEach((line, index) => {
    if (/^\s+permissions\s*:/i.test(line)) {
      violations.push(`${file}:${index + 1}: job-level token permissions are not allowed`);
    }
  });

  if (permissionsIndex === -1) {
    violations.push(`${file}: workflow must declare least-privilege token permissions`);
  } else {
    let hasReadOnlyContents = false;

    for (let index = permissionsIndex + 1; index < lines.length; index += 1) {
      const line = lines[index];
      if (line.trim() === '' || /^\s*#/.test(line)) continue;
      if (/^\S/.test(line)) break;

      if (/^\s+contents:\s*read\s*$/.test(line)) {
        hasReadOnlyContents = true;
      } else {
        violations.push(`${file}:${index + 1}: workflow permissions must contain only contents: read`);
      }
    }

    if (!hasReadOnlyContents) {
      violations.push(`${file}:${permissionsIndex + 1}: workflow must grant contents: read`);
    }
  }

  let expressionStart = source.indexOf('${{');
  while (expressionStart !== -1) {
    const expressionEnd = source.indexOf('}}', expressionStart + 3);
    if (expressionEnd === -1) break;
    if (/\bsecrets\b/i.test(source.slice(expressionStart, expressionEnd + 2))) {
      const line = source.slice(0, expressionStart).split(/\r?\n/).length;
      violations.push(`${file}:${line}: quality workflows must not consume repository secrets`);
    }
    expressionStart = source.indexOf('${{', expressionEnd + 2);
  }

  lines.forEach((line, index) => {
    if (/^\s*(?:pull_request_target|workflow_run)\s*:/i.test(line)) {
      violations.push(`${file}:${index + 1}: privileged pull-request triggers are not allowed`);
    }
  });

  return violations;
}

function verifyWorkflows() {
  const workflowFiles = readdirSync(workflowDirectory).filter((name) => name.endsWith('.yml') || name.endsWith('.yaml'));
  if (workflowFiles.length === 0) {
    console.error(`No workflow files found in ${workflowDirectory}.`);
    process.exitCode = 1;
    return;
  }

  const violations = workflowFiles.flatMap((file) =>
    findWorkflowPolicyViolations(readFileSync(join(workflowDirectory, file), 'utf8'), file),
  );

  if (violations.length > 0) {
    console.error(violations.join('\n'));
    process.exitCode = 1;
  } else {
    console.log(`Verified read-only, secret-free workflow policy in ${workflowFiles.length} workflow file(s).`);
  }
}

if (process.argv[1] && resolve(process.argv[1]) === fileURLToPath(import.meta.url)) {
  verifyWorkflows();
}
