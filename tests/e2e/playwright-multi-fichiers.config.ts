import path from 'node:path';
import { defineConfig } from '@playwright/test';

/**
 * Configuration Playwright DU LOT multi-fichiers : mêmes réglages que la configuration commune, mais
 * le serveur charge le code de CETTE copie de travail.
 *
 * Pourquoi : `vendor/` est partagé avec le dépôt principal et sa carte de classes fige des chemins
 * absolus vers `F:\\DATA\\DEVELOPPEMENT\\GEDv2\\src` ; `php -S … public/index.php` chargerait donc le
 * `src/` de `main`, pas celui du lot. `tests/e2e/serveur-lot.php` ramène d'abord l'autoload ici (même
 * correctif que `tests/bootstrap.php` pour PHPUnit), puis sert `public/index.php`.
 *
 *   npx playwright test -c tests/e2e/playwright-multi-fichiers.config.ts multi-fichiers.spec.ts
 *   (ou : powershell -NoProfile -File C:\\ged-wt\\e2e-verrou.ps1 -c tests/e2e/playwright-multi-fichiers.config.ts multi-fichiers.spec.ts)
 */

const racine = path.resolve(__dirname, '..', '..');
// Ports propres à ce parcours si la suite commune occupe déjà les siens (GED_PORT_TESTS).
const port = Number(process.env.GED_PORT_TESTS ?? 8871);
const envTests = { DB_NAME: 'gedv2_test', APP_ENV: 'test', STORAGE_ROOT: 'tests/corpus/apercu/documents' };
const phpServeur = 'php -d opcache.enable=1 -d opcache.enable_cli=1 -d opcache.validate_timestamps=1'
  + ' -d opcache.revalidate_freq=0 -d opcache.memory_consumption=128 -d opcache.max_accelerated_files=20000';

export default defineConfig({
  testDir: __dirname,
  testMatch: /multi-fichiers\.spec\.ts$/,
  // Un seul worker : la préparation remet le fonds de test à zéro avant le parcours.
  workers: 1,
  timeout: 20_000,
  outputDir: path.join(racine, 'var/test-results-multi'),
  expect: { timeout: 5_000 },
  reporter: [['list'], ['json', { outputFile: path.join(racine, 'var/e2e-multi-latest.json') }]],
  use: {
    baseURL: `http://127.0.0.1:${port}`,
    viewport: { width: 1440, height: 900 },
    locale: 'fr-CH',
    actionTimeout: 5_000,
  },
  projects: [{ name: 'multi-fichiers' }],
  webServer: [
    {
      command: `${phpServeur} -S 127.0.0.1:${port} -t public tests/e2e/serveur-lot.php`,
      cwd: racine,
      url: `http://127.0.0.1:${port}/sante`,
      reuseExistingServer: false,
      env: envTests,
      timeout: 20_000,
    },
  ],
});
