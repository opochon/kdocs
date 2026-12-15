import { test, expect, type Page } from '@playwright/test';
import { connecter } from './connexion';
import fs from 'node:fs';
import path from 'node:path';

/**
 * Parcours RÉEL du journal « Qui a fait quoi » : deux instantanés successifs sont pris autour de
 * trois gestes faits sur le corpus de test (création, modification, suppression). Le journal doit
 * lister ces changements (date, chemin, source, auteur inconnu tant que l'audit n'est pas armé),
 * la période par défaut couvrir 30 jours, la frise porter les dates réelles des instantanés, les
 * actions rester désactivées sans sélection puis s'activer dès qu'une ligne est cochée, et les
 * onglets « Revenir à un instant » / « Instantanés » montrer le contenu réel du manifeste.
 */

const FONDS = path.join(process.cwd(), 'tests', 'corpus', 'apercu', 'documents');
const DOSSIER = 'admin2-e2e';

function dateZurich(): string {
  return new Intl.DateTimeFormat('sv-SE', { timeZone: 'Europe/Zurich' }).format(new Date());
}

async function prendreInstantane(page: Page): Promise<void> {
  await page.goto('/instantanes');
  await page.waitForLoadState('load');
  await page.getByTestId('prendre-un-instantane').click();
  await expect(page).toHaveURL(/\/instantanes\?.*onglet=instantanes/, { timeout: 15_000 });
  await expect(page.getByTestId('instantanes-message')).toContainText('Instantané');
}

test.beforeEach(async ({ page }) => { await connecter(page); });

