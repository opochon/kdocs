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
  { chemin: '/administration/comptes?classique=1', volet: 'volet-compte', fermer: 'volet-compte-fermer', nouveau: 'action-nouveau-compte' },
  { chemin: '/administration/groupes', volet: 'volet-groupe', fermer: 'volet-groupe-fermer', nouveau: 'action-nouveau-groupe' },
  { chemin: '/administration/roles', volet: 'volet-role', fermer: 'volet-role-fermer', nouveau: 'action-nouveau-role' },
  { chemin: '/permissions', volet: 'volet-regle', fermer: 'volet-regle-fermer', nouveau: 'action-nouvelle-regle' },
];

async function largeurListe(page: Page): Promise<number> {
  return page.locator('.volet-liste').evaluate((el) => el.getBoundingClientRect().width);
}

test('à 1280 px, un rôle coupé garde son libellé entier en infobulle', async ({ page }) => {
  // La colonne Rôle est bornée (132 px) : « Admin (historique) » y est coupé. La cellule doit
  // exposer le libellé entier en infobulle, comme les colonnes Personne et Groupes.
  await page.setViewportSize({ width: 1280, height: 900 });
  await connecter(page);
  await page.goto('/administration/comptes?classique=1');

  const cellules = page.locator('tr[data-ligne] td[data-colonne="role"]');
  await expect(cellules.first()).toBeVisible();

  const coupees = await cellules.evaluateAll((els) => els
    .filter((el) => el.scrollWidth > el.clientWidth + 1)
    .map((el) => ({ texte: (el.textContent ?? '').trim(), infobulle: el.getAttribute('title') })));

  expect(coupees.length, 'un rôle long exerce la coupure à 1280').toBeGreaterThan(0);
  for (const coupee of coupees) {
    expect(coupee.infobulle, `rôle « ${coupee.texte} » : infobulle absente`).toBe(coupee.texte);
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
    const lignes = page.locator('tr[data-ligne]');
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
