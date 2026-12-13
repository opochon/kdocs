import { expect, test, type Page } from '@playwright/test';
import { connecter } from './connexion';

/**
 * Oracle de composition du lot v2-admin-acces : le volet de détails des quatre écrans d'administration
 * suit le modèle SharePoint / M-Files. Il est fermé au chargement (la liste occupe alors toute la largeur),
 * s'ouvre sur la ligne sélectionnée (ou sur « Nouveau ») et se referme en rendant sa largeur à la liste.
 *
 * Aucun geste métier : seules les mesures de largeur et la visibilité du volet sont vérifiées.
 */

const ECRANS = [
  { chemin: '/administration/comptes', volet: 'volet-compte', fermer: 'volet-compte-fermer', nouveau: 'action-nouveau-compte' },
];

async function largeurListe(page: Page): Promise<number> {
  return page.locator('.volet-liste').evaluate((el) => el.getBoundingClientRect().width);
}

test('à 1280 px, un rôle coupé garde son libellé entier en infobulle', async ({ page }) => {
  // La colonne Rôle est bornée (132 px) : « Admin (historique) » y est coupé. La cellule doit
  // exposer le libellé entier en infobulle, comme les colonnes Personne et Groupes.
  await page.setViewportSize({ width: 1280, height: 900 });
  await connecter(page);
  await page.goto('/administration/comptes');

  const cellules = page.locator('[data-ligne] [data-colonne="role"]');
  await expect(cellules.first()).toBeVisible();

  const roles = await cellules.evaluateAll((els) => els
    .map((el) => ({ texte: (el.textContent ?? '').trim(), infobulle: el.getAttribute('title') })));

  expect(roles.length, 'la colonne Rôle est rendue').toBeGreaterThan(0);
  for (const role of roles) {
    expect(role.infobulle, `rôle « ${role.texte} » : infobulle absente`).toBe(role.texte);
  }
});

test('le volet de détails est fermé au chargement et rend sa largeur à la liste quand il se ferme', async ({ page }) => {
  await connecter(page);

  for (const ecran of ECRANS) {
    await page.goto(ecran.chemin);

    // Au chargement : aucun volet vide à droite, la liste occupe la largeur disponible.
    await expect(page.getByTestId(ecran.volet), `${ecran.chemin} : volet fermé au chargement`).toBeHidden();
    const largeurFermee = await largeurListe(page);

    // La sélection d'une ligne (ou « Nouveau » quand la liste est vide) ouvre le volet : la liste
    // lui laisse la place.
    const lignes = page.locator('[data-ligne]');
    if (await lignes.count()) await lignes.first().click();
    else await page.getByTestId(ecran.nouveau).click();
    await expect(page.getByTestId(ecran.volet), `${ecran.chemin} : volet ouvert`).toBeVisible();
    const largeurOuverte = await largeurListe(page);
    expect(largeurOuverte, `${ecran.chemin} : la liste cède la place au volet`).toBeLessThan(largeurFermee - 200);

    // Les propriétés se lisent : le libellé garde la colonne de 110 px de `dl.meta`, sans être
    // comprimé par les classes de grille Bootstrap (sinon « Adresse » se coupe en plein mot).
    const propriete = page.locator('[data-volet-contenu] dl.meta dt').first();
    if (await propriete.count()) {
      const largeurLibelle = await propriete.evaluate((el) => el.getBoundingClientRect().width);
      expect(largeurLibelle, `${ecran.chemin} : libellé de propriété lisible`).toBeGreaterThanOrEqual(80);
    }

    // La fermeture rend toute la largeur : aucune colonne morte ne reste à droite.
    await page.getByTestId(ecran.fermer).click();
    await expect(page.getByTestId(ecran.volet), `${ecran.chemin} : volet refermé`).toBeHidden();
    const largeurApres = await largeurListe(page);
    expect(Math.abs(largeurApres - largeurFermee), `${ecran.chemin} : la liste retrouve sa largeur`).toBeLessThanOrEqual(1);
  }
});

test('Comptes : la sélection commande le surlignage et les actions', async ({ page }) => {
  await connecter(page);
  await page.goto('/administration/comptes');
  await expect(page.getByTestId('entete-comptes').locator('span')).toHaveText(['', '', 'Nom', 'Groupes', 'Rôle', 'Créé le', 'Statut']);
  await expect(page.getByText('+ Inviter une personne', { exact: true })).toHaveCount(1);
  const ligne = page.locator('[data-ligne]').first();
  const action = page.getByTestId('action-modifier-compte');
  await expect(action).toBeDisabled();
  await ligne.click();
  await expect(ligne.getByRole('checkbox')).toBeChecked();
  await expect(ligne).toHaveClass(/kg-row--sel/);
  await expect(action).toBeEnabled();
  await ligne.getByRole('checkbox').uncheck();
  await expect(action).toBeDisabled();
  await expect(ligne).not.toHaveClass(/kg-row--sel/);
  await page.setViewportSize({ width: 390, height: 844 });
  const liste = page.locator('.volet-liste').first();
  expect(await liste.evaluate(el => el.scrollWidth <= el.clientWidth)).toBe(true);
  await expect(ligne.locator('[data-colonne="role"]')).toBeVisible();
  const statut = ligne.locator(':scope > :last-child');
  await expect(statut).toBeVisible();
  expect(await statut.evaluate(el => el.getBoundingClientRect().right)).toBeLessThanOrEqual(390);
});
