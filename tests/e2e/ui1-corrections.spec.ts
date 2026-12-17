import { test, expect, type Browser, type Page } from '@playwright/test';
import { execFileSync, spawn, type ChildProcess } from 'node:child_process';
import { createServer } from 'node:net';
import fs from 'node:fs';
import path from 'node:path';

/**
 * Lot dc-ui1 : les sept constats d'interface du 17.12, chacun protégé par un parcours ciblé.
 * Fonds synthétique isolé (`var/oracles/ui1/documents`), base `gedv2_test` uniquement.
 */

const RACINE = process.cwd();
const ORACLE = path.join(RACINE, 'var', 'oracles', 'ui1');
const FONDS = path.join(ORACLE, 'documents');

type Preparation = {
  compte: string;
  mot: string;
  waelti: number;
  waelti_titre: string;
  releve: number;
  contrat_entretien: number;
  contrat_maintenance: number;
  courrier: number;
  defilement: number[];
  version: number;
};

let serveur: ChildProcess | undefined;
let base = '';
let prep: Preparation;

async function portLibre(): Promise<number> {
  return new Promise((resolve, reject) => {
    const sonde = createServer();
    sonde.once('error', reject);
    sonde.listen(0, '127.0.0.1', () => {
      const adresse = sonde.address();
      const port = typeof adresse === 'object' && adresse !== null ? adresse.port : 0;
      sonde.close(() => resolve(port));
    });
  });
}

async function attendreSante(url: string): Promise<void> {
  for (let essai = 0; essai < 100; essai++) {
    try {
      const reponse = await fetch(`${url}/sante`);
      if (reponse.ok) return;
    } catch {
      // amorçage du serveur PHP
    }
    await new Promise((r) => setTimeout(r, 100));
  }
  throw new Error('le serveur du parcours ui1 n’a pas démarré');
}

const ENV = () => ({ ...process.env, DB_NAME: 'gedv2_test', APP_ENV: 'test', STORAGE_ROOT: FONDS, EXIGER_VOLUME_SEPARE: '0' });

function preparer(): Preparation {
  return JSON.parse(execFileSync('php', ['tests/e2e/preparer-ui1.php'], { cwd: RACINE, env: ENV() }).toString()) as Preparation;
}

async function pageConnectee(browser: Browser, viewport = { width: 1440, height: 900 }): Promise<{ page: Page; fermer: () => Promise<void> }> {
  const contexte = await browser.newContext({ baseURL: base, viewport, locale: 'fr-CH' });
  const page = await contexte.newPage();
  await page.goto('/connexion');
  await page.getByTestId('identifiant-connexion').fill(prep.compte);
  await page.getByTestId('mot-de-passe-connexion').fill(prep.mot);
  await page.getByTestId('action-connexion').click({ timeout: 15_000 });
  await expect(page).toHaveURL(/\/a-traiter$/, { timeout: 15_000 });
  await page.waitForLoadState('load');
  return { page, fermer: () => contexte.close() };
}

