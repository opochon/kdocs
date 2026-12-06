import { test, expect } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { connecter, attendreChargement } from './connexion';

/**
 * Oracle E2E du lot v5-documents : le scénario de CONFLIT de versions, vu par l'ÉCRAN.
 *
 * La préparation (`tests/e2e/preparer-conflit.php`) joue les gestes serveur : document Word v1,
 * extraction par testeur, dépôt de la v2 par « marie », réintégration de la copie de testeur. Le
 * parcours vérifie ensuite ce que l'utilisateur VOIT et ce que chaque décision fait :
 *   - la fiche montre le fichier source .docx et l'aperçu PDF généré, l'extraction en cours ;
 *   - l'écran Conflit montre les deux versions (auteur, heure, commentaire, changements) ;
 *   - les quatre issues sont proposées ; « Déposer ma copie » crée v3 et garde v1/v2 ;
 *   - « Garder la version de l'autre » laisse v2 courante et archive ma copie dans l'historique ;
 *   - « Demander à l'auteur » trace la demande et conserve ma copie ;
 *   - « Fusionner dans Word » rend un .docx de comparaison, sans rien modifier.
 *
 * Données synthétiques uniquement ; base `gedv2_test` ; aucun identifiant de client.
 */

const RACINE = process.cwd();

type Preparation = {
  document: number;
  conflit: string;
  version_base: number;
  version_autre: number;
  extraction_depuis?: string;
  copie: string;
  chemin: string;
  ma_copie?: string;
  etape?: string;
};

function preparer(avantReintegration = false): Preparation {
  const args = ['tests/e2e/preparer-conflit.php'];
  if (avantReintegration) args.push('--avant-reintegration');
  return JSON.parse(execFileSync('php', args, {
    cwd: RACINE,
    env: { ...process.env, DB_NAME: 'gedv2_test', APP_ENV: 'test', STORAGE_ROOT: 'tests/corpus/apercu/documents' },
  }).toString()) as Preparation;
}