test('instantanés : le journal, la frise, la sélection et le contenu suivent les données réelles', async ({ page }) => {
  const erreurs: string[] = [];
  page.on('console', (m) => { if (m.type() === 'error') erreurs.push(m.text()); });
  page.on('pageerror', (e) => erreurs.push(e.message));

  const jeton = `${Date.now().toString(36)}${Math.random().toString(36).slice(2, 6)}`;
  const dossier = path.join(FONDS, DOSSIER);
  const modifie = path.join(dossier, `a-modifie-${jeton}.txt`);
  const supprime = path.join(dossier, `b-supprime-${jeton}.txt`);
  const ajoute = path.join(dossier, `c-ajoute-${jeton}.txt`);
  fs.mkdirSync(dossier, { recursive: true });
  fs.writeFileSync(modifie, 'version un\n');
  fs.writeFileSync(supprime, 'à supprimer\n');

  try {
    // 1. Premier instantané : l'état de référence contient les deux fichiers.
    await prendreInstantane(page);

    // 2. Trois gestes réels entre les deux instantanés : créer, modifier, supprimer.
    fs.writeFileSync(ajoute, 'nouveau fichier\n');
    fs.writeFileSync(modifie, 'version deux\n');
    fs.unlinkSync(supprime);

    // 3. Second instantané.
    await prendreInstantane(page);

    // 4. Journal filtré sur ce passage unique.
    await page.goto('/instantanes?onglet=activite&texte=' + encodeURIComponent(jeton));
    await page.waitForLoadState('load');
    const lignes = page.locator('[data-ligne-instantane]');
    await expect(lignes.first()).toBeVisible();

    const ligneModifie = lignes.filter({ hasText: `a-modifie-${jeton}.txt` }).filter({ hasText: 'Modifié' });
    const ligneSupprime = lignes.filter({ hasText: `b-supprime-${jeton}.txt` }).filter({ hasText: 'Supprimé' });
    const ligneAjoute = lignes.filter({ hasText: `c-ajoute-${jeton}.txt` }).filter({ hasText: 'Ajouté' });
    await expect(ligneModifie).toHaveCount(1);
    await expect(ligneSupprime).toHaveCount(1);
    await expect(ligneAjoute).toHaveCount(1);

    // Date, chemin, source et auteur nommé quand il est inconnu (audit non actif).
    for (const ligne of [ligneModifie, ligneSupprime, ligneAjoute]) {
      await expect(ligne).toContainText(/\d{2}\.\d{2}\.\d{4} \d{2}:\d{2}/);
      await expect(ligne).toContainText(`${DOSSIER}/`);
      await expect(ligne).toContainText('disque');
    }
    await expect(ligneModifie).toContainText('inconnu (audit non actif)');

    // 5. Période par défaut : 30 derniers jours ; frise : date réelle d'un instantané du jour.
    const aujourdHui = dateZurich();
    await expect(page.locator('input[name="debut"]').first()).toHaveValue(/^\d{4}-\d{2}-\d{2}$/);
    const debut = await page.locator('input[name="debut"]').first().inputValue();
    const ecart = (Date.parse(`${aujourdHui}T00:00:00Z`) - Date.parse(`${debut}T00:00:00Z`)) / 86_400_000;
    expect(ecart).toBeGreaterThanOrEqual(29);
    expect(ecart).toBeLessThanOrEqual(31);
    await expect(page.getByTestId('instantanes-frise')).toHaveAttribute('data-debut', debut);
    const ticksReels = page.locator('[data-testid="instantanes-frise"] .kg-tick[data-instantanes]:not([data-instantanes="0"])');
    await expect(ticksReels.first()).toBeVisible();
    const datesTicks = await ticksReels.evaluateAll((els) => els.map((e) => (e as HTMLElement).dataset.date || ''));
    expect(datesTicks).toContain(aujourdHui);

    // 6. Sans sélection, les actions sont désactivées avec leur raison en infobulle.
    for (const testid of ['restaurer-la-selection-2', 'restaurer-tout-le-dossier-au-03-12-18-00',
      'restaurer-a-son-emplacement', 'apercu', 'historique-du-fichier']) {
      await expect(page.getByTestId(testid)).toBeDisabled();
      expect((await page.getByTestId(testid).getAttribute('title')) || '').not.toBe('');
    }

    // 7. Cocher une ligne active réellement les actions et met à jour le compteur.
    await ligneModifie.locator('input[type="checkbox"]').check();
    for (const testid of ['restaurer-la-selection-2', 'restaurer-tout-le-dossier-au-03-12-18-00',
      'restaurer-a-son-emplacement', 'apercu', 'historique-du-fichier']) {
      await expect(page.getByTestId(testid)).toBeEnabled();
    }
    await expect(page.getByTestId('restaurer-la-selection-2')).toContainText('(1)');
    await expect(page.getByTestId('instantanes-selection-aide')).toContainText('1 changement sélectionné');
    fs.mkdirSync('var/captures', { recursive: true });
    await page.screenshot({ path: 'var/captures/admin2-instantanes.png' });

    await ligneModifie.locator('input[type="checkbox"]').uncheck();
    await expect(page.getByTestId('restaurer-la-selection-2')).toBeDisabled();

    // 8. « Instantanés (N) » montre le contenu réel du manifeste (dernier instantané par défaut).
    await page.goto('/instantanes?onglet=instantanes&texte=' + encodeURIComponent(jeton));
    await page.waitForLoadState('load');
    await expect(page.getByTestId('instantanes-onglet-instantanes')).toContainText(/Instantanés \(\d+\)/);
    await expect(page.getByTestId('instantanes-contenu')).toBeVisible();
    await expect(page.getByTestId('instantanes-contenu-titre')).toContainText('Contenu de l’instantané');
    await expect(page.getByTestId('instantanes-contenu')).toContainText(`a-modifie-${jeton}.txt`);
    await expect(page.getByTestId('instantanes-contenu')).toContainText(`c-ajoute-${jeton}.txt`);
    await expect(page.getByTestId('instantanes-restaurer-fichier-1')).toBeVisible();

    // 9. « Revenir à un instant » : Parcourir mène au contenu réel de l'instantané choisi.
    await page.goto('/instantanes?onglet=restaurer&texte=' + encodeURIComponent(jeton));
    await page.waitForLoadState('load');
    await expect(page.getByTestId('instantanes-restaurer')).toBeVisible();
    await expect(page.getByTestId('instantanes-contenu')).toBeVisible();
    await page.getByTestId('instantanes-parcourir').first().click();
    await page.waitForLoadState('load');
    await expect(page).toHaveURL(/instantane=/);
    await expect(page.getByTestId('instantanes-contenu')).toContainText(`a-modifie-${jeton}.txt`);

    // 10. L'audit propose une action réelle et une vérification (jamais un bouton mort).
    await page.goto('/instantanes');
    await page.waitForLoadState('load');
    const audit = page.getByTestId('instantanes-audit');
    if (await audit.count()) {
      await expect(audit.getByTestId('instantanes-audit-configurer')).toBeEnabled();
      await expect(audit.getByTestId('instantanes-audit-verifier')).toBeEnabled();
      await expect(page.getByTestId('instantanes-audit-commandes')).toContainText('auditctl');
    }

    expect(erreurs, `erreurs console : ${erreurs.join(' | ')}`).toEqual([]);
  } finally {
    for (const fichier of [modifie, supprime, ajoute]) {
      if (fs.existsSync(fichier)) fs.unlinkSync(fichier);
    }
    if (fs.existsSync(dossier) && fs.readdirSync(dossier).length === 0) fs.rmdirSync(dossier);
  }
});
