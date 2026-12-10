import { readFileSync, readdirSync } from 'node:fs';
import { join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const workflowDirectory = '.github/workflows';
const floatingReference = /^\s*(?:-\s*)?uses:\s*[^\s#]+@(?![0-9a-f]{40}(?:\s|$))\S+/i;

export function findFloatingActionReferences(source, file = 'workflow.yml') {
  return source.split(/\r?\n/).flatMap((line, index) =>
    floatingReference.test(line) ? [`${file}:${index + 1}: action reference must use a full 40-character commit SHA`] : [],
  );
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
