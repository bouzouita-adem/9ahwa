import { readFileSync, readdirSync } from 'node:fs';
import { join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const workflowDirectory = '.github/workflows';
const usesDirective = /^\s*(?:-\s*)?uses:\s*(?:"([^"]+)"|'([^']+)'|([^\s#]+))(?:\s+#\s*(.*))?\s*$/i;
const versionTag = /^v?\d+(?:\.\d+){0,2}(?:[-+][0-9a-z.-]+)?$/i;
const immutableDockerImage = /^docker:\/\/[^@\s]+@sha256:[0-9a-f]{64}$/i;

export function findFloatingActionReferences(source, file = 'workflow.yml') {
  const violations = [];

  source.split(/\r?\n/).forEach((line, index) => {
    const match = line.match(usesDirective);
    if (!match) return;

    const reference = match[1] ?? match[2] ?? match[3];
    const comment = match[4];
    if (reference.startsWith('./') || reference.startsWith('../')) return;

    if (reference.startsWith('docker://')) {
      if (!immutableDockerImage.test(reference)) {
        violations.push(`${file}:${index + 1}: Docker actions must use an immutable sha256 image digest`);
      }
      return;
    }

    const separator = reference.lastIndexOf('@');
    const commit = separator === -1 ? '' : reference.slice(separator + 1);
    if (!/^[0-9a-f]{40}$/i.test(commit)) {
      violations.push(`${file}:${index + 1}: action reference must use a full 40-character commit SHA`);
      return;
    }
    if (!comment || !versionTag.test(comment.trim())) {
      violations.push(`${file}:${index + 1}: SHA-pinned actions must include a same-line release tag comment for Dependabot`);
    }
  });

  return violations;
}

function verifyWorkflows() {
  const workflowFiles = readdirSync(workflowDirectory).filter((name) => name.endsWith('.yml') || name.endsWith('.yaml'));
  const failures = [];

  for (const file of workflowFiles) {
    failures.push(...findFloatingActionReferences(readFileSync(join(workflowDirectory, file), 'utf8'), file));
  }

  if (failures.length > 0) {
    console.error(failures.join('\n'));
    process.exitCode = 1;
  } else {
    console.log(`Verified immutable action references in ${workflowFiles.length} workflow file(s).`);
  }
}

if (process.argv[1] && resolve(process.argv[1]) === fileURLToPath(import.meta.url)) {
  verifyWorkflows();
}
