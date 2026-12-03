import { test, expect, type Page } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { connecter } from './connexion';

/**
 * Oracle indépendant de la demande OPO du 02.12.2026, règles 1 à 7.
 * R19 : PARTIE — connexion, configuration et semis existants réutilisés.
 * Données : semées ; le contrôle visuel de la copie réelle reste indispensable.
 * Les cotes viennent de la demande (12–13 px) et de K-Time/ktime-tokens.css
 * (date 140 px, nombre court 112 px, contrôle 32 px).
 * Aucun test ne remplace l'examen des captures demandé par Olivier.
 */
const ENV = { ...process.env, DB_NAME: 'gedv2_test', APP_ENV: 'test', STORAGE_ROOT: 'tests/corpus/apercu/documents' };

test.beforeAll(() => {
  execFileSync('php', ['tests/e2e/preparer-ecrans.php'], { cwd: process.cwd(), env: ENV });
});
test.afterAll(() => {
  execFileSync('php', ['tests/e2e/nettoyer-ecrans.php'], { cwd: process.cwd(), env: ENV });
});

async function ouvrir(page: Page, url: string, theme: string): Promise<void> {
  await page.addInitScript((t) => localStorage.setItem('ged-theme', t), theme);
  await connecter(page);
  await page.goto(url);
  await expect(page.getByTestId('menu')).toBeVisible();
}

