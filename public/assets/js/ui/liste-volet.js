// K-GED — liste + volet de détails, sans dépendance (modèle SharePoint / M-Files).
//
// Contrat de balisage (aucune donnée métier ici) :
//   [data-liste-volet]                 racine de l'écran
//   tr[data-ligne="<id>"]              ligne sélectionnable, data-actif="0|1" et data-titre-volet
//   [data-selection]                   case/radio de sélection de la ligne
//   [data-action-selection="…"]        bouton de la barre, désactivé tant qu'aucune ligne n'est choisie
//   [data-form-selection]              formulaire d'action sur la sélection ; ses champs
//                                      [data-remplir="id"] et [data-remplir="actif-inverse"] sont remplis
//   [data-volet] / [data-volet-contenu] / [data-volet-titre] / [data-volet-vide] / [data-volet-fermer]
//   template[data-volet-modele="<id>"]           détail d'une ligne
//   template[data-volet-modele="<id>-modifier"]  formulaire d'édition d'une ligne
//   template[data-volet-modele="creation"]       formulaire de création
//   [data-volet-ouvrir="<id|creation>"]          ouvre le volet ; data-volet-mode="modifier" ouvre l'édition
//   [data-filtre-liste]                          filtre côté client sur le texte visible des lignes
//   [data-volet][hidden]                         volet fermé au chargement ; son parent reçoit la
//                                                classe .volet-ouvert quand il est affiché
//
// L'état de sélection n'est jamais une donnée métier : il ne vit que dans le DOM. Les mutations
// passent par les formulaires POST déjà protégés par CSRF et par la garde centrale.

const racines = [...document.querySelectorAll('[data-liste-volet]')];

