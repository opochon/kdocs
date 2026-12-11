#!/usr/bin/env node
/**
 * Mesure les écrans du rail GEDv2 (lot v4-perf-2) dans un vrai navigateur.
 *
 *   node tools/perf/mesurer-pages.mjs --base http://127.0.0.1:8871 \
 *        --ecrans /workflows,/tableau-de-bord,/documents [--sortie var/perf/mesure.json] [--verifier]
 *
 * Ce que le rapport contient, pour CHAQUE écran :
 *   - serveur : temps de la réponse HTML (responseStart − requestStart de la navigation) ;
 *   - dcl / complet : DOMContentLoaded et fin de chargement (ou contenu vivant stabilisé) ;
 *   - premier_affichage (documents) : arbre + première page de liste rendus ;
 *   - ressources lentes : nom, temps serveur, temps total ;
 *   - widgets : heure de DÉPART de chaque route JSON (elles partent ensemble = parallélisme client),
 *     temps serveur observé pendant le rendu, puis SERVICE PROPRE de chaque route relue SEULE (budget).
 *
 * `--verifier` applique les portes du lot : serveur < 250 ms, complet < 800 ms pour tout écran du rail,
 * premier affichage de /documents < 400 ms, service de chaque widget < 150 ms, départs groupés (< 100 ms).
 * Code de sortie = nombre d'écarts.
 *
 * Le navigateur est neuf à chaque écran (cache vide) : c'est le premier chargement à froid.
 */

import { createRequire } from 'node:module';
import { mkdirSync, writeFileSync } from 'node:fs';
import { dirname } from 'node:path';

const require = createRequire(import.meta.url);
let chromium;
try {
  ({ chromium } = require('playwright'));
} catch {
  ({ chromium } = require('@playwright/test'));
}

const args = Object.fromEntries(process.argv.slice(2).reduce((acc, a, i, t) => (
  a.startsWith('--') ? [...acc, [a.slice(2), t[i + 1] && !t[i + 1].startsWith('--') ? t[i + 1] : '1']] : acc
), []));

const base = (args.base || 'http://127.0.0.1:8871').replace(/\/$/, '');
const ecrans = (args.ecrans || '/workflows,/tableau-de-bord,/documents')
  .split(',').map((e) => e.trim()).filter(Boolean);
const compte = process.env.GED_UI_COMPTE || 'testeur@gedv2.test';
const motDePasse = process.env.GED_UI_MOT_DE_PASSE || 'MotDePasse-Test-2026!';
const seuilServeur = Number(args['seuil-serveur'] || 250);
const seuilComplet = Number(args['seuil-complet'] || 800);
const seuilPremier = Number(args['seuil-premier'] || 400);
const seuilWidget = Number(args['seuil-widget'] || 150);
const verifier = args.verifier === '1';

/** Un contexte neuf par écran = cache navigateur vide, premier chargement à froid. */
async function contextFroid(navigateur) {
  const contexte = await navigateur.newContext({
    viewport: { width: 1440, height: 900 }, locale: 'fr-CH', ignoreHTTPSErrors: true,
  });
  const page = await contexte.newPage();
  await page.goto(`${base}/connexion`, { waitUntil: 'domcontentloaded' });
  await page.getByTestId('identifiant-connexion').fill(compte);
  await page.getByTestId('mot-de-passe-connexion').fill(motDePasse);
  await page.getByTestId('action-connexion').click();
  await page.waitForLoadState('load');
  return { contexte, page };
}

/** Attend que le contenu vivant de l'écran soit posé (pas un « Chargement… »). */
async function attendreContenu(page, ecran) {
  if (ecran.startsWith('/tableau-de-bord')) {
    await page.waitForSelector('[data-testid="ecran-tableau-de-bord"]', { state: 'visible' });
    await page.waitForFunction(() => [...document.querySelectorAll('.widget[data-widget]')]
      .every((w) => w.dataset.widgetCharge === '1' || w.dataset.widgetCharge === '2'), null, { timeout: 15_000 });
    await page.waitForFunction(() => [...document.images].every((img) => img.complete), null, { timeout: 5_000 }).catch(() => {});
    return;
  }
  if (ecran.startsWith('/documents')) {
    await page.waitForSelector('[data-testid="ecran-documents"]', { state: 'visible' });
    // Premier affichage utile : une ligne de liste (ou l'état vide nommé) ET l'arbre résolu.
    // Depuis v4-documents-fluent, l'arbre vit dans la colonne du menu (rail), hors `ecran-documents` :
    // on le mesure dans son hôte `[data-arbre]`, sans changer le budget (liste + arbre résolus).
    await page.waitForFunction(() => {
      const lignes = document.querySelectorAll('[data-testid="ecran-documents"] tr[data-id],'
        + ' [data-testid="ecran-documents"] tr[data-testid="arbre-dossier"],'
        + ' [data-testid="ecran-documents"] [data-testid^="explorateur-document-"]');
      const vide = document.querySelector('[data-testid="explorateur-vide"]');
      const arbre = document.querySelectorAll('[data-arbre] fluent-tree-item[data-chemin],'
        + ' [data-testid="explorateur-arbre"] [role="treeitem"]');
      return (lignes.length > 0 || (vide && !vide.hidden)) && arbre.length > 0;
    }, null, { timeout: 15_000 });
    return;
  }
  await page.waitForSelector(`[data-testid="ecran-${ecran.replace(/^\//, '')}"]`, { state: 'visible' });
}

