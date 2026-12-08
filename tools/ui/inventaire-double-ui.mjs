#!/usr/bin/env node
/**
 * Fabrique l'inventaire committé `docs/maquette/DOUBLE-UI.json` à partir de la mesure DOM
 * (`var/double-ui.json`, produite par `mesurer-double-ui.mjs`).
 *
 *   node tools/ui/inventaire-double-ui.mjs --mesure var/double-ui.json --sortie docs/maquette/DOUBLE-UI.json
 *
 * L'inventaire est GELÉ après ce lot : la garde `tests/e2e/double-ui.spec.ts` lit le fichier
 * committé, jamais ce générateur. On ne le régénère pas pour faire passer une garde : il ne peut
 * que décroître (`plafond` par écran).
 *
 * Chaque action reçoit un état :
 *   - `porter`     : fonction réelle de l'écran encore servie uniquement par le classique ;
 *   - `abandonner` : doublon de navigation/décor, ou fonction déjà produite par le JS du défaut ;
 *   - `portee`     : réservé aux lots qui RETIRENT le chemin classique (aucune dans ce lot).
 */
import { readFileSync, writeFileSync } from 'node:fs';
import { resolve } from 'node:path';

const args = Object.fromEntries(process.argv.slice(2).reduce((acc, a, i, t) => (
  a.startsWith('--') ? [...acc, [a.slice(2), t[i + 1] && !t[i + 1].startsWith('--') ? t[i + 1] : '1']] : acc
), []));
const RACINE = resolve(import.meta.dirname, '../..');
const mesure = JSON.parse(readFileSync(resolve(RACINE, args.mesure || 'var/double-ui.json'), 'utf8'));
const sortie = resolve(RACINE, args.sortie || 'docs/maquette/DOUBLE-UI.json');

