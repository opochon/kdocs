/**
 * En-tête COMMUN des pages de la maquette (lot v5-e2e-documents).
 *
 * Les gabarits ne portent qu'un lien « Nouveau » vers /deposer. L'ancien en-tête
 * (partiels/entete.twig) portait aussi le menu « + Nouveau » (importer des fichiers ou un
 * dossier), le lien « N° d'archive » et une vraie mécanique de notifications. Ces gestes sont
 * rebranchés ici, une seule fois, pour toutes les pages : aucun gabarit n'est retouché.
 *
 * Aucune nouvelle couleur : les valeurs sont celles de la maquette (#0f6cbd, #fff…).
 */
(() => {
  'use strict';

  const entete = document.querySelector('header[data-testid="entete"]');
  if (!entete) return;

  const $ = (selecteur, racine) => (racine || document).querySelector(selecteur);

  /** 1. « + Nouveau » : le lien vers /deposer reste, un déclencheur ouvre les trois gestes. */
  const lienNouveau = entete.querySelector('[data-testid="entete-nouveau"]');
  if (lienNouveau && !entete.querySelector('[data-testid="depot-global-nouveau"]')) {
    const declencheur = document.createElement('button');
    declencheur.type = 'button';
    declencheur.setAttribute('data-testid', 'depot-global-nouveau');
    declencheur.setAttribute('data-action', 'depot-menu');
    declencheur.setAttribute('aria-label', 'Autres façons d’ajouter');
    declencheur.setAttribute('aria-expanded', 'false');
    declencheur.textContent = '▾';
    declencheur.style.cssText = 'height:32px;border:0;border-radius:4px;background:rgba(255,255,255,.16);'
      + 'color:#fff;font:inherit;padding:0 8px;margin-left:-6px;cursor:pointer';

    const menu = document.createElement('ul');
    menu.setAttribute('data-menu-depot', '');
    menu.hidden = true;
    menu.style.cssText = 'position:fixed;z-index:1200;margin:0;padding:4px 0;list-style:none;'
      + 'background:#fff;color:#242424;border:1px solid #e0e0e0;border-radius:4px;'
      + 'box-shadow:0 8px 24px rgba(0,0,0,.16);font-size:14px;min-width:260px';

    const entree = (testid, libelle, action, icone) => {
      const li = document.createElement('li');
      const bouton = document.createElement('button');
      bouton.type = 'button';
      bouton.setAttribute('data-testid', testid);
      bouton.setAttribute('data-action', testid);
      if (icone) bouton.setAttribute('data-icone', icone);
      bouton.textContent = libelle;
      bouton.style.cssText = 'display:flex;align-items:center;gap:8px;width:100%;text-align:left;border:0;'
        + 'background:transparent;padding:8px 14px;font:inherit;color:#242424;cursor:pointer;white-space:nowrap';
      bouton.addEventListener('click', () => { menu.hidden = true; action(); });
      li.appendChild(bouton);
      menu.appendChild(li);
    };
    const lien = (testid, libelle, href, icone) => {
      const li = document.createElement('li');
      const a = document.createElement('a');
      a.href = href;
      a.setAttribute('data-testid', testid);
      if (icone) a.setAttribute('data-icone', icone);
      a.textContent = libelle;
      a.style.cssText = 'display:flex;align-items:center;gap:8px;padding:8px 14px;text-decoration:none;'
        + 'color:#242424;white-space:nowrap';
      li.appendChild(a);
      menu.appendChild(li);
    };
    const separateur = () => {
      const li = document.createElement('li');
      const trait = document.createElement('hr');
      trait.className = 'kg-menu__separateur';
      trait.style.cssText = 'margin:4px 0;border:0;border-top:1px solid #e0e0e0';
      li.appendChild(trait);
      menu.appendChild(li);
    };

    entree('depot-global-fichiers', 'Importer des fichiers', () => {
      const champ = $('[data-depot-champ]');
      if (champ) champ.click();
    }, 'deposer');
    entree('depot-global-dossier', 'Importer un dossier', () => {
      const champ = $('[data-depot-champ-dossier]');
      if (champ) champ.click();
    }, 'dossier');
    separateur();
    lien('cadre-nouveau-dossier', 'Nouveau dossier', '/documents?creer=dossier', 'dossier');

    declencheur.addEventListener('click', (evenement) => {
      evenement.stopPropagation();
      const rect = declencheur.getBoundingClientRect();
      menu.style.top = Math.round(rect.bottom + 4) + 'px';
      menu.style.left = Math.round(Math.max(8, rect.right - 260)) + 'px';
      menu.hidden = !menu.hidden;
      declencheur.setAttribute('aria-expanded', menu.hidden ? 'false' : 'true');
    });
    document.addEventListener('click', (evenement) => {
      if (!menu.hidden && !menu.contains(evenement.target) && evenement.target !== declencheur) {
        menu.hidden = true;
        declencheur.setAttribute('aria-expanded', 'false');
      }
    });

    lienNouveau.insertAdjacentElement('afterend', declencheur);
    document.body.appendChild(menu);
  }

  // 2. « N° d'archive » : le lien du pied de diagnostic commun (`cadre-maquette-bas.twig`)
  //    suffit. Ne pas en ajouter un second dans l'en-tête : deux repères `menu-asn`
  //    casseraient le mode strict des parcours.

  /** 3. Notifications : le bouton de la maquette n'avait aucun mécanisme. */
  const notifications = entete.querySelector('[data-testid="entete-notifications"]')
    || entete.querySelector('button[aria-label="Notifications"]');
  if (notifications) {
    notifications.setAttribute('data-action', 'notifications');
    notifications.setAttribute('aria-expanded', 'false');
    let panneau = document.querySelector('[data-testid="notifications-panneau-maquette"]');
    if (!panneau) {
      panneau = document.createElement('aside');
      panneau.setAttribute('data-testid', 'notifications-panneau-maquette');
      panneau.hidden = true;
      panneau.style.cssText = 'position:fixed;right:16px;top:56px;z-index:1200;width:320px;'
        + 'background:#fff;border:1px solid #e0e0e0;border-radius:6px;padding:14px;'
        + 'box-shadow:0 8px 24px rgba(0,0,0,.16);font-size:14px;color:#242424';
      panneau.innerHTML = '<strong style="display:block;margin-bottom:6px">Notifications</strong>'
        + '<p style="margin:0 0 10px;color:#616161">Consultez les documents et les étapes qui demandent votre attention.</p>'
        + '<a href="/a-traiter" style="display:block;padding:4px 0;color:#0f6cbd">À traiter</a>'
        + '<a href="/workflows" style="display:block;padding:4px 0;color:#0f6cbd">Workflows</a>';
      document.body.appendChild(panneau);
    }
    notifications.addEventListener('click', (evenement) => {
      evenement.stopPropagation();
      panneau.hidden = !panneau.hidden;
      notifications.setAttribute('aria-expanded', panneau.hidden ? 'false' : 'true');
    });
    document.addEventListener('click', (evenement) => {
      if (!panneau.hidden && !panneau.contains(evenement.target) && evenement.target !== notifications) {
        panneau.hidden = true;
        notifications.setAttribute('aria-expanded', 'false');
      }
    });
  }

  // 4. « Nouveau dossier » de l'arbre : le geste est porté par main-maquette.js, qui ouvre le
  // dialogue réel et poste sur /explorateur/dossier. Ce fichier ne pose AUCUN gestionnaire
  // concurrent : l'ancien renvoi vers /documents?creer=dossier ne créait rien.
})();
