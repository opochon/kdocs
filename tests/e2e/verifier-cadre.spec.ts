import { test, expect } from '@playwright/test';
import { pathToFileURL } from 'node:url';
import { resolve } from 'node:path';

// Oracle externe : contrat v5 du cadre commun. Les changements de page active et de
// compteurs ne sont pas des différences de composition ; un lien ou un contrôle ajouté l'est.
async function verifier() {
  return import(pathToFileURL(resolve('tools/ui/verifier-ecrans.mjs')).href);
}

const cadre = `<header class="top" data-testid="entete-commun"><a href="/tableau-de-bord">K-GED</a>
  <form class="recherche-globale"><input name="q" aria-label="Rechercher"></form>
  <button data-testid="depot-global-nouveau">Nouveau</button></header>
  <nav class="rail" data-testid="menu"><a href="/a-traiter" aria-current="page">À traiter <span class="compte">12</span></a>
  <a href="/documents">Documents</a></nav><main><h1>Écran fictif</h1></main>`;

test('R11 refuse toute page sans le cadre commun complet, y compris un doublon', async ({ page }) => {
  const { mesurer } = await verifier();
  for (const html of [
    '<main><h1>Sans cadre</h1></main>',
    cadre.replace(/<header[\s\S]*?<\/header>/, ''),
    cadre.replace(/<nav[\s\S]*?<\/nav>/, ''),
    cadre + '<header class="top" data-testid="entete-commun">Autre en-tête</header>',
    cadre + '<nav class="rail" data-testid="menu">Autre menu</nav>',
  ]) {
    await page.setContent(html);
    const ecarts = await page.evaluate(mesurer);
    expect(ecarts.some((e: { regle: string }) => e.regle.startsWith('R11'))).toBe(true);
  }
  await page.setContent(cadre);
  const ecarts = await page.evaluate(mesurer);
  expect(ecarts.filter((e: { regle: string }) => e.regle.startsWith('R11'))).toEqual([]);
});

test('R10 compare le cadre entre routes sans confondre état actif et composition', async ({ page }) => {
  const { signatureCadre, comparerCadres } = await verifier();
  await page.setContent(cadre);
  const reference = await page.evaluate(signatureCadre);
  await page.locator('[aria-current]').evaluate((el) => el.removeAttribute('aria-current'));
  await page.locator('nav a').last().evaluate((el) => el.setAttribute('aria-current', 'page'));
  await page.locator('.compte').evaluate((el) => { el.textContent = '99'; });
  const actifDifferent = await page.evaluate(signatureCadre);
  expect(comparerCadres(reference, actifDifferent)).toEqual([]);

  await page.locator('nav a').last().evaluate((el) => el.setAttribute('href', '/autre-route'));
  const menuDifferent = await page.evaluate(signatureCadre);
  expect(comparerCadres(reference, menuDifferent).some((e: { regle: string }) => e.regle.startsWith('R10'))).toBe(true);

  await page.setContent(cadre);
  await page.locator('header').evaluate((el) => { el.append(document.createElement('button')); });
  const enteteDifferent = await page.evaluate(signatureCadre);
  expect(comparerCadres(reference, enteteDifferent).some((e: { regle: string }) => e.regle.startsWith('R10'))).toBe(true);
});