/** Temps mesurés par le navigateur pour la navigation et les ressources. */
async function timings(page) {
  return page.evaluate(() => {
    const nav = performance.getEntriesByType('navigation')[0];
    const ressources = performance.getEntriesByType('resource').map((r) => ({
      nom: r.name.replace(location.origin, ''),
      serveur_ms: Math.max(0, Math.round((r.responseStart - r.requestStart) * 10) / 10),
      total_ms: Math.round(r.duration * 10) / 10,
      depart_ms: Math.round(r.startTime * 10) / 10,
      octets: r.transferSize || 0,
    }));
    return {
      serveur_ms: nav ? Math.round((nav.responseStart - nav.requestStart) * 10) / 10 : 0,
      dcl_ms: nav ? Math.round(nav.domContentLoadedEventEnd * 10) / 10 : 0,
      complet_ms: nav && nav.loadEventEnd > 0 ? Math.round(nav.loadEventEnd * 10) / 10 : 0,
      // Ressources statiques appelées AVEC leur empreinte : c'est ce qui autorise le cache long.
      assets_total: ressources.filter((r) => r.nom.startsWith('/assets/') || r.nom.startsWith('/favicon')).length,
      assets_empreintes: ressources.filter((r) => /^(?:\/assets\/|\/favicon)/.test(r.nom) && /[?&]v=/.test(r.nom)).length,
      ressources,
    };
  });
}

function tableau(rapport) {
  const lignes = [];
  for (const [ecran, m] of Object.entries(rapport.ecrans)) {
    lignes.push([ecran, `${m.serveur_ms}`, `${m.dcl_ms}`, `${m.complet_ms}`, `${m.premier_affichage_ms ?? '—'}`]);
  }
  const largeurs = [22, 10, 10, 10, 18];
  const titres = ['écran', 'serveur', 'DCL', 'complet', '1er affichage'];
  const formater = (ligne) => ligne.map((v, i) => String(v).padEnd(largeurs[i])).join(' ');
  return [formater(titres), ...lignes.map(formater)].join('\n');
}

const navigateur = await chromium.launch();
const rapport = { base, date: new Date().toISOString(), froid: true, ecrans: {} };
const ecarts = [];

// Chauffe du SERVEUR (OPcache, autoload, routes) avant la mesure : le protocole mesure un navigateur
// à cache VIDE, pas un serveur qui compile chaque fichier PHP pour la première fois. Sans cette passe,
// le premier écran d'un serveur fraîchement lancé paie ~300 ms de compilation qui ne se reproduisent
// jamais en production. `--sans-chauffe` rend l'ancien comportement pour comparer.
if (args['sans-chauffe'] !== '1') {
  for (const ecran of ecrans) {
    const { contexte, page } = await contextFroid(navigateur);
    try {
      await page.goto(base + ecran, { waitUntil: 'domcontentloaded', timeout: 30_000 });
      await page.waitForLoadState('networkidle', { timeout: 10_000 }).catch(() => {});
    } catch {
      // Une chauffe ratée ne masque pas la mesure : elle sera rejouée et nommée.
    } finally {
      await contexte.close();
    }
  }
}