function contraste(couleur: string, fond: string): number {
  const rgb = (valeur: string): [number, number, number] => {
    const m = valeur.match(/rgba?\((\d+),\s*(\d+),\s*(\d+)/i);
    if (!m) throw new Error('couleur illisible : ' + valeur);
    return [Number(m[1]), Number(m[2]), Number(m[3])];
  };
  const luminance = (c: [number, number, number]): number => {
    const canal = c.map((v) => {
      const s = v / 255;
      return s <= 0.03928 ? s / 12.92 : ((s + 0.055) / 1.055) ** 2.4;
    });
    return 0.2126 * canal[0] + 0.7152 * canal[1] + 0.0722 * canal[2];
  };
  const a = luminance(rgb(couleur));
  const b = luminance(rgb(fond));
  return (Math.max(a, b) + 0.05) / (Math.min(a, b) + 0.05);
}

test.describe.configure({ mode: 'serial' });

test.beforeAll(async () => {
  fs.mkdirSync(ORACLE, { recursive: true });
  const port = await portLibre();
  base = `http://127.0.0.1:${port}`;
  serveur = spawn('php', ['-d', 'opcache.enable=0', '-S', `127.0.0.1:${port}`, '-t', 'public', 'public/index.php'], {
    cwd: RACINE,
    env: ENV(),
    stdio: 'ignore',
  });
  await attendreSante(base);
});

test.afterAll(() => {
  serveur?.kill();
  execFileSync('php', ['tests/e2e/nettoyer-ui1.php'], { cwd: RACINE, env: ENV() });
});

test.beforeEach(() => {
  prep = preparer();
});

test('Ctrl K : suggestions lisibles, sans chevauchement ni blanc sur blanc, avec le champ matché', async ({ browser }) => {
  const { page, fermer } = await pageConnectee(browser, { width: 1366, height: 768 });
  try {
    await page.goto('/documents');
    await page.getByTestId('recherche-globale-champ').fill('pelle');
    const liste = page.getByTestId('suggestions-globales');
    await expect(liste).toBeVisible();
    const option = liste.locator('[role="option"]').filter({ hasText: 'Facture 2026-118' }).first();
    await expect(option).toBeVisible();
    await expect(option).toHaveClass(/kg-suggestion/);

    const mesure = await option.evaluate((el) => {
      const r = (n: Element) => {
        const b = n.getBoundingClientRect();
        return { top: b.top, bottom: b.bottom, left: b.left, right: b.right };
      };
      const titre = el.querySelector('.kg-suggestion__titre');
      const meta = el.querySelector('.kg-suggestion__meta');
      const champ = el.querySelector('.kg-suggestion__champ');
      if (!titre || !meta || !champ) throw new Error('structure de suggestion incomplète');
      return {
        display: getComputedStyle(el).display,
        direction: getComputedStyle(el).flexDirection,
        option: r(el), titre: r(titre), meta: r(meta), champ: r(champ),
        couleurTitre: getComputedStyle(titre).color,
        fondOption: getComputedStyle(el).backgroundColor,
        champTexte: (champ.textContent || '').trim(),
        largeurVue: window.innerWidth,
        largeurDocument: document.documentElement.scrollWidth,
      };
    });
    expect(mesure.display).toBe('flex');
    expect(mesure.direction).toBe('column');
    expect(mesure.titre.bottom).toBeLessThanOrEqual(mesure.meta.top + 1);
    expect(mesure.meta.bottom).toBeLessThanOrEqual(mesure.champ.top + 1);
    expect(mesure.option.left).toBeGreaterThanOrEqual(0);
    expect(mesure.option.right).toBeLessThanOrEqual(mesure.largeurVue);
    expect(mesure.largeurDocument).toBeLessThanOrEqual(mesure.largeurVue);
    expect(mesure.champTexte).toContain('Texte du document');
    expect(contraste(mesure.couleurTitre, mesure.fondOption), 'contraste du titre de suggestion').toBeGreaterThanOrEqual(4.5);

    const options = await liste.locator('[role="option"]').evaluateAll((elements) => elements.map((el) => {
      const b = el.getBoundingClientRect();
      return { top: b.top, bottom: b.bottom };
    }));
    for (let i = 1; i < options.length; i++) {
      expect(options[i].top, 'deux suggestions ne se chevauchent pas').toBeGreaterThanOrEqual(options[i - 1].bottom - 1);
    }
  } finally {
    await fermer();
  }
});

test('Documents : un clic sur le NOM de Facture (qui n’a que des sous-dossiers) montre ses sous-dossiers', async ({ browser }) => {
  const { page, fermer } = await pageConnectee(browser);
  try {
    await page.goto('/documents?dossier=2026&ouvert=' + encodeURIComponent('2026,2026/Contrat'));
    const arbre = page.getByTestId('explorateur-arbre');
    const facture = arbre.locator('[role="treeitem"][data-chemin="2026/Facture"]');
    await expect(facture).toBeVisible();
    // Règle du 17.12 (ui3) : le compteur de l'arbre = documents contenus, sous-dossiers compris (Divers est vide).
    await expect(facture).toHaveAttribute('data-compte', '2');

    await facture.locator('.arbre-nom').click();
    await expect(page).toHaveURL(/dossier=2026%2FFacture/);

    const lignes = page.locator('[role="grid"] .ligne-dossier');
    await expect(lignes).toHaveCount(3);
    await expect(lignes.filter({ hasText: 'Fournisseurs' })).toHaveCount(1);
    await expect(lignes.filter({ hasText: 'Clients' })).toHaveCount(1);
    await expect(lignes.filter({ hasText: 'Divers' })).toHaveCount(1);
    await expect(page.getByText('Ce dossier ne contient aucun document.')).toHaveCount(0);
  } finally {
    await fermer();
  }
});

test('Compteurs : éléments au pluriel, filtre Autres complet, libellés de classement distincts', async ({ browser }) => {
  const { page, fermer } = await pageConnectee(browser);
  try {
    await page.goto('/documents?dossier=2026');
    const grille = page.locator('[role="grid"]');
    const ligneContrat = grille.locator('.ligne-dossier').filter({ hasText: 'Contrat' });
    const ligneFacture = grille.locator('.ligne-dossier').filter({ hasText: 'Facture' });
    await expect(ligneContrat).toContainText('2 éléments');
    await expect(ligneFacture).toContainText('3 éléments');
    await expect(grille).not.toContainText(/2 élément(?!s)/);

    await page.goto('/a-traiter');
    await page.waitForLoadState('load');
    const pastille = (index: number) => page.getByTestId(`filtre-a-traiter-${index}`);
    await expect(pastille(1)).toHaveText('Tous 5');
    await expect(pastille(2)).toHaveText('Factures 1');
    await expect(pastille(3)).toHaveText('Relevés 1');
    await expect(pastille(4)).toHaveText('Courriers 1');
    await expect(pastille(7)).toHaveText('Autres 2');
    await expect(page.getByTestId('bilan-auto')).toContainText('Classés automatiquement (total)');

    await pastille(7).click();
    const file = page.locator('[data-testid="file-a-traiter"] [data-testid^="file-item-"]');
    await expect(file).toHaveCount(2);

    await page.goto('/tableau-de-bord');
    await page.waitForLoadState('load');
    await expect(page.locator('body')).toContainText('Classés cette semaine');
  } finally {
    await fermer();
  }
});

test('Titre extrait : la facture Waelti s’intitule Facture 2026-118, jamais la ligne IBAN', async ({ browser }) => {
  const { page, fermer } = await pageConnectee(browser);
  try {
    expect(prep.waelti_titre).toBe('Facture 2026-118');
    await page.goto(`/documents/${prep.waelti}`);
    await expect(page.locator('main h1')).toHaveText('Facture 2026-118');
    await expect(page.locator('main h1')).not.toContainText('IBAN');
    await expect(page.locator('main h1')).not.toContainText('Payable');
  } finally {
    await fermer();
  }
});

test('Fiche : Retour restaure dossier, filtres, sélection et défilement ; Plus d’actions n’apparaît qu’une fois', async ({ browser }) => {
  const { page, fermer } = await pageConnectee(browser);
  try {
    await page.goto('/documents?dossier=2026%2FD%C3%A9filement&q=Document&type=Facture');
    await page.waitForLoadState('load');
    const grille = page.locator('[role="grid"]');
    await expect(page.locator('[data-testid^="explorateur-document-"]')).toHaveCount(30);
    await page.locator('input[data-case]').first().check();
    await expect(page.getByTestId('barre-selection')).toBeVisible();

    const avant = await grille.evaluate((el) => { el.scrollTop = 420; return Math.round(el.scrollTop); });
    expect(avant).toBeGreaterThan(100);
    const cible = await page.evaluate(() => {
      const zone = document.querySelector('[role="grid"]');
      if (!zone) return null;
      const zr = zone.getBoundingClientRect();
      for (const ligne of zone.querySelectorAll('[data-testid^="explorateur-document-"]')) {
        const b = ligne.getBoundingClientRect();
        if (b.top > zr.top + 40 && b.bottom < zr.bottom - 10) {
          return { x: b.left + Math.min(180, b.width / 2), y: b.top + b.height / 2 };
        }
      }
      return null;
    });
    expect(cible).not.toBeNull();
    await page.mouse.dblclick(cible!.x, cible!.y);
    await expect(page).toHaveURL(new RegExp(`/documents/\\d+$`));

    const retour = page.getByTestId('fiche-retour');
    await expect(retour).toBeVisible();
    const href = await retour.getAttribute('href');
    expect(href).toContain('/documents?');
    expect(href).toContain('dossier=2026%2FD%C3%A9filement');
    expect(href).toContain('q=Document');
    expect(href).toContain('type=Facture');
    expect(href).toContain('sel=');
    expect(href).toContain(`defilement=${avant}`);

    await retour.click();
    await expect(page).toHaveURL(/\/documents\?/);
    await page.waitForLoadState('load');
    await expect(page).toHaveURL(/dossier=2026%2FD%C3%A9filement/);
    await expect(page).toHaveURL(/q=Document/);
    await expect(page).toHaveURL(/type=Facture/);
    await expect(page.locator('input[data-case]:checked')).toHaveCount(1);
    await expect(page.getByTestId('barre-selection')).toBeVisible();
    await expect.poll(async () => page.locator('[role="grid"]').evaluate((el) => Math.round(el.scrollTop)))
      .toBeGreaterThanOrEqual(avant - 4);

    // Le bloc « Plus d'actions » n'est rendu que sous l'onglet Propriétés, une seule fois.
    await page.goto(`/documents/${prep.version}`);
    await expect(page.getByTestId('fiche-actions')).toHaveCount(1);
    await page.getByTestId('onglet-versions').click();
    await expect(page).toHaveURL(/onglet=Versions/);
    await expect(page.getByTestId('fiche-actions')).toHaveCount(0);

    // Le même bouton Retour ramène aussi à l'écran Recherche avec sa requête et son filtre.
    await page.goto('/recherche?q=ChaufTech');
    await page.waitForLoadState('load');
    await page.getByTestId(`resultat-${prep.contrat_entretien}`).dblclick();
    await expect(page).toHaveURL(new RegExp(`/documents/${prep.contrat_entretien}$`));
    await page.getByTestId('fiche-retour').click();
    await expect(page).toHaveURL(/\/recherche\?q=ChaufTech/);
    await expect(page.getByTestId(`resultat-${prep.contrat_entretien}`)).toBeVisible();
  } finally {
    await fermer();
  }
});

test('Recherche : “pelle” montre le champ et l’extrait surlignés, écarte le relevé qui ne dit qu’“appelle”', async ({ browser }) => {
  const { page, fermer } = await pageConnectee(browser);
  try {
    await page.goto('/recherche?q=pelle');
    await page.waitForLoadState('load');
    const resultat = page.getByTestId(`resultat-${prep.waelti}`);
    await expect(resultat).toBeVisible();
    const raison = page.getByTestId(`resultat-raison-${prep.waelti}`);
    await expect(raison).toContainText('Texte du document');
    await expect(resultat.locator('mark').filter({ hasText: /pelle/i }).first()).toBeVisible();
    await expect(page.getByTestId(`resultat-${prep.releve}`)).toHaveCount(0);

    await page.goto('/recherche?q=ChaufTech');
    await page.waitForLoadState('load');
    const resultatEmetteur = page.getByTestId(`resultat-${prep.contrat_entretien}`);
    await expect(resultatEmetteur).toBeVisible();
    await expect(page.getByTestId(`resultat-raison-${prep.contrat_entretien}`)).toContainText('Émetteur');
    await expect(resultatEmetteur.locator('mark').filter({ hasText: /ChaufTech/i }).first()).toBeVisible();
  } finally {
    await fermer();
  }
});

test('Versions : “Restaurer” absent de la version courante ; v2 puis v1 restaurée devient v3 sans rien perdre', async ({ browser }) => {
  const { page, fermer } = await pageConnectee(browser);
  try {
    const v2 = path.join(ORACLE, 'v2.pdf');
    fs.writeFileSync(v2, '%PDF-1.4\n% ui1 v2 synthétique\n%%EOF\n');
    await page.goto(`/documents/${prep.version}`);
    // Lot dc-essentiel : « Nouvelle version » est un geste secondaire du menu « Plus ».
    await page.getByTestId('document-menu-plus').click();
    await page.getByTestId('action-nouvelle-version').click();
    await expect(page.getByTestId('dialogue-nouvelle-version')).toBeVisible();
    await page.getByTestId('document-fichier-version').setInputFiles(v2);
    await page.getByTestId('document-envoyer-version').click();
    await page.getByTestId('onglet-versions').click();
    await expect(page).toHaveURL(/onglet=Versions/);

    // La version courante v2 est Téléchargeable, SANS geste Restaurer ; v1 l'est directement.
    await expect(page.getByTestId('telecharger-version-2')).toBeVisible();
    await expect(page.getByTestId('restaurer-version-2')).toHaveCount(0);
    await expect(page.getByTestId('restaurer-version-1')).toBeVisible();
    await expect(page.getByRole('button', { name: 'Restaurer', exact: true })).toHaveCount(1);

    await page.getByTestId('restaurer-version-1').click();
    await expect(page.getByTestId('version-succes')).toContainText('v3');

    await page.getByTestId('onglet-versions').click();
    await expect(page).toHaveURL(/onglet=Versions/);
    // v3 est courante (Télécharger, pas de Restaurer) ; v2 et v1 restent visibles et restaurables.
    await expect(page.getByTestId('telecharger-version-3')).toBeVisible();
    await expect(page.getByTestId('restaurer-version-3')).toHaveCount(0);
    await expect(page.getByTestId('restaurer-version-2')).toHaveCount(1);
    await expect(page.getByTestId('restaurer-version-1')).toHaveCount(1);
    await expect(page.getByRole('button', { name: 'Restaurer', exact: true })).toHaveCount(2);
    await expect(page.locator('body')).toContainText('Nouvelle version déposée');
    await expect(page.locator('body')).toContainText('contenu archivé');
  } finally {
    await fermer();
  }
});