for (const racine of racines) {
  const volet = racine.querySelector('[data-volet]');
  const contenu = volet?.querySelector('[data-volet-contenu]');
  if (!volet || !contenu) continue;

  const titre = volet.querySelector('[data-volet-titre]');
  const vide = contenu.querySelector('[data-volet-vide]');
  const lignes = [...racine.querySelectorAll('tr[data-ligne]')];
  const actionsSelection = [...racine.querySelectorAll('[data-action-selection]')];
  const formulairesSelection = [...racine.querySelectorAll('[data-form-selection]')];
  const filtres = [...racine.querySelectorAll('[data-filtre-liste]')];
  let selection = null;

  // Le volet suit l'état réel : ouvert, la grille lui réserve sa colonne ; fermé, la liste prend
  // toute la largeur (sinon une colonne morte de 360 px reste à droite). Le balisage peut poser
  // `hidden` au chargement ; on synchronise la classe dans les deux sens.
  const conteneurVolet = volet.parentElement;
  const etatVolet = (ouvert) => {
    volet.hidden = !ouvert;
    conteneurVolet?.classList.toggle('volet-ouvert', ouvert);
  };
  etatVolet(!volet.hidden);

  const modele = (id, mode = 'details') => {
    const suffixe = mode === 'modifier' ? '-modifier' : '';
    return racine.querySelector(`template[data-volet-modele="${String(id)}${suffixe}"]`);
  };

  const debloquer = (ligne) => {
    actionsSelection.forEach((bouton) => {
      bouton.disabled = !ligne;
      if (ligne && bouton.dataset.actionSelection === 'basculer') {
        bouton.textContent = ligne.dataset.actif === '1'
          ? (bouton.dataset.libelleActif || 'Désactiver')
          : (bouton.dataset.libelleInactif || 'Réactiver');
      }
    });
    formulairesSelection.forEach((formulaire) => {
      if (ligne?.dataset.urlSelection) formulaire.setAttribute('action', ligne.dataset.urlSelection);
      formulaire.querySelectorAll('[data-remplir]').forEach((champ) => {
        if (champ.dataset.remplir === 'actif-inverse') {
          champ.value = ligne?.dataset.actif === '1' ? '0' : '1';
        } else {
          // `data-ligne` est l'identité de la ligne ; un data-* homonyme du champ reste prioritaire.
          champ.value = ligne?.dataset[champ.dataset.remplir] ?? ligne?.dataset.ligne ?? '';
        }
      });
    });
  };

  const titreLigne = (ligne) => ligne.dataset.titreVolet
    || ligne.querySelector('[data-titre-ligne]')?.textContent?.trim()
    || 'Détails';

  const eloigner = () => {
    lignes.forEach((ligne) => {
      ligne.setAttribute('aria-selected', 'false');
      const choix = ligne.querySelector('[data-selection]');
      if (choix) choix.checked = false;
    });
    selection = null;
    debloquer(null);
  };

  const afficher = (id, mode = 'details') => {
    const ligne = lignes.find((l) => l.dataset.ligne === String(id));
    if (!ligne) return;
    selection = ligne;
    lignes.forEach((l) => {
      l.setAttribute('aria-selected', String(l === ligne));
      // Cases de sélection : une seule ligne à la fois, comme le volet de détails.
      const coche = l.querySelector('[data-selection]');
      if (coche) coche.checked = l === ligne;
    });
    const source = modele(id, mode);
    contenu.replaceChildren();
    if (source) contenu.append(source.content.cloneNode(true));
    if (titre) titre.textContent = mode === 'modifier' ? `Modifier · ${titreLigne(ligne)}` : titreLigne(ligne);
    debloquer(ligne);
    etatVolet(true);
    contenu.querySelector('input:not([type="hidden"]), select, textarea')?.focus({ preventScroll: true });
  };

  const créer = () => {
    const source = modele('creation');
    eloigner();
    contenu.replaceChildren();
    if (source) contenu.append(source.content.cloneNode(true));
    if (titre) titre.textContent = 'Nouveau';
    etatVolet(true);
    contenu.querySelector('input:not([type="hidden"]), select, textarea')?.focus({ preventScroll: true });
  };

  const fermer = () => {
    eloigner();
    if (vide) {
      contenu.replaceChildren(vide);
      vide.hidden = false;
    } else {
      contenu.replaceChildren();
    }
    if (titre) titre.textContent = 'Détails';
    etatVolet(false);
  };

  lignes.forEach((ligne) => {
    const id = ligne.dataset.ligne;
    ligne.addEventListener('click', (evenement) => {
      // Les gestes de la ligne (menu « … », formulaire, case) gardent leur comportement.
      if (evenement.target.closest('button, a, input, select, label, form, .dropdown-menu')) return;
      afficher(id);
    });
    ligne.querySelector('[data-selection]')?.addEventListener('change', (evenement) => {
      if (evenement.target.checked) afficher(id);
      else if (selection === ligne) fermer();
    });
  });

  racine.querySelectorAll('[data-volet-ouvrir]').forEach((declencheur) => {
    declencheur.addEventListener('click', (evenement) => {
      evenement.preventDefault();
      const cible = declencheur.dataset.voletOuvrir;
      if (cible === 'creation') créer();
      else afficher(cible, declencheur.dataset.voletMode === 'modifier' ? 'modifier' : 'details');
    });
  });

  // Les boutons d'un modèle cloné (Modifier, Annuler) ne sont pas présents au chargement :
  // délégation sur le contenu du volet, sans réattacher un écouteur par ouverture.
  contenu.addEventListener('click', (evenement) => {
    const ouvrir = evenement.target.closest('[data-volet-ouvrir]');
    if (ouvrir) {
      const cible = ouvrir.dataset.voletOuvrir;
      if (cible === 'creation') créer();
      else afficher(cible, ouvrir.dataset.voletMode === 'modifier' ? 'modifier' : 'details');
      return;
    }
    if (evenement.target.closest('[data-volet-fermer]')) fermer();
  });

  actionsSelection.forEach((bouton) => {
    if (bouton.dataset.actionSelection !== 'modifier') return;
    bouton.addEventListener('click', () => {
      if (selection) afficher(selection.dataset.ligne, 'modifier');
    });
  });

  volet.querySelector('[data-volet-fermer]')?.addEventListener('click', fermer);
  document.addEventListener('keydown', (evenement) => {
    if (evenement.key === 'Escape' && !volet.hidden) fermer();
  });

  filtres.forEach((filtre) => {
    filtre.addEventListener('input', () => {
      const terme = filtre.value.trim().toLocaleLowerCase('fr');
      lignes.forEach((ligne) => {
        ligne.hidden = terme !== '' && !ligne.textContent.toLocaleLowerCase('fr').includes(terme);
      });
      const visibles = lignes.filter((ligne) => !ligne.hidden);
      if (selection && selection.hidden) fermer();
      const videListe = racine.querySelector('[data-liste-vide]');
      if (videListe) videListe.hidden = visibles.length !== 0;
    });
  });
}