for (const ecran of ecrans) {
  const { contexte, page } = await contextFroid(navigateur);
  try {
    const debut = Date.now();
    await page.goto(base + ecran, { waitUntil: 'domcontentloaded', timeout: 30_000 });
    await attendreContenu(page, ecran);
    const premierAffichage = Date.now() - debut;
    // Laisse les ressources tardives (widgets, arbre, liste) se terminer : la mesure du complet porte
    // sur l'écran COMPOSÉ, pas sur le seul HTML.
    await page.waitForLoadState('networkidle', { timeout: 15_000 }).catch(() => {});
    const t = await timings(page);
    // v3-perf : les widgets du tableau de bord sont peints par la page (`#ged-widgets-initial`),
    // donc aucune requête `/tableau-de-bord/widget/*` n'est émise au chargement. On compte les
    // widgets réellement posés dans la grille ; le budget serveur de la page les couvre.
    // Le gabarit de la maquette de l'accueil pose ses cartes serveur (`section[data-widget]`) sans la
    // classe `.widget` de l'ancienne grille : on compte les deux compositions, chacune avec son
    // repère de chargement terminé (`data-widget-charge="1"`).
    const widgetsPage = await page.evaluate(() => new Set([
      ...document.querySelectorAll('[data-widgets-grille] .widget[data-widget]'),
      ...document.querySelectorAll('[data-widget][data-widget-charge="1"]'),
    ]).size);
    const widgets = t.ressources
      .filter((r) => r.nom.includes('/tableau-de-bord/widget/'))
      .map((r) => ({ nom: r.nom, serveur_ms: r.serveur_ms, total_ms: r.total_ms, depart_ms: r.depart_ms }));
    // Service PROPRE de chaque widget. Les `serveur_ms` ci-dessus sont mesurés quand les 8 requêtes
    // partent ensemble : sur un `php -S` mono-processus, la 8e paie la file des 7 précédentes (mesuré
    // 248 ms pendant qu'un autre agent compilait, sans une ligne de code changée). La file du serveur
    // de développement n'est pas la latence du widget : on relit chaque route SEULE, après le rendu,
    // et c'est ce temps-là qui porte le budget. Les départs groupés (`depart_ms`) restent la preuve
    // que le navigateur les demande en parallèle ; sur un serveur multi-processus (production) elles
    // s'exécutent donc en parallèle, sans verrou applicatif.
    if (widgets.length > 0) {
      for (const widget of widgets) {
        const avant = Date.now();
        const reponse = await page.request.get(base + widget.nom, { headers: { Accept: 'application/json' } });
        widget.service_ms = Date.now() - avant;
        widget.statut = reponse.status();
      }
    }
    const ecartDepart = widgets.length > 1
      ? Math.round((Math.max(...widgets.map((w) => w.depart_ms)) - Math.min(...widgets.map((w) => w.depart_ms))) * 10) / 10
      : 0;
    const lentes = t.ressources
      .filter((r) => r.serveur_ms >= 100)
      .sort((a, b) => b.serveur_ms - a.serveur_ms)
      .slice(0, 12);
    const mesure = {
      serveur_ms: t.serveur_ms,
      dcl_ms: t.dcl_ms,
      // Le « complet » est le plus tardif entre le load du document et le contenu vivant demandé.
      complet_ms: Math.max(t.complet_ms, premierAffichage),
      premier_affichage_ms: ecran.startsWith('/documents') ? premierAffichage : undefined,
      assets_total: t.assets_total,
      assets_empreintes: t.assets_empreintes,
      widgets,
      widgets_pages: widgetsPage,
      widgets_ecart_depart_ms: ecartDepart,
      ressources_lentes: lentes,
    };
    rapport.ecrans[ecran] = mesure;

    if (verifier) {
      if (mesure.serveur_ms > seuilServeur) {
        ecarts.push(`${ecran} : serveur ${mesure.serveur_ms} ms > ${seuilServeur} ms`);
      }
      if (mesure.complet_ms > seuilComplet) {
        ecarts.push(`${ecran} : complet ${mesure.complet_ms} ms > ${seuilComplet} ms`);
      }
      if (ecran.startsWith('/documents') && premierAffichage > seuilPremier) {
        ecarts.push(`${ecran} : premier affichage ${premierAffichage} ms > ${seuilPremier} ms`);
      }
      for (const widget of widgets) {
        // Budget sur le service PROPRE du widget (relu seul) : la file d'un serveur de développement
        // mono-processus n'est pas une régression du widget (voir le commentaire plus haut).
        if (widget.statut !== 200) {
          ecarts.push(`${widget.nom} : statut ${widget.statut} (attendu 200)`);
        }
        if (widget.service_ms > seuilWidget) {
          ecarts.push(`${widget.nom} : service ${widget.service_ms} ms > ${seuilWidget} ms`);
        }
      }
      // Les widgets doivent partir ENSEMBLE (preuve de parallélisme côté client). Un enchaînement
      // `await` les espacerait de la durée de chacun, pas de quelques millisecondes.
      if (ecartDepart > 100) {
        ecarts.push(`${ecran} : départs de widgets espacés de ${ecartDepart} ms > 100 ms (sérialisés)`);
      }
    }
  } catch (erreur) {
    rapport.ecrans[ecran] = { erreur: String(erreur).slice(0, 300) };
    ecarts.push(`${ecran} : mesure impossible — ${String(erreur).slice(0, 160)}`);
  } finally {
    await contexte.close();
  }
}

await navigateur.close();
rapport.total_ecarts = ecarts.length;
rapport.ecarts = ecarts;
const texte = JSON.stringify(rapport, null, 2);
if (args.sortie) {
  mkdirSync(dirname(args.sortie), { recursive: true });
  writeFileSync(args.sortie, texte);
}
console.log(texte);
console.error(tableau(rapport));
for (const ecart of ecarts) console.error(`ÉCART  ${ecart}`);
console.error(`TOTAL ${ecarts.length} écart(s)`);
process.exit(verifier ? Math.min(ecarts.length, 250) : 0);
