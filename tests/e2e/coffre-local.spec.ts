import { test, expect } from '@playwright/test';
import { connecter } from './connexion';
import fs from 'node:fs';

/**
 * Parcours RÉEL du coffre local : le bloc « Configuration » est visible (état, emplacement, durée
 * de purge, marche à suivre), ses liens mènent à des pages qui répondent, le formulaire de durée
 * de purge enregistre réellement et la valeur survit au rechargement. Aucun bouton sans action.
 */

test.beforeEach(async ({ page }) => { await connecter(page); });

test('coffre : configuration visible, liens réels et durée de purge enregistrée', async ({ page }) => {
  const erreurs: string[] = [];
  page.on('console', (m) => { if (m.type() === 'error') erreurs.push(m.text()); });
  page.on('pageerror', (e) => erreurs.push(e.message));
  fs.mkdirSync('var/captures', { recursive: true });

  const rep = await page.goto('/coffre');
  expect(rep?.status()).toBe(200);
  await expect(page.getByTestId('ecran-coffre')).toBeVisible();
  const configuration = page.getByTestId('coffre-configuration');
  await expect(configuration).toBeVisible();
  await expect(configuration).toContainText('Configuration');
  await expect(page.getByTestId('coffre-configuration-etat')).toContainText(/État du coffre : (configuré|non configuré)/);
  await expect(page.getByTestId('coffre-emplacement')).not.toBeEmpty();
  await expect(page.getByTestId('coffre-purge-duree')).not.toBeEmpty();
  await expect(page.getByTestId('coffre-purge-heures')).toHaveValue(/^\d+$/);
  await expect(configuration).toContainText('kdocs://');
  await expect(configuration).toContainText('Dokany');
  await expect(page.getByTestId('coffre-formulaire-purge')).toHaveAttribute('action', '/coffre/configuration');

  // Aucun bouton mort : chaque commande du bloc est un vrai submit de formulaire ou un lien réel.
  const boutons = configuration.locator('button');
  const nombreBoutons = await boutons.count();
  expect(nombreBoutons).toBeGreaterThan(0);
  for (let i = 0; i < nombreBoutons; i++) {
    const bouton = boutons.nth(i);
    await expect(bouton).toBeEnabled();
    await expect(bouton).toHaveAttribute('type', 'submit');
    const action = await bouton.evaluate((el) => el.closest('form')?.getAttribute('action') || '');
    expect(action, 'chaque bouton du coffre a une action réelle').not.toBe('');
  }

  await page.screenshot({ path: 'var/captures/admin2-coffre.png' });

  // Les liens vers l'appairage / le profil mènent à une page qui répond, sans erreur muette.
  const liens = [
    { testid: 'coffre-lien-appairage', href: '/reglages/appareils', repere: 'ecran-appareils' },
    { testid: 'coffre-lien-appareils', href: '/reglages/appareils', repere: 'ecran-appareils' },
    { testid: 'coffre-lien-profil', href: '/profil', repere: 'ecran-profil' },
  ];
  for (const lien of liens) {
    await page.goto('/coffre');
    await expect(page.getByTestId(lien.testid)).toHaveAttribute('href', lien.href);
    const reponse = await page.goto(lien.href);
    expect(reponse?.status(), lien.href).toBe(200);
    await expect(page.getByTestId(lien.repere), lien.href).toBeVisible();
  }

  // Durée de purge : enregistrement réel, retour nommé, valeur relue.
  await page.goto('/coffre');
  await page.getByTestId('coffre-purge-heures').fill('36');
  await page.getByTestId('coffre-purge-enregistrer').click();
  await expect(page).toHaveURL(/\/coffre\?succes=/);
  await expect(page.getByTestId('coffre-succes')).toContainText('36 h');
  await expect(page.getByTestId('coffre-purge-duree')).toContainText('36 h');
  expect(await page.getByTestId('coffre-purge-heures').inputValue()).toBe('36');
  await page.reload();
  await expect(page.getByTestId('coffre-purge-duree')).toContainText('36 h');
  expect(await page.getByTestId('coffre-purge-heures').inputValue()).toBe('36');

  // Remise de la durée par défaut pour les passages suivants.
  await page.getByTestId('coffre-purge-heures').fill('24');
  await page.getByTestId('coffre-purge-enregistrer').click();
  await expect(page.getByTestId('coffre-succes')).toContainText('24 h');

  expect(erreurs, `erreurs console : ${erreurs.join(' | ')}`).toEqual([]);
});
