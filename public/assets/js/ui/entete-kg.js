/**
 * En-tête commun des écrans transposés : notifications natives et dialogues.
 * Aucun Bootstrap, aucun style posé par le script : les classes viennent de kg.css.
 */
(() => {
  'use strict';

  const notifications = document.querySelector('[data-action="notifications"]');
  const panneau = document.getElementById('notifications-communes');
  if (notifications && panneau) {
    const fermer = () => {
      panneau.hidden = true;
      notifications.setAttribute('aria-expanded', 'false');
    };
    notifications.addEventListener('click', (evenement) => {
      evenement.stopPropagation();
      const ouvert = panneau.hidden;
      panneau.hidden = !ouvert;
      notifications.setAttribute('aria-expanded', ouvert ? 'true' : 'false');
    });
    document.addEventListener('click', (evenement) => {
      if (panneau.hidden) return;
      if (panneau.contains(evenement.target) || notifications === evenement.target) return;
      fermer();
    });
    document.addEventListener('keydown', (evenement) => {
      if (evenement.key === 'Escape' && !panneau.hidden) {
        fermer();
        notifications.focus();
      }
    });
    panneau.querySelector('[data-action="notifications-fermer"]')?.addEventListener('click', fermer);
  }

  // Les menus natifs (details) se referment quand on choisit une entrée ou quand on clique ailleurs.
  for (const menu of document.querySelectorAll('details.kg-menu')) {
    menu.addEventListener('click', (evenement) => {
      if (evenement.target.closest('a, button:not(summary)')) menu.open = false;
    });
  }
  document.addEventListener('click', (evenement) => {
    for (const menu of document.querySelectorAll('details.kg-menu[open]')) {
      if (!menu.contains(evenement.target)) menu.open = false;
    }
  });

  // ---- Autocomplétion de la recherche globale ------------------------------------------------
  // Le serveur rend les N premiers résultats RÉELS, dans le même périmètre de droits que
  // `/recherche` (aucun titre inventé, aucune fuite d'un document non lisible). Choisir une
  // suggestion ouvre le document ; « Voir tous les résultats » lance la recherche.
  const formulaireRecherche = document.querySelector('[data-testid="recherche-globale"]');
  const champGlobal = formulaireRecherche?.querySelector('input[name="q"]');
  if (formulaireRecherche && champGlobal) {
    const liste = document.createElement('div');
    liste.className = 'kg-suggestions';
    liste.id = 'suggestions-globales';
    liste.setAttribute('role', 'listbox');
    liste.setAttribute('aria-label', 'Suggestions de recherche');
    liste.dataset.testid = 'suggestions-globales';
    liste.hidden = true;
    formulaireRecherche.appendChild(liste);
    champGlobal.setAttribute('role', 'combobox');
    champGlobal.setAttribute('aria-autocomplete', 'list');
    champGlobal.setAttribute('aria-expanded', 'false');
    champGlobal.setAttribute('aria-controls', liste.id);

    let suggestions = [];
    let actif = -1;
    let minuterie = 0;
    let requete = 0;

    const fermer = () => {
      liste.hidden = true;
      champGlobal.setAttribute('aria-expanded', 'false');
      champGlobal.removeAttribute('aria-activedescendant');
      actif = -1;
    };
    const choisir = (index) => {
      const it = suggestions[index];
      if (!it) return;
      window.location.assign('/documents/' + Number(it.id));
    };
    const surligner = (index) => {
      actif = index;
      for (const option of liste.querySelectorAll('[role="option"]')) {
        const choisi = Number(option.dataset.index) === actif;
        option.setAttribute('aria-selected', choisi ? 'true' : 'false');
        if (choisi) champGlobal.setAttribute('aria-activedescendant', option.id);
      }
      const choisi = liste.querySelector('[role="option"][aria-selected="true"]');
      if (choisi) choisi.scrollIntoView({ block: 'nearest' });
    };
    const dessiner = () => {
      liste.replaceChildren();
      suggestions.forEach((it, index) => {
        const option = document.createElement('button');
        option.type = 'button';
        option.id = 'suggestion-globale-' + index;
        option.dataset.index = String(index);
        option.dataset.testid = 'suggestion-' + Number(it.id);
        option.setAttribute('role', 'option');
        option.setAttribute('aria-selected', 'false');
        const titre = document.createElement('span');
        titre.className = 'kg-suggestion__titre';
        titre.textContent = String(it.titre || '');
        const meta = document.createElement('span');
        meta.className = 'kg-suggestion__meta';
        meta.textContent = [it.type, it.emetteur, it.date].filter((v) => typeof v === 'string' && v !== '').join(' · ');
        option.append(titre, meta);
        option.addEventListener('mousedown', (evenement) => evenement.preventDefault());
        option.addEventListener('click', () => choisir(index));
        option.addEventListener('mousemove', () => surligner(index));
        liste.appendChild(option);
      });
      const tout = document.createElement('button');
      tout.type = 'button';
      tout.className = 'kg-suggestion kg-suggestion--tout';
      tout.dataset.testid = 'suggestions-tout';
      tout.textContent = 'Voir tous les résultats';
      tout.addEventListener('mousedown', (evenement) => evenement.preventDefault());
      tout.addEventListener('click', () => {
        window.location.assign('/recherche?q=' + encodeURIComponent(champGlobal.value.trim()));
      });
      liste.appendChild(tout);
      liste.hidden = false;
      champGlobal.setAttribute('aria-expanded', 'true');
    };
    const charger = async () => {
      const q = champGlobal.value.trim();
      if (q.length < 2) {
        fermer();
        return;
      }
      const mien = ++requete;
      try {
        const reponse = await fetch('/api/v1/recherche/suggestions?q=' + encodeURIComponent(q), {
          headers: { Accept: 'application/json' },
        });
        if (!reponse.ok || mien !== requete) return;
        const donnees = await reponse.json();
        if (mien !== requete) return;
        suggestions = Array.isArray(donnees.suggestions) ? donnees.suggestions : [];
        if (suggestions.length === 0) {
          fermer();
          return;
        }
        actif = -1;
        dessiner();
      } catch {
        fermer();
      }
    };

    champGlobal.addEventListener('input', () => {
      window.clearTimeout(minuterie);
      minuterie = window.setTimeout(charger, 180);
    });
    champGlobal.addEventListener('keydown', (evenement) => {
      if (liste.hidden) return;
      const options = suggestions.length;
      if (evenement.key === 'ArrowDown') {
        evenement.preventDefault();
        surligner((actif + 1) % options);
      } else if (evenement.key === 'ArrowUp') {
        evenement.preventDefault();
        surligner((actif - 1 + options) % options);
      } else if (evenement.key === 'Enter' && actif >= 0) {
        evenement.preventDefault();
        choisir(actif);
      } else if (evenement.key === 'Escape') {
        fermer();
      }
    });
    champGlobal.addEventListener('blur', () => {
      window.setTimeout(() => {
        if (!formulaireRecherche.contains(document.activeElement)) fermer();
      }, 120);
    });
    formulaireRecherche.addEventListener('submit', fermer);
    document.addEventListener('click', (evenement) => {
      if (!formulaireRecherche.contains(evenement.target)) fermer();
    });
  }
})();