/** Classification argumentée d'une action résiduelle. */
function classer(ecran, action) {
  const cle = action.cle;
  const nav = /lien-section-|lien-sources-distantes|lien-appareils|lien-partages-externes|lien-admin|lien-catalogue|lien-droits-dossier|partage-voir-liens|depot-courrier-oauth/.test(cle);
  if (nav) return ['abandonner', 'lien de navigation vers un écran ou une route déjà atteignable ; aucun geste propre.'];
  if (/^geste:testid:action-retour$/.test(cle)) return ['abandonner', 'retour à la liste : navigation déjà offerte par le rail.'];
  if (/visionneuse-(zoom|rotation)|^geste:texte:[+−×]$|apercu-pdf-/.test(cle)) {
    return ['abandonner', 'contrôle de la visionneuse du défaut : même fonction servie par `visionneuse.js` sous un autre repère.'];
  }

  if (ecran === 'ATraiter') {
    if (cle.includes('edition-') || cle.startsWith('form:POST /a-traiter/')) {
      return ['porter', 'geste d’édition des pages (rotation, scission, fusion, retrait, annulation) absent du défaut.'];
    }
    return ['abandonner', 'déposer des documents : route /deposer déjà offerte par l’en-tête et le rail.'];
  }

  if (ecran === 'Application') {
    if (/^form:POST \/archives\/verifier|^form:POST \/depot-fileserver\/scanner|^form:POST \/instantanes\/(prendre|relever)/.test(cle)) {
      return ['abandonner', 'formulaire d’un widget d’un autre écran, présent dans la vue classique complète.'];
    }
    if (cle === 'geste:testid:application-verifier') return ['abandonner', 'lien « Vérifier » vers /application : simple rechargement de l’écran.'];
    if (cle.startsWith('form:') || /configuration-enregistrer|emetteur-ajouter|emplacement-ajouter|reconstruction-lancer|sauvegarde-/.test(cle)) {
      return ['porter', 'configuration, émetteurs, emplacements, sauvegarde ou reconstruction réels, absents du défaut.'];
    }
    return ['abandonner', 'lien de section : navigation déjà offerte par le rail.'];
  }

  if (ecran === 'Archives') {
    if (/archives-detail-certificat|archives-gel-juridique/.test(cle)) return ['porter', 'geste de la fiche d’archive (certificat, gel) absent du défaut.'];
    return ['abandonner', 'onglet, filtre ou recherche déjà servis par le défaut (`archives-maquette.js`).'];
  }

  if (ecran === 'Concepteur') {
    if (cle === 'geste:testid:action-retour') return ['abandonner', 'retour à la liste des workflows : navigation.'];
    return ['porter', 'éditeur graphique complet (outils, états, essai, enregistrement) absent du défaut.'];
  }

  if (ecran === 'DepotSurveille') {
    if (/depot-source-regler/.test(cle)) return ['abandonner', 'lien de réglage de source : navigation dans la même page.'];
    return ['porter', 'dépôt de fichiers ou test de source absent du défaut.'];
  }

  if (ecran === 'Fiche') {
    if (/onglet-métadonnées|onglet-partager/.test(cle)) return ['abandonner', 'onglet déjà présent dans le défaut sous `onglet-metadonnees` / bouton Partager.'];
    if (/^form:POST/.test(cle) || /enregistrer|envoyer|restaurer-version|version-menu|onglet-relations/.test(cle)) {
      return ['porter', 'formulaire ou action avancée de la fiche (version, note, lien, partage, relation) absente du défaut.'];
    }
    return ['abandonner', 'doublon de la visionneuse ou de la navigation.'];
  }

  if (ecran === 'Instantanes') {
    if (/appliquer-periode|instantanes-filtrer|audit-configurer|^form:POST \/instantanes\/audit\/configurer/.test(cle)) {
      return ['porter', 'période, filtre ou configuration d’audit absents du défaut.'];
    }
    return ['abandonner', 'onglet, puce, menu ou action déjà produits par `instantanes-maquette.js` / `instantanes.js` ou par Bootstrap.'];
  }

  if (ecran === 'Main') {
    if (/documents-vue-|partager-copier|version-|acces-|action-appliquer-masse|action-creer-vue|action-enregistrer-vue|colonnes-tout-afficher|deplacer-valider|documents-filtres-effacer|documents-renommer|dossier-creer|renommer-valider|supprimer-confirmer/.test(cle)) {
      return ['porter', 'commande réelle de la bibliothèque (sélection, vues, versions, accès, renommage) absente du défaut.'];
    }
    return ['abandonner', 'formulaire dynamique ou contrôle PDF déjà produit par `main-maquette.js` / `visionneuse.js`.'];
  }

  if (ecran === 'Metadonnees') {
    if (/menu-type-/.test(cle)) return ['abandonner', 'menu « … » d’une ligne de type ; la ligne elle-même porte déjà l’action.'];
    return ['porter', 'formulaire ou action d’administration des métadonnées absent du défaut.'];
  }

  if (ecran === 'Partages') {
    return ['abandonner', 'formulaire placeholder `action="#"` de l’ancien écran ; les gestes réels sont dans `partages-maquette.js`.'];
  }

  if (ecran === 'Personnes') {
    return ['abandonner', 'doublon du défaut : `personnes-maquette.js` porte Inviter/Modifier/Réinitialiser/Désactiver sous d’autres repères.'];
  }

  if (ecran === 'Recherche') {
    if (/details-recherche|action-colonnes/.test(cle)) return ['porter', 'volet de détails ou configuration des colonnes absents du défaut.'];
    return ['abandonner', 'doublon de `recherche-maquette.js` (menus de ligne, tri, filtre, formulaire de vue).'];
  }

  if (ecran === 'Reglages') {
    if (/reglage-onglet-(securite|vues|permissions)/.test(cle)) return ['porter', 'section Sécurité, Vues ou Permissions absente de la page par défaut.'];
    if (/reglage-onglet-/.test(cle)) return ['abandonner', 'section déjà présente dans la page par défaut (profil, affichage, notifications, absence).'];
    return ['abandonner', 'doublon du bouton `enregistrer` de `reglages-maquette.js`.'];
  }

  if (ecran === 'Workflows') {
    if (/^(lien-admin|lien-catalogue)$/.test(cle.replace(/^geste:testid:/, ''))) return ['abandonner', 'navigation vers les routes d’administration/catalogue.'];
    if (/detail-circuit|editer-circuit|menu-editer-circuit/.test(cle)) return ['abandonner', 'doublon du lien `circuit-<id>` qui ouvre déjà l’éditeur dans le défaut.'];
    return ['porter', 'circuit, règle ou gabarit réel absent du défaut.'];
  }

  return ['porter', 'fonction absente du rendu par défaut.'];
}

const ecrans = {};
let total = 0;
for (const ecran of mesure.ecrans) {
  const actions = (ecran.actions_residuelles || []).map((action) => {
    const [etat, motif] = classer(ecran.ecran, action);
    return { cle: action.cle, libelle: action.texte || action.cle, etat, motif };
  });
  total += actions.length;
  ecrans[ecran.ecran] = {
    defaut: ecran.defaut,
    classique: ecran.classique,
    plafond: actions.length,
    actions,
  };
}

const inventaire = {
  lot: 'v5-double-ui-1',
  date: '2026-12-08',
  mesure: 'docs/rapports/v5-double-ui-1.md',
  commande: 'node tools/ui/mesurer-double-ui.mjs --base http://127.0.0.1:8871 --sortie var/double-ui.json',
  lecture: 'Actions présentes dans le DOM de l’URL classique, absentes du défaut, et dont aucune trace n’est produite par un script chargé par le défaut. Les testids dynamiques sont normalisés ({n}, {jeton}).',
  etats: {
    porter: 'fonction réelle de l’écran encore servie uniquement par le classique.',
    abandonner: 'doublon de navigation/décor ou fonction déjà produite par le JS du défaut.',
    portee: 'réservé aux lots qui retirent le chemin classique ; aucune action dans ce lot.',
  },
  total,
  ecrans,
};

writeFileSync(sortie, JSON.stringify(inventaire, null, 2) + '\n');
console.log(`Inventaire écrit : ${sortie} — ${total} action(s), ${Object.keys(ecrans).length} écran(s).`);
