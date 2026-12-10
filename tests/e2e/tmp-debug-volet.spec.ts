import { test } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { connecter } from './connexion';

test('debug volet comptes', async ({ page }) => {
  execFileSync('php', ['tests/e2e/preparer-ecrans.php'], { cwd: process.cwd(), env: { ...process.env, DB_NAME: 'gedv2_test', APP_ENV: 'test', STORAGE_ROOT: 'tests/corpus/apercu/documents' } });
  await connecter(page);
  await page.goto('/administration/comptes');
  const info = await page.getByTestId('volet-compte').evaluate((el) => ({
    hidden: el.hasAttribute('hidden'),
    display: getComputedStyle(el).display,
    tag: el.tagName,
    classes: el.className,
  })).catch((e) => String(e));
  console.log('VOLET', JSON.stringify(info));
  console.log('COUNT', await page.getByTestId('volet-compte').count());
});