test.describe('Documents — Fiche Word et conflit de versions', () => {
  test('la fiche montre le .docx source, l’aperçu PDF généré et l’extraction en cours', async ({ page }) => {
    const prep = preparer();
    await connecter(page);
    await page.goto(`/documents/${prep.document}?vue=classique`);

    // Fichier source Word et aperçu PDF généré : deux informations distinctes.
    await expect(page.getByTestId('document-fichier')).toContainText('.docx');
    await expect(page.getByTestId('document-apercu-pdf')).toContainText('aperçu PDF généré');
    // Extrait par VOUS (testeur) jusqu'à une heure, pas par un autre compte.
    await expect(page.getByTestId('document-extraction-etat')).toContainText('Extrait par vous jusqu’à');
    // La copie modifiée peut être réintégrée, et l'écran de conflit est accessible.
    await expect(page.getByTestId('action-reintegrer')).toBeVisible();
    await expect(page.getByTestId('document-conflit-lien')).toBeVisible();
    await page.getByTestId('document-conflit-lien').click();
    await expect(page).toHaveURL(new RegExp(`/documents/${prep.document}/conflit/${prep.conflit}$`));
  });

  test('la réintégration depuis la fiche ouvre le Conflit sans perdre ma copie', async ({ page }) => {
    // Scénario joué PAR L'ÉCRAN : v1 extraite par testeur, v2 déposée par « marie », puis testeur
    // réintègre sa copie modifiée depuis la fiche. Rien ne doit être écrasé.
    const prep = preparer(true);
    expect(prep.etape).toBe('avant_reintegration');
    expect(prep.ma_copie).toBeTruthy();
    await connecter(page);
    await page.goto(`/documents/${prep.document}?vue=classique`);

    await expect(page.getByTestId('document-extraction-etat')).toContainText('Extrait par vous');
    await page.getByTestId('action-reintegrer').click();
    await expect(page.getByTestId('dialogue-reintegrer')).toBeVisible();
    await page.getByTestId('document-fichier-reintegrer').setInputFiles(prep.ma_copie!);
    await page.getByTestId('document-commentaire-reintegration').fill('ma réintégration depuis la fiche');
    await page.getByTestId('action-reintegrer-envoyer').click();

    // L'écran Conflit s'ouvre : la v2 de Marie est toujours courante, ma copie est conservée.
    await expect(page).toHaveURL(new RegExp(`/documents/${prep.document}/conflit/`));
    await expect(page.getByTestId('conflit-bandeau')).toContainText('votre copie est conservée');
    // L'heure affichée est celle de l'EXTRACTION (décalée de 2 h par la préparation), pas celle de
    // la réintégration : le bandeau ne ment pas sur le déroulé.
    expect(prep.extraction_depuis).toBeTruthy();
    await expect(page.getByTestId('conflit-bandeau')).toContainText(
      `extrait le document à ${prep.extraction_depuis!.slice(11, 16)}`);
    await expect(page.getByTestId('conflit-version-autre')).toContainText('marie@gedv2.test');
    await expect(page.getByTestId('conflit-version-autre')).toContainText('version courante');
    await expect(page.getByTestId('conflit-version-mienne')).toContainText('ma réintégration depuis la fiche');
    await expect(page.getByTestId('conflit-copie-mienne')).toBeVisible();
  });

  test('l’écran Conflit montre les deux versions, leurs changements et les quatre issues', async ({ page }) => {
    const prep = preparer();
    await connecter(page);
    await page.goto(`/documents/${prep.document}/conflit`);

    await expect(page.getByTestId('conflit-bandeau')).toContainText('a enregistré une version pendant que vous travailliez');
    expect(prep.extraction_depuis).toBeTruthy();
    await expect(page.getByTestId('conflit-bandeau')).toContainText(
      `extrait le document à ${prep.extraction_depuis!.slice(11, 16)}`);
    await expect(page.getByTestId('conflit-version-autre')).toContainText('marie@gedv2.test');
    await expect(page.getByTestId('conflit-version-autre')).toContainText('délais revus avec le prestataire');
    await expect(page.getByTestId('conflit-version-mienne')).toContainText('Votre copie');
    await expect(page.getByTestId('conflit-version-mienne')).toContainText('durée et confidentialité');
    // Les changements par rapport à la version de départ sont rendus mot à mot.
    await expect(page.getByTestId('conflit-changements-autre')).toContainText('Art. 4 Délais d’intervention');
    await expect(page.getByTestId('conflit-changements-autre').locator('del').first()).toContainText('quatre');
    await expect(page.getByTestId('conflit-changements-autre').locator('ins').first()).toContainText('deux');
    await expect(page.getByTestId('conflit-changements-mien')).toContainText('Art. 2 Durée');
    await expect(page.getByTestId('conflit-changements-mien')).toContainText('deux ans');
    // Les quatre issues, dont la fusion dans Word.
    for (const action of ['fusionner', 'deposer', 'garder', 'demander']) {
      await expect(page.getByTestId(`conflit-action-${action}`)).toBeVisible();
    }
    await expect(page.getByTestId('conflit-historique-note')).toContainText('restent dans l’historique des versions');
  });

  test('déposer ma copie crée v3 et garde les trois textes dans l’historique', async ({ page }) => {
    const prep = preparer();
    await connecter(page);
    await page.goto(`/documents/${prep.document}/conflit`);
    await page.getByTestId('conflit-action-deposer').click();

    await expect(page).toHaveURL(new RegExp('/documents/' + prep.document + '($|[?])'));
    await expect(page.getByTestId('conflit-succes')).toContainText('v3');
    // Le retour PRG rend la fiche classique : ses onglets sont des onglets Bootstrap, posés par
    // `bootstrap.bundle.min.js` en fin de page. Cliquer avant la fin du chargement laissait le
    // panneau « Versions » masqué alors que ses lignes existent (même règle que le parcours
    // « édition depuis le poste », tests/e2e/edition-serveur.spec.ts). On attend donc `load`,
    // sans changer ce que le parcours vérifie.
    await attendreChargement(page);
    await page.getByTestId('onglet-versions').click();
    // v1 (départ), v2 (Marie), v3 (ma copie) : trois lignes, trois textes.
    await expect(page.getByTestId('version-ligne-1')).toBeVisible();
    await expect(page.getByTestId('version-ligne-2')).toContainText('marie@gedv2.test');
    await expect(page.getByTestId('version-ligne-3')).toContainText('durée et confidentialité');
    await expect(page.getByTestId('version-ligne-3')).toBeVisible();
  });

  test('garder la version de l’autre laisse v2 courante et archive ma copie', async ({ page }) => {
    const prep = preparer();
    await connecter(page);
    await page.goto(`/documents/${prep.document}/conflit`);
    await page.getByTestId('conflit-action-garder').click();

    await expect(page.getByTestId('conflit-succes')).toContainText('votre copie est conservée');
    // Retour PRG sur la fiche classique : ses onglets sont posés par `bootstrap.bundle.min.js`
    // en fin de page (même attente que le parcours « déposer ma copie » et que
    // `tests/e2e/edition-serveur.spec.ts`).
    await attendreChargement(page);
    await page.getByTestId('onglet-versions').click();
    await expect(page.getByTestId('version-ligne-2')).toContainText('marie@gedv2.test');
    // Ma copie reste dans l'historique, téléchargeable, même si v2 est courante.
    await expect(page.getByTestId('version-ligne-copie')).toContainText('Votre copie conservée');
    await expect(page.getByTestId('telecharger-copie-conflit')).toBeVisible();
    await expect(page.getByTestId('document-version-courante')).toContainText('v2');
  });

  test('demander à l’auteur trace la demande et conserve ma copie', async ({ page }) => {
    const prep = preparer();
    await connecter(page);
    await page.goto(`/documents/${prep.document}/conflit`);
    await page.getByTestId('conflit-action-demander').click();

    await expect(page.getByTestId('conflit-etat')).toContainText('Demande envoyée à marie@gedv2.test');
    await expect(page.getByTestId('conflit-demande-envoyee')).toBeVisible();
    await expect(page.getByTestId('conflit-copie-mienne')).toBeVisible();
  });

  test('fusionner dans Word rend un .docx de comparaison sans modifier le fonds', async ({ page }) => {
    const prep = preparer();
    await connecter(page);
    await page.goto(`/documents/${prep.document}/conflit`);

    const base = test.info().project.use.baseURL ?? 'http://127.0.0.1:8871';
    const reponse = await page.request.get(`${base}/documents/${prep.document}/conflit/${prep.conflit}/comparaison`);
    expect(reponse.status()).toBe(200);
    expect(reponse.headers()['content-type']).toContain('wordprocessingml.document');
    const corps = await reponse.body();
    expect(corps.length).toBeGreaterThan(500);
    expect(corps.subarray(0, 2).toString()).toBe('PK');
    // Rien n'a été tranché : l'écran de conflit propose toujours les quatre issues.
    await page.reload();
    await expect(page.getByTestId('conflit-action-fusionner')).toBeVisible();
  });
});
