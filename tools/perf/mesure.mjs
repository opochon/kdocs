/**
 * Mesure réelle d'un écran GEDv2 : temps serveur (requestStart→responseEnd), DOMContentLoaded,
 * réseau au repos (networkidle), nombre et poids des requêtes. Aucune donnée inventée : tout vient
 * de la navigation timing du navigateur et des entrées de ressources de la page mesurée.
 */

/** Écrans suivis par le lot v3-perf (le vérificateur et le banc e2e partagent cette liste). */
export const ECRANS = [
  { id: 'tableau-de-bord', chemin: '/tableau-de-bord' },
  { id: 'corbeille', chemin: '/corbeille' },
  { id: 'journaux', chemin: '/journaux' },
  { id: 'documents', chemin: '/documents' },
];

export const BUDGETS = {
  serveurMaxMs: 250,
  networkidleMedianMs: 800,
};

/** Connexion au compte synthétique de recette (APP_ENV=test). */
export async function connecter(page) {
  await page.goto('/connexion', { waitUntil: 'domcontentloaded' });
  await page.getByTestId('identifiant-connexion').fill('testeur@gedv2.test');
  await page.getByTestId('mot-de-passe-connexion').fill('MotDePasse-Test-2026!');
  await page.getByTestId('action-connexion').click({ timeout: 15_000 });
  await page.waitForURL(/\/a-traiter$/, { timeout: 15_000 });
}

/** Mesure un chargement complet et rend les temps en millisecondes. */
export async function mesurerChargement(page, chemin) {
  const debut = Date.now();
  // Le statut HTTP fait partie de la mesure : un temps relevé sur une page en erreur ne vaut pas
  // validation. `goto` rend la réponse finale (redirections suivies).
  const reponse = await page.goto(chemin, { waitUntil: 'domcontentloaded' });
  const statut = reponse ? reponse.status() : 0;
  const domContentLoaded = Date.now() - debut;
  await page.waitForLoadState('networkidle');
  const networkidle = Date.now() - debut;

  const navigation = await page.evaluate(() => {
    const n = performance.getEntriesByType('navigation')[0];
    const ressources = performance.getEntriesByType('resource');
    let poids = 0;
    if (n && typeof n.encodedBodySize === 'number') poids += n.encodedBodySize;
    for (const r of ressources) {
      if (typeof r.encodedBodySize === 'number') poids += r.encodedBodySize;
    }
    return {
      serveur: n ? Math.max(0, n.responseEnd - n.requestStart) : 0,
      domContentLoaded: n ? Math.max(0, n.domContentLoadedEventEnd - n.startTime) : 0,
      requetes: ressources.length,
      poids,
      statut: n ? 200 : 0,
    };
  });

  return {
    statut,
    serveur: Math.round(navigation.serveur * 10) / 10,
    domContentLoaded: Math.round(Math.max(domContentLoaded, navigation.domContentLoaded) * 10) / 10,
    networkidle: Math.round(networkidle * 10) / 10,
    requetes: navigation.requetes,
    poidsOctets: Math.round(navigation.poids),
  };
}

export function mediane(valeurs) {
  const triees = [...valeurs].sort((a, b) => a - b);
  const milieu = Math.floor(triees.length / 2);
  return triees.length % 2 === 0
    ? Math.round(((triees[milieu - 1] + triees[milieu]) / 2) * 10) / 10
    : triees[milieu];
}

/** Résume 5 chargements : médiane ET max, jamais une seule moyenne qui cache le pic. */
export function resumer(chargements) {
  const serveur = chargements.map((c) => c.serveur);
  const networkidle = chargements.map((c) => c.networkidle);
  return {
    chargements,
    statuts: [...new Set(chargements.map((c) => c.statut))].sort((a, b) => a - b),
    serveurMedianMs: mediane(serveur),
    serveurMaxMs: Math.max(...serveur),
    domMedianMs: mediane(chargements.map((c) => c.domContentLoaded)),
    domMaxMs: Math.max(...chargements.map((c) => c.domContentLoaded)),
    networkidleMedianMs: mediane(networkidle),
    networkidleMaxMs: Math.max(...networkidle),
    requetes: mediane(chargements.map((c) => c.requetes)),
    poidsOctets: mediane(chargements.map((c) => c.poidsOctets)),
  };
}

/**
 * Vérifie les budgets du lot (réponse 2xx, serveur max, networkidle médian) et nomme chaque
 * dépassement. Un statut hors 2xx invalide la mesure : il est refusé même si les temps sont bons.
 */
export function verifierBudgets(resultats, budgets = BUDGETS) {
  const depassements = [];
  for (const resultat of resultats) {
    for (const statut of resultat.statuts ?? []) {
      if (statut < 200 || statut >= 300) {
        depassements.push(`${resultat.id} : statut HTTP ${statut}`);
      }
    }
    if (resultat.serveurMaxMs >= budgets.serveurMaxMs) {
      depassements.push(
        `${resultat.id} : temps serveur max ${resultat.serveurMaxMs} ms >= ${budgets.serveurMaxMs} ms`,
      );
    }
    if (resultat.networkidleMedianMs >= budgets.networkidleMedianMs) {
      depassements.push(
        `${resultat.id} : networkidle médian ${resultat.networkidleMedianMs} ms >= ${budgets.networkidleMedianMs} ms`,
      );
    }
  }
  return depassements;
}
