import { readFile } from 'node:fs/promises';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const repositoryRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const composer = JSON.parse(await readFile(path.join(repositoryRoot, 'backend/composer.json'), 'utf8'));
const setup = composer.scripts?.setup;
const safeSetupCommands = ['composer install', 'npm install --ignore-scripts', 'npm run build'];

if (!Array.isArray(setup) || JSON.stringify(setup) !== JSON.stringify(safeSetupCommands)) {
  process.stderr.write('Safe setup policy failed: composer setup must be limited to dependency installation and frontend build commands.\n');
  process.exitCode = 1;
} else {
  process.stdout.write('Safe setup policy passed: composer setup does not modify .env, rotate APP_KEY, or run database migrations.\n');
}