for (const taille of [{ width: 1920, height: 1080 }, { width: 1366, height: 768 }]) {
  for (const theme of ['light', 'dark']) {
    test.describe(`${taille.width}x${taille.height} ${theme}`, () => {
      test.use({ viewport: taille });

      test('typographie locale et densité K-Time', async ({ page }) => {
        await ouvrir(page, '/reglages', theme);
        await page.evaluate(() => document.fonts.ready);
        const typographie = await page.locator('body').evaluate((el) => ({
          famille: getComputedStyle(el).fontFamily,
          taille: parseFloat(getComputedStyle(el).fontSize),
          plexChargee: document.fonts.check('13px "IBM Plex Sans"'),
          fontes: performance.getEntriesByType('resource').map((r) => r.name).filter((n) => /\.(woff2?|ttf)(?:\?|$)/.test(n)),
        }));
        expect.soft(typographie.famille).toContain('IBM Plex Sans');
        expect.soft(typographie.taille).toBeGreaterThanOrEqual(12);
        expect.soft(typographie.taille).toBeLessThanOrEqual(13);
        expect.soft(typographie.plexChargee).toBe(true);
        expect.soft(typographie.fontes.length, 'une police locale doit réellement être téléchargée').toBeGreaterThan(0);
        for (const fonte of typographie.fontes) {
          expect.soft(new URL(fonte).origin, 'les polices ne sortent pas du site').toBe(new URL(page.url()).origin);
        }
      });

      test('cases jointes aux libellés et nombres courts', async ({ page }) => {
        await ouvrir(page, '/reglages', theme);
        const cases = page.locator('main input[type="checkbox"]:visible');
        expect(await cases.count(), 'le semis doit exposer les colonnes des réglages').toBeGreaterThan(0);
        const mesures = await cases.evaluateAll((els) => els.map((el) => {
          const input = el as HTMLInputElement;
          const boite = input.getBoundingClientRect();
          const label = input.labels?.[0];
          const noeuds = label ? Array.from(label.childNodes).filter((n) => n.nodeType === Node.TEXT_NODE && n.textContent?.trim()) : [];
          const texte = label?.querySelector('span') ?? noeuds[0];
          let gauche = Number.POSITIVE_INFINITY;
          if (texte) {
            const range = document.createRange();
            range.selectNodeContents(texte);
            gauche = range.getBoundingClientRect().left;
          }
          return { largeur: boite.width, hauteur: boite.height, ecart: gauche - boite.right, libelle: label?.textContent?.trim() ?? '' };
        }));
        for (const mesure of mesures) {
          expect.soft(mesure.libelle).not.toBe('');
          expect.soft(mesure.largeur, mesure.libelle).toBeLessThanOrEqual(20);
          expect.soft(mesure.hauteur, mesure.libelle).toBeLessThanOrEqual(20);
          expect.soft(mesure.ecart, `${mesure.libelle} : libellé après la case`).toBeGreaterThanOrEqual(-1);
          expect.soft(mesure.ecart, `${mesure.libelle} : libellé collé`).toBeLessThanOrEqual(12);
        }
        const nombre = await page.getByTestId('reglage-taille').boundingBox();
        expect(nombre).not.toBeNull();
        expect(nombre!.width, 'documents par page : largeur de nombre, pas de page').toBeLessThanOrEqual(200);
      });

      test('menu réductible et choix conservé', async ({ page }) => {
        await ouvrir(page, '/bibliotheque', theme);
        const menu = page.getByTestId('menu');
        const bouton = page.getByRole('button', { name: /menu/i }).filter({ visible: true }).first();
        await expect(bouton).toBeVisible();
        await expect(bouton).toHaveAttribute('aria-expanded', 'true');
        const avant = (await menu.boundingBox())!.width;
        await bouton.click();
        await expect(bouton).toHaveAttribute('aria-expanded', 'false');
        const apres = (await menu.boundingBox())!.width;
        expect(apres).toBeLessThan(avant);
        expect(apres).toBeGreaterThanOrEqual(40);
        await page.reload();
        await expect(bouton).toHaveAttribute('aria-expanded', 'false');
        expect((await menu.boundingBox())!.width).toBeCloseTo(apres, 0);
        await bouton.click();
        await expect(bouton).toHaveAttribute('aria-expanded', 'true');
        await expect(page.getByTestId('menu-bibliotheque')).toBeVisible();
      });

      test('bibliothèque : arbre réglable, colonnes et en-tête fixe', async ({ page }) => {
        await ouvrir(page, '/bibliotheque', theme);
        const arbre = page.getByTestId('arbre-dossiers');
        await expect(arbre).toBeVisible();
        const deborde = await arbre.evaluate((el) => el.scrollWidth > el.clientWidth + 1);
        expect.soft(deborde, 'aucun ascenseur horizontal dans les dossiers').toBe(false);
        const separateur = page.getByRole('separator').filter({ visible: true }).first();
        await expect(separateur).toHaveAttribute('aria-orientation', 'vertical');
        const avant = (await arbre.boundingBox())!.width;
        await separateur.focus();
        await page.keyboard.press('ArrowRight');
        expect((await arbre.boundingBox())!.width, 'réglage de largeur au clavier').toBeGreaterThan(avant);
        await page.keyboard.press('ArrowLeft');

        const liste = page.getByTestId('liste-documents');
        await expect(liste.locator('tbody tr').first()).toBeVisible();
        const colonnes = (await liste.locator('thead th').allTextContents()).map((s) => s.trim());
        for (const nom of ['Titre', 'Date', 'Émetteur', 'Type', 'Dossier', 'Pages']) {
          expect.soft(colonnes, `colonne ${nom}`).toContain(nom);
        }
        expect.soft(colonnes).not.toContain('Actions');
        const selection = liste.locator('thead input[type="checkbox"]');
        expect((await selection.boundingBox())!.width).toBeLessThanOrEqual(20);
        const volume = await liste.evaluate((el) => {
          const ligne = el.querySelector('tbody tr');
          if (!ligne) throw new Error('aucune ligne de semis');
          const tbody = ligne.parentElement!;
          // Exerce le défilement avec le rendu d'une vraie ligne du semis.
          for (let i = 0; i < 60; i++) tbody.append(ligne.cloneNode(true));
          let corps: HTMLElement | null = el.parentElement;
          while (corps && !(/auto|scroll/.test(getComputedStyle(corps).overflowY) && corps.scrollHeight > corps.clientHeight)) corps = corps.parentElement;
          if (!corps) throw new Error('aucun corps défilant pour la liste');
          const th = el.querySelector('thead th')!;
          const hautAvant = th.getBoundingClientRect().top;
          corps.scrollTop = 250;
          return { hautAvant, hauteurCorps: corps.clientHeight, hautApres: th.getBoundingClientRect().top };
        });
        expect.soft(volume.hauteurCorps, 'la liste occupe la hauteur utile').toBeGreaterThan(taille.height / 2);
        expect.soft(Math.abs(volume.hautAvant - volume.hautApres), 'l’en-tête reste fixe pendant le défilement').toBeLessThanOrEqual(1);
        await expect(page.getByTestId('pagination')).toBeVisible();
        const compteHaut = page.getByTestId('compte-documents');
        expect.soft(await compteHaut.isVisible(), 'le total est uniquement en bas').toBe(false);
      });

      test('tableau de bord sans navigation locale en double', async ({ page }) => {
        await ouvrir(page, '/tableau-de-bord', theme);
        const ecran = page.getByTestId('ecran-tableau-de-bord');
        await expect(ecran).toBeVisible();
        const doublons = ecran.locator('nav[aria-label="Raccourcis"]:visible');
        await expect(doublons).toHaveCount(0);
        await expect(page.getByTestId('tb-a-classer-liste')).toContainText('E2E document à classer');
        const liens = ecran.locator('[data-testid^="tb-document-"]');
        expect(await liens.count()).toBeGreaterThan(0);
        for (const lien of await liens.all()) {
          expect.soft((await lien.textContent())?.trim(), 'le titre est le lien de la pièce').not.toBe('Ouvrir la fiche');
        }
      });

      test('métadonnées : aide des options en infobulle', async ({ page }) => {
        await ouvrir(page, '/metadonnees', theme);
        await expect(page.locator('label[for="champ-options"]')).toHaveText('Options ⓘ');
        await expect(page.getByTestId('champ-options-aide')).toHaveAttribute('title', /liste sans liste nommée.*une valeur par ligne/i);
        await expect(page.getByTestId('champ-options-aide')).toHaveAttribute('tabindex', '0');
        await expect(page.getByTestId('champ-options')).toBeVisible();
      });
    });
  }
}
