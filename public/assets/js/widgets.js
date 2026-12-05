// GEDv2 — accueil à widgets (lot v3-accueil). JS natif, sans framework.
// Chaque widget charge SON contenu par SA route JSON bornée ; la composition (réduire, taille,
// retirer, ajouter, glisser-déposer, rétablir) est enregistrée PAR UTILISATEUR côté serveur.
// Aucune donnée n'est injectée en HTML : tout passe par textContent / createElement.

const grille = document.querySelector('[data-widgets-grille]');

if (grille) {
  const base = grille.dataset.widgetUrlBase || '';
  const ecran = grille.dataset.ecran || '';
  const catalogue = document.querySelector('[data-testid="catalogue-widgets"]');
  const boutonEditer = document.querySelector('[data-widget-action="modifier"]');
  const etats = new Map();
  let modifiable = false;

  // Contenus portés par la page (lot v3-perf) : le serveur a déjà lu les widgets de la disposition,
  // donc le premier rendu ne fait AUCUNE requête par widget (elles se mettaient en file sur un
  // serveur mono-processus). Les routes par widget restent pour les rechargements et la recherche.
  const precharges = (() => {
    const bloc = document.getElementById('ged-widgets-initial');
    if (!bloc) return {};
    try {
      const lu = JSON.parse(bloc.textContent || 'null');
      return lu && typeof lu === 'object' ? lu : {};
    } catch {
      return {};   // JSON absent/illisible : repli sur la route existante, rien n'est inventé
    }
  })();

  const el = (tag, classe = '', texte = '') => {
    const noeud = document.createElement(tag);
    if (classe) noeud.className = classe;
    if (texte !== '') noeud.textContent = texte;
    return noeud;
  };
  const vider = (noeud) => { while (noeud.firstChild) noeud.removeChild(noeud.firstChild); };
  const jeton = () => grille.dataset.csrf || '';
  const titreDuWidget = (widget) => (widget.querySelector('.widget-titre')?.textContent || 'Widget').trim();
  const message = (corps, texte, testid = '') => {
    const p = el('p', 'muted', texte);
    if (testid) p.setAttribute('data-testid', testid);
    corps.append(p);
    return p;
  };
  const erreur = (corps, texte) => {
    const p = el('p', 'alerte erreur alert alert-danger', texte);
    p.setAttribute('role', 'alert');
    corps.append(p);
    return p;
  };

  async function charger(widget, parametres = {}, initial = null) {
    const id = widget.dataset.widget;
    const corps = widget.querySelector('[data-widget-corps]');
    const etat = widget.querySelector('[data-widget-etat]');
    if (!id || !corps) return;
    // Contenu déjà lu par le serveur pour le premier rendu : on peint, sans requête ni attente.
    if (initial) {
      if (initial.ok === true && initial.donnees) {
        etats.set(id, initial.donnees);
        rendre(widget, initial.donnees, parametres);
        widget.dataset.widgetCharge = '1';
        if (etat) etat.textContent = '';
        return;
      }
      vider(corps);
      erreur(corps, `${titreDuWidget(widget)} indisponible : ${initial.erreur?.cause || 'cause non nommée'}`);
      widget.dataset.widgetCharge = '2';
      if (etat) etat.textContent = 'indisponible';
      return;
    }
    if (etat) etat.textContent = '';
    widget.dataset.widgetCharge = '0';
    vider(corps);
    message(corps, 'Chargement…');
    const requete = new URLSearchParams(parametres);
    const url = base + encodeURIComponent(id) + (requete.toString() ? '?' + requete.toString() : '');
    try {
      const reponse = await fetch(url, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
      const donnees = await reponse.json().catch(() => null);
      if (!reponse.ok || !donnees || donnees.ok !== true) {
        throw new Error(donnees?.erreur?.cause || `réponse illisible (${reponse.status})`);
      }
      etats.set(id, donnees.donnees);
      rendre(widget, donnees.donnees, parametres);
      widget.dataset.widgetCharge = '1';
      if (etat) etat.textContent = '';
    } catch (e) {
      vider(corps);
      erreur(corps, `${titreDuWidget(widget)} indisponible : ${e.message}`);
      widget.dataset.widgetCharge = '2';
      if (etat) etat.textContent = 'indisponible';
    }
  }

  function rendre(widget, donnees, parametres) {
    const id = widget.dataset.widget;
    const corps = widget.querySelector('[data-widget-corps]');
    vider(corps);
    switch (id) {
      case 'a-classer': return rendreAClasser(widget, corps, donnees);
      case 'recents': return rendreRecents(corps, donnees);
      case 'favoris': return rendreFavoris(widget, corps, donnees);
      case 'activite': return rendreActivite(corps, donnees);
      case 'workflows': return rendreWorkflows(corps, donnees);
      case 'partages': return rendrePartages(corps, donnees);
      case 'recherche': return rendreRecherche(widget, corps, donnees, parametres);
      case 'etat-fonds': return rendreEtatFonds(corps, donnees);
      case 'vues-enregistrees': return rendreVues(corps, donnees);
      default: return message(corps, 'Widget sans contenu.');
    }
  }

  function imageMiniature(source, alt) {
    const img = document.createElement('img');
    img.className = 'widget-apercu';
    img.src = source;
    img.alt = alt;
    img.loading = 'lazy';
    img.decoding = 'async';
    return img;
  }

  function rendreAClasser(widget, corps, d) {
    const enveloppe = el('div', 'widget-a-classer-corps');
    const liste = el('ul', 'widget-liste');
    liste.tabIndex = 0;
    liste.setAttribute('role', 'listbox');
    liste.setAttribute('aria-label', 'Documents à classer');
    d.documents.forEach((doc) => {
      const li = el('li');
      const bouton = el('button', 'widget-ligne');
      bouton.type = 'button';
      bouton.dataset.doc = String(doc.id);
      bouton.setAttribute('role', 'option');
      bouton.setAttribute('aria-selected', String(d.courant && d.courant.id === doc.id));
      if (d.courant && d.courant.id === doc.id) bouton.setAttribute('aria-current', 'true');
      bouton.append(el('span', 'l1', doc.titre));
      bouton.append(el('span', 'l2', [doc.type || 'sans type', doc.emetteur || 'sans émetteur'].join(' · ')));
      bouton.setAttribute('data-testid', `widget-choisir-${doc.id}`);
      li.append(bouton);
      liste.append(li);
    });
    if (d.documents.length === 0) {
      const li = el('li');
      li.append(el('span', 'muted', 'Aucun document en attente de classement.'));
      li.setAttribute('data-testid', 'a-classer-vide');
      liste.append(li);
    }
    liste.addEventListener('keydown', (e) => {
      if (e.key !== 'ArrowDown' && e.key !== 'ArrowUp') return;
      const boutons = [...liste.querySelectorAll('.widget-ligne')];
      if (boutons.length === 0) return;
      e.preventDefault();
      const courant = boutons.findIndex((b) => b.getAttribute('aria-current') === 'true');
      const suivant = e.key === 'ArrowDown'
        ? Math.min(boutons.length - 1, (courant < 0 ? -1 : courant) + 1)
        : Math.max(0, (courant < 0 ? boutons.length : courant) - 1);
      charger(widget, { doc: boutons[suivant].dataset.doc });
    });
    enveloppe.append(liste);

    const cadre = el('div', 'widget-apercu-cadre');
    if (d.courant) {
      if (d.courant.miniature) {
        const img = imageMiniature(d.courant.miniature, `Aperçu de ${d.courant.titre}`);
        img.addEventListener('error', () => {
          img.replaceWith(el('div', 'widget-apercu-vide', 'Aperçu indisponible pour ce format.'));
        });
        cadre.append(img);
      } else {
        cadre.append(miniatureDocument());
      }

    } else {
      cadre.append(el('div', 'widget-apercu-vide', 'Sélectionnez une pièce pour voir l’aperçu.'));
    }
    enveloppe.append(cadre);
    if (d.courant) enveloppe.append(formulaireValidation(d.courant, d));
    const total = widget.querySelector('[data-widget-total]');
    if (total) total.textContent = String(d.total);
    corps.append(enveloppe);
  }

  function formulaireValidation(courant, d) {
    const form = el('form', 'widget-validation');
    form.method = 'post';
    form.action = d.action;
    const ajouter = (nom, valeur) => {
      const champ = document.createElement('input');
      champ.type = 'hidden';
      champ.name = nom;
      champ.value = valeur;
      form.append(champ);
    };
    ajouter('csrf', jeton());
    ajouter('retour', '/tableau-de-bord');
    ajouter('titre', courant.champs.titre || courant.titre);
    ajouter('montant', courant.champs.montant || '');

    form.append(el('p', 'muted widget-proposition', courant.confiance == null ? 'Aucune proposition automatique' : `Proposition · confiance ${courant.confiance} %`));
    const champs = el('div', 'widget-champs');
    const labelType = el('label');
    labelType.append(el('span', '', 'Type'));
    const select = el('select', 'form-select form-select-sm');
    select.name = 'type';
    select.required = true;
    select.setAttribute('data-testid', `widget-type-${courant.id}`);
    if (!courant.champs.type) {
      const vide = el('option', '', 'Choisir un type');
      vide.value = '';
      select.append(vide);
    }
    d.types.forEach((type) => {
      const option = el('option', '', type);
      option.value = type;
      option.selected = type === courant.champs.type;
      select.append(option);
    });
    labelType.append(select);
    const labelDate = el('label');
    labelDate.append(el('span', '', 'Date'));
    const date = document.createElement('input');
    date.type = 'date';
    date.className = 'form-control form-control-sm';
    date.name = 'date';
    date.value = courant.champs.date || '';
    date.setAttribute('data-testid', `widget-date-${courant.id}`);
    labelDate.append(date);
    const sansDate = document.createElement('input');
    sansDate.type = 'checkbox';
    sansDate.className = 'form-check-input';
    sansDate.name = 'sans_date';
    sansDate.value = '1';
    sansDate.setAttribute('data-testid', `widget-sans-date-${courant.id}`);
    const labelSansDate = el('label', 'form-check');
    labelSansDate.append(sansDate, el('span', 'form-check-label', 'Sans date (exception tracée)'));
    const emetteurInconnu = document.createElement('input');
    emetteurInconnu.type = 'checkbox';
    emetteurInconnu.className = 'form-check-input';
    emetteurInconnu.name = 'emetteur_inconnu';
    emetteurInconnu.value = '1';
    emetteurInconnu.setAttribute('data-testid', `widget-emetteur-inconnu-${courant.id}`);
    const labelEmetteurInconnu = el('label', 'form-check');
    labelEmetteurInconnu.append(emetteurInconnu, el('span', 'form-check-label', 'Émetteur inconnu (exception tracée)'));
    const labelEmetteur = el('label', '', 'Émetteur');
    const emetteur = el('input', 'form-control form-control-sm');
    emetteur.name = 'emetteur';
    emetteur.value = courant.champs.emetteur || '';
    emetteur.setAttribute('data-testid', `widget-emetteur-${courant.id}`);
    labelEmetteur.append(emetteur);
    champs.append(labelType, labelEmetteur, labelDate);
    const exceptions = el('details');
    const ouvrirExceptions = el('summary', '', 'Exceptions de classement');
    ouvrirExceptions.setAttribute('data-testid', `widget-exceptions-${courant.id}`);
    const choixExceptions = el('div', 'widget-champs');
    choixExceptions.append(labelSansDate, labelEmetteurInconnu);
    exceptions.append(ouvrirExceptions, choixExceptions);

    const refus = el('p', 'text-danger');
    refus.setAttribute('data-testid', `widget-refus-${courant.id}`);
    refus.setAttribute('role', 'alert');
    refus.hidden = true;

    const actions = el('div', 'actions');
    const valider = el('button', 'btn btn-sm btn-primary', 'Valider ↵');
    valider.type = 'submit';
    valider.setAttribute('data-testid', `widget-valider-${courant.id}`);
    const corriger = el('button', 'btn btn-sm btn-outline-secondary widget-edition', 'Corriger');
    corriger.type = 'button';
    corriger.setAttribute('data-testid', `widget-corriger-${courant.id}`);
    corriger.addEventListener('click', () => { select.focus(); });
    const suivant = el('button', 'btn btn-sm btn-outline-secondary', 'Passer');
    suivant.type = 'button';
    suivant.dataset.widgetPasser = '';
    suivant.setAttribute('data-testid', `widget-passer-${courant.id}`);
    actions.append(valider, suivant, corriger);

    // Même garde-fou que sur « À traiter » : date et émetteur manquants refusent le geste, sauf
    // exception cochée EXPLICITEMENT (le serveur l'inscrit au dossier et la trace au journal).
    form.addEventListener('submit', (e) => {
      refus.hidden = true;
      refus.textContent = '';
      if (String(select.value).trim() === '') {
        e.preventDefault();
        refus.hidden = false;
        refus.textContent = 'Type requis : choisissez un type avant de valider.';
        select.focus();
        return;
      }
      if (String(date.value).trim() === '' && !sansDate.checked) {
        e.preventDefault();
        refus.hidden = false;
        refus.textContent = 'Date requise : saisissez la date du document ou cochez « sans date ».';
        date.focus();
        return;
      }
      if (String(emetteur.value).trim() === '' && !emetteurInconnu.checked) {
        e.preventDefault();
        refus.hidden = false;
        refus.textContent = 'Émetteur requis : cochez « émetteur inconnu » pour valider sans émetteur.';
        emetteurInconnu.focus();
      }
    });

    form.append(champs, exceptions, refus, actions);
    return form;
  }

  function miniatureDocument() {
    const cadre = el('span', 'document-vignette');
    cadre.setAttribute('aria-hidden', 'true');
    const feuille = el('span', 'document-feuille');
    feuille.append(el('span', 'document-barre'), el('span', 'document-trait'), el('span', 'document-trait court'));
    cadre.append(feuille);
    return cadre;
  }

  function rendreRecents(corps, d) {
    if (!d.documents || d.documents.length === 0) {
      return message(corps, d.message || 'Aucun document récemment consulté.', 'recents-vide');
    }
    const liste = el('ul', 'widget-vignettes');
    d.documents.slice(0, ecran === 'favoris' ? 7 : 6).forEach((doc) => {
      const li = el('li');
      const lien = el('a', 'widget-vignette');
      lien.href = '/documents/' + doc.id;
      lien.setAttribute('data-testid', `recent-document-${doc.id}`);
      lien.append(miniatureDocument());
      lien.append(el('span', 'widget-vignette-titre', doc.titre));
      if (doc.quand) lien.append(el('span', 'widget-vignette-date', (ecran === 'tableau-de-bord' ? (doc.action || 'Ouvert') + ' ' : '') + doc.quand));
      li.append(lien);
      liste.append(li);
    });
    corps.append(liste);
  }

  function rendreFavoris(widget, corps, d) {
    if (!d.documents || d.documents.length === 0) {
      return message(corps, d.message || 'Aucun favori. Ouvrez une fiche et marquez-la « Favori ».', 'favoris-vide');
    }
    const liste = el('ul', 'widget-favoris-liste');
    d.documents.forEach((doc) => {
      const li = el('li', 'widget-favoris-ligne');
      li.setAttribute('data-testid', `favori-document-${doc.id}`);
      const lien = el('a', 'widget-favori-titre', doc.titre);
      lien.href = '/documents/' + doc.id;
      lien.setAttribute('data-testid', `favori-ouvrir-${doc.id}`);
      li.append(el('span', 'muted', '⋮⋮'), el('span', 'muted', '▤'), lien, el('span', 'widget-favoris-chemin muted', doc.chemin || ''));
      if (doc.ajoute_le) li.append(el('span', 'widget-favoris-date', doc.ajoute_le));

      const retirer = el('button', 'btn btn-sm btn-outline-secondary favori-etoile', '★');
      retirer.type = 'button';
      retirer.setAttribute('aria-label', 'Retirer des favoris');
      retirer.setAttribute('data-testid', `favori-retirer-${doc.id}`);
      retirer.addEventListener('click', () => retirerFavori(widget, doc.id));
      li.append(retirer);
      const menu = el('div', 'dropdown widget-edition');
      const toggle = el('button', 'btn btn-sm btn-outline-secondary', '…');
      toggle.type = 'button';
      toggle.dataset.bsToggle = 'dropdown';
      toggle.setAttribute('aria-label', 'Options du favori');
      toggle.setAttribute('data-testid', `widget-favoris-menu-${doc.id}`);
      const options = el('ul', 'dropdown-menu dropdown-menu-end');
      const item = el('li');
      const retirerMenu = el('button', 'dropdown-item', 'Retirer');
      retirerMenu.type = 'button';
      retirerMenu.dataset.favoriRetirer = String(doc.id);
      retirerMenu.setAttribute('data-testid', `favori-retirer-menu-${doc.id}`);
      item.append(retirerMenu);
      options.append(item);
      menu.append(toggle, options);
      li.append(menu);
      liste.append(li);
    });
    corps.append(liste);
    preparerFavoris();
  }

  /**
   * Retire un favori SANS quitter l'accueil : la route répond du JSON (et le jeton CSRF renouvelé),
   * puis le widget recharge son contenu borné. Une panne est nommée dans le widget.
   */
  async function retirerFavori(widget, document) {
    const corps = widget.querySelector('[data-widget-corps]');
    try {
      const reponse = await fetch(`/favoris/${document}/retirer`, {
        method: 'POST',
        headers: { Accept: 'application/json', 'Content-Type': 'application/x-www-form-urlencoded' },
        body: new URLSearchParams({ csrf: jeton() }).toString(),
        credentials: 'same-origin',
      });
      const donnees = await reponse.json().catch(() => null);
      if (!reponse.ok || !donnees || donnees.ok !== true) {
        throw new Error(donnees?.erreur?.cause || `retrait refusé (${reponse.status})`);
      }
      if (donnees.csrf) grille.dataset.csrf = donnees.csrf;
      await charger(widget);
    } catch (e) {
      if (corps) {
        vider(corps);
        erreur(corps, `Retrait du favori impossible : ${e.message}`);
      }
    }
  }

  function rendreActivite(corps, d) {
    if (!d.entrees || d.entrees.length === 0) {
      return message(corps, d.message || 'Aucune activité enregistrée à votre nom.', 'activite-vide');
    }
    const liste = el('ul', 'widget-journal');
    d.entrees.forEach((entree) => {
      const li = el('li');
      li.append(el('span', 'widget-avatar', entree.initiales || ''));
      const texte = el('span');
      texte.append(el('span', 'widget-journal-action', entree.action));
      if (entree.objet) texte.append(el('span', 'widget-journal-date', entree.objet));
      if (entree.quand) texte.append(el('span', 'widget-journal-date', entree.quand));
      li.append(texte);
      liste.append(li);
    });
    corps.append(liste);
  }

  function rendreWorkflows(corps, d) {
    if (!d.etapes || d.etapes.length === 0) {
      return message(corps, d.message || 'Aucune étape ne vous attend.', 'workflows-vide');
    }
    const liste = el('ul', 'widget-workflow');
    d.etapes.slice(0,3).forEach((etape) => {
      const li = el('li');
      li.setAttribute('data-testid', `widget-workflow-${etape.id}`);
      li.append(el('span', 'widget-workflow-titre', etape.titre), el('small', 'muted', etape.echeance || 'Sans échéance'));
      li.append(el('span', 'widget-workflow-etat', `${etape.circuit} · ${etape.etat}`));
      if (etape.approuver || etape.refuser) {
        const actions = el('div', 'actions');
        if (etape.approuver) {
          const approuver = el('button', 'btn btn-sm btn-primary', 'Approuver');
          approuver.type = 'button';
          approuver.setAttribute('data-testid', `workflow-approuver-${etape.id}`);
          approuver.addEventListener('click', () => transitionner(etape.document, etape.approuver));
          actions.append(approuver);
        }
        if (etape.refuser) {
          const refuser = el('button', 'btn btn-sm btn-outline-secondary', 'Refuser');
          refuser.type = 'button';
          refuser.setAttribute('data-testid', `workflow-refuser-${etape.id}`);
          refuser.addEventListener('click', () => transitionner(etape.document, etape.refuser));
          actions.append(refuser);
        }
        const ouvrir = el('a', 'btn btn-sm btn-outline-secondary', 'Ouvrir');
        ouvrir.href = '/documents/' + etape.document;
        ouvrir.setAttribute('data-testid', `workflow-ouvrir-${etape.id}`);
        actions.append(ouvrir);
        li.append(actions);
      }
      liste.append(li);
    });
    corps.append(liste);
  }

  async function transitionner(documentId, vers) {
    const corps = new URLSearchParams();
    corps.set('csrf', jeton());
    corps.set('document_id', String(documentId));
    corps.set('vers', String(vers));
    try {
      const reponse = await fetch('/workflows/transitions', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: corps.toString(),
        credentials: 'same-origin',
        redirect: 'follow',
      });
      if (!reponse.ok) throw new Error(`refus du workflow (${reponse.status})`);
      // La transition a consommé le jeton CSRF : on recharge la page pour en obtenir un neuf.
      location.reload();
    } catch (e) {
      const widget = document.querySelector('[data-widget="workflows"] [data-widget-corps]');
      if (widget) erreur(widget, `Transition impossible : ${e.message}`);
    }
  }

  function rendrePartages(corps, d) {
    if (!d.partages || d.partages.length === 0) {
      return message(corps, d.message || 'Aucun document partagé avec votre compte.', 'partages-vide');
    }
    const liste = el('ul', 'widget-journal');
    d.partages.forEach((partage) => {
      const li = el('li');
      const lien = el('a', 'widget-journal-action', partage.titre);
      lien.href = '/documents/' + partage.id;
      li.append(lien);
      li.append(el('span', 'widget-journal-date', `${partage.auteur}${partage.cree_le ? ' · ' + partage.cree_le : ''}`));
      liste.append(li);
    });
    corps.append(liste);
  }

  function rendreRecherche(widget, corps, d, parametres) {
    const form = el('form', 'input-group');
    form.setAttribute('role', 'search');
    const champ = document.createElement('input');
    champ.type = 'search';
    champ.className = 'form-control form-control-sm';
    champ.name = 'q';
    champ.placeholder = 'Rechercher un document';
    champ.setAttribute('aria-label', 'Rechercher un document');
    champ.setAttribute('data-testid', 'widget-recherche-champ');
    champ.value = d.q || parametres.q || '';
    const bouton = el('button', 'btn btn-sm btn-outline-secondary', 'Rechercher');
    bouton.type = 'submit';
    bouton.setAttribute('data-testid', 'widget-recherche-lancer');
    form.append(champ, bouton);
    form.addEventListener('submit', (e) => {
      e.preventDefault();
      charger(widget, { q: champ.value.trim() });
    });
    corps.append(form);

    if (!d.q) {
      message(corps, 'Saisissez un terme : les cinq premiers résultats s’affichent ici.', 'recherche-vide');
      return;
    }
    if (d.erreur) return erreur(corps, d.erreur);
    if (!d.resultats || d.resultats.length === 0) {
      return message(corps, 'Aucun résultat.', 'recherche-aucun');
    }
    const liste = el('ul', 'widget-recherche-resultats');
    d.resultats.forEach((resultat) => {
      const li = el('li');
      const lien = el('a', 'widget-resultat-titre', resultat.titre);
      lien.href = '/documents/' + resultat.id;
      li.append(lien);
      li.append(el('span', 'muted', [resultat.type || 'sans type', resultat.date || ''].filter(Boolean).join(' · ')));
      if (resultat.extrait) li.append(el('span', 'widget-resultat-extrait', resultat.extrait));
      liste.append(li);
    });
    corps.append(liste);
  }

  function rendreEtatFonds(corps, d) {
    const chiffres = el('div', 'widget-chiffres');
    [['documents', 'Documents'], ['a_classer', 'À classer'], ['classes_semaine', 'Classés cette semaine'], ['sans_date', 'Sans date']]
      .forEach(([cle, libelle]) => {
        const lien = el('a', 'widget-chiffre');
        lien.href = d.liens?.[cle] || '/explorateur';
        lien.setAttribute('data-testid', `etat-fonds-${cle}`);
        lien.append(el('strong', '', String(d[cle] ?? 0)));
        lien.append(el('span', '', libelle));
        chiffres.append(lien);
      });
    corps.append(chiffres);
  }

  function rendreVues(corps, d) {
    if (!d.vues || d.vues.length === 0) {
      return message(corps, d.message || 'Aucune vue enregistrée.', 'vues-vide');
    }
    const liste = el('ul', 'widget-vues-liste');
    d.vues.forEach((vue) => {
      const li = el('li');
      const lien = el('a', '', vue.nom);
      lien.href = vue.lien;
      li.append(lien);
      liste.append(li);
    });
    corps.append(liste);
  }

  function appliquerTaille(widget, taille) {
    [...widget.classList].filter((c) => c.startsWith('taille-')).forEach((c) => widget.classList.remove(c));
    widget.classList.add('taille-' + taille);
    widget.dataset.taille = taille;
    widget.querySelectorAll('[data-widget-action="taille"]').forEach((b) => {
      b.classList.toggle('active', b.dataset.taille === taille);
    });
  }

  function listeDisposition() {
    return [...grille.querySelectorAll('.widget[data-widget]')].map((widget) => ({
      id: widget.dataset.widget,
      taille: widget.dataset.taille || '1-2',
      reduit: widget.classList.contains('widget-reduit'),
    }));
  }

  async function sauvegarder(widgets) {
    const corps = new URLSearchParams();
    corps.set('csrf', jeton());
    corps.set('widgets', JSON.stringify(widgets));
    const reponse = await fetch(grille.dataset.dispositionUrl, {
      method: 'POST',
      headers: { Accept: 'application/json', 'Content-Type': 'application/x-www-form-urlencoded' },
      body: corps.toString(),
      credentials: 'same-origin',
    });
    const donnees = await reponse.json().catch(() => null);
    if (!reponse.ok || !donnees || donnees.ok !== true) {
      throw new Error(donnees?.erreur?.cause || `enregistrement refusé (${reponse.status})`);
    }
    if (donnees.csrf) grille.dataset.csrf = donnees.csrf;
  }

  async function enregistrer() {
    try {
      await sauvegarder(listeDisposition());
    } catch (e) {
      window.alert(`Disposition non enregistrée : ${e.message}`);
    }
  }

  function basculerEdition(force) {
    modifiable = typeof force === 'boolean' ? force : !modifiable;
    grille.dataset.modifiable = modifiable ? '1' : '0';
    if (catalogue) catalogue.hidden = !modifiable;
    grille.querySelectorAll('.widget[data-widget]').forEach((widget) => { widget.draggable = modifiable; });
    if (boutonEditer) boutonEditer.textContent = modifiable ? 'Terminer' : 'Modifier la page';
  }

  document.addEventListener('click', async (e) => {
    const ajout = e.target.closest('[data-widget-ajouter]');
    if (ajout) {
      const id = ajout.getAttribute('data-widget-ajouter');
      if (!id || grille.querySelector(`.widget[data-widget="${id}"]`)) return;
      const widgets = listeDisposition();
      widgets.push({ id, taille: '1-2', reduit: false });
      try {
        await sauvegarder(widgets);
        location.reload();
      } catch (erreurAjout) {
        window.alert(`Widget non ajouté : ${erreurAjout.message}`);
      }
      return;
    }

    const cible = e.target.closest('[data-widget-action]');
    if (!cible) return;
    const action = cible.getAttribute('data-widget-action');
    const widget = cible.closest('.widget');

    if (action === 'modifier') {
      basculerEdition();
      return;
    }
    if (action === 'fermer-catalogue') {
      basculerEdition(false);
      return;
    }
    if (action === 'retablir') {
      try {
        const corps = new URLSearchParams();
        corps.set('csrf', jeton());
        corps.set('action', 'reinitialiser');
        const reponse = await fetch(grille.dataset.dispositionUrl, {
          method: 'POST',
          headers: { Accept: 'application/json', 'Content-Type': 'application/x-www-form-urlencoded' },
          body: corps.toString(),
          credentials: 'same-origin',
        });
        if (!reponse.ok) throw new Error(`rétablissement refusé (${reponse.status})`);
        location.reload();
      } catch (erreurRetablir) {
        window.alert(`Page non rétablie : ${erreurRetablir.message}`);
      }
      return;
    }
    if (!widget) return;
    if (action === 'reduire') {
      widget.classList.toggle('widget-reduit');
      cible.textContent = widget.classList.contains('widget-reduit') ? 'Développer' : 'Réduire';
      await enregistrer();
      return;
    }
    if (action === 'taille') {
      appliquerTaille(widget, cible.dataset.taille || '1-2');
      await enregistrer();
      return;
    }
    if (action === 'retirer') {
      widget.remove();
      if (grille.querySelectorAll('.widget[data-widget]').length === 0) {
        location.reload();
        return;
      }
      await enregistrer();
    }
  });

  // Glisser-déposer HTML5, actif seulement en mode « Modifier la page ».
  let source = null;
  grille.addEventListener('dragstart', (e) => {
    if (!modifiable) return;
    source = e.target.closest('.widget[data-widget]');
    if (!source) return;
    e.dataTransfer.effectAllowed = 'move';
    e.dataTransfer.setData('text/plain', source.dataset.widget);
    source.classList.add('widget-drag');
  });
  grille.addEventListener('dragend', () => {
    source?.classList.remove('widget-drag');
    source = null;
    grille.querySelectorAll('.widget-survol').forEach((w) => w.classList.remove('widget-survol'));
  });
  grille.addEventListener('dragover', (e) => {
    if (!modifiable) return;
    const cible = e.target.closest('.widget[data-widget]');
    if (!cible || cible === source) return;
    e.preventDefault();
    grille.querySelectorAll('.widget-survol').forEach((w) => w.classList.remove('widget-survol'));
    cible.classList.add('widget-survol');
  });
  grille.addEventListener('drop', async (e) => {
    if (!modifiable) return;
    const cible = e.target.closest('.widget[data-widget]');
    const id = e.dataTransfer.getData('text/plain');
    if (!cible || !id || cible.dataset.widget === id) return;
    e.preventDefault();
    const deplace = grille.querySelector(`.widget[data-widget="${id}"]`);
    if (!deplace) return;
    const rect = cible.getBoundingClientRect();
    const apres = e.clientX > rect.left + rect.width / 2;
    grille.insertBefore(deplace, apres ? cible.nextSibling : cible);
    grille.querySelectorAll('.widget-survol').forEach((w) => w.classList.remove('widget-survol'));
    await enregistrer();
  });

  // Chargement initial : le contenu de la page (lot v3-perf) est peint directement ; seuls les
  // widgets absents du JSON initial repassent par leur route bornée.
  grille.querySelectorAll('.widget[data-widget]').forEach((widget) => {
    const initial = precharges[widget.dataset.widget];
    if (widget.dataset.widgetCharge === '1' && initial?.ok) {
      etats.set(widget.dataset.widget, initial.donnees);
    } else {
      charger(widget, {}, initial || null);
    }
  });
  grille.addEventListener('keydown', (e) => {
    const liste = e.target.closest('.widget-liste');
    if (!liste || !['ArrowDown', 'ArrowUp'].includes(e.key)) return;
    e.preventDefault();
    e.stopPropagation();
    const boutons = [...liste.querySelectorAll('[data-doc]')];
    const courant = boutons.findIndex((b) => b.getAttribute('aria-current') === 'true');
    const index = Math.max(0, Math.min(boutons.length - 1, courant + (e.key === 'ArrowDown' ? 1 : -1)));
    if (boutons[index]) charger(liste.closest('[data-widget]'), { doc: boutons[index].dataset.doc });
  }, true);

  // Ordre personnel des favoris conservé sur ce poste, sans modifier les documents du fonds.
  const cleOrdreFavoris = 'ged-favoris-ordre:' + document.body.dataset.utilisateur;
  function preparerFavoris() {
    const liste = grille.querySelector('.widget-favoris-liste');
    if (!liste) return;
    try {
      const ordre = JSON.parse(localStorage.getItem(cleOrdreFavoris) || '[]');
      if (Array.isArray(ordre)) ordre.forEach((id) => {
        const ligne = [...liste.children].find((li) => li.dataset.testid === id);
        if (ligne) liste.append(ligne);
      });
    } catch (e) { console.warn('Ordre des favoris illisible', e); }
    [...liste.children].forEach((ligne) => {
      if (!ligne.dataset.testid) return;
      ligne.draggable = true;
      ligne.tabIndex = 0;
      ligne.setAttribute('aria-label', 'Favori : Alt + flèche haut ou bas pour réordonner');
    });
  }
  function retenirFavoris(liste) {
    try {
      localStorage.setItem(cleOrdreFavoris, JSON.stringify([...liste.children].map((li) => li.dataset.testid)));
    } catch (e) { window.alert('Ordre des favoris non enregistré : ' + e.message); }
  }
  let favoriDeplace = null;
  grille.addEventListener('dragstart', (e) => {
    favoriDeplace = e.target.closest('.widget-favoris-ligne');
    if (!favoriDeplace || modifiable) return;
    e.stopImmediatePropagation();
    e.dataTransfer.setData('text/plain', favoriDeplace.dataset.testid);
  }, true);
  grille.addEventListener('dragover', (e) => {
    if (favoriDeplace && e.target.closest('.widget-favoris-ligne')) e.preventDefault();
  });
  grille.addEventListener('drop', (e) => {
    const cible = e.target.closest('.widget-favoris-ligne');
    if (!favoriDeplace || !cible || modifiable) return;
    e.preventDefault();
    cible.parentNode.insertBefore(favoriDeplace, cible);
    retenirFavoris(cible.parentNode);
    favoriDeplace = null;
  });
  grille.addEventListener('dragend', () => { favoriDeplace = null; });
  grille.addEventListener('keydown', (e) => {
    const ligne = e.target.closest('.widget-favoris-ligne');
    if (!ligne || !e.altKey || !['ArrowUp','ArrowDown'].includes(e.key)) return;
    e.preventDefault();
    if (e.key === 'ArrowUp' && ligne.previousElementSibling) ligne.parentNode.insertBefore(ligne, ligne.previousElementSibling);
    if (e.key === 'ArrowDown' && ligne.nextElementSibling) ligne.parentNode.insertBefore(ligne.nextElementSibling, ligne);
    retenirFavoris(ligne.parentNode);
    ligne.focus();
  });
  preparerFavoris();

  grille.addEventListener('submit', (e) => {
    const form = e.target.closest('.widget-validation');
    if (!form) return;
    const manqueDate = !form.elements.date.value && !form.elements.sans_date.checked;
    const manqueEmetteur = !form.elements.emetteur.value.trim() && !form.elements.emetteur_inconnu.checked;
    if (!manqueDate && !manqueEmetteur) return;
    e.preventDefault();
    const refus = form.querySelector('[role="alert"]');
    refus.hidden = false;
    refus.textContent = manqueDate
      ? 'Date requise : saisissez la date du document ou cochez « sans date ».'
      : 'Émetteur requis : renseignez l’émetteur ou cochez « émetteur inconnu ».';
  });

  grille.addEventListener('click', (e) => {
    const widget = e.target.closest('[data-widget]');
    if (!widget) return;
    const choix = e.target.closest('[data-doc]');
    if (choix) charger(widget, { doc: choix.dataset.doc });
    if (e.target.closest('[data-widget-passer]')) passer(widget);
    if (e.target.closest('[data-widget-corriger]')) widget.querySelector('select')?.focus();
    const favori = e.target.closest('[data-favori-retirer]');
    if (favori) retirerFavori(widget, favori.dataset.favoriRetirer);
    const transition = e.target.closest('[data-workflow-vers]');
    if (transition) transitionner(transition.dataset.workflowDocument, transition.dataset.workflowVers);
  });
  function passer(widget) {
    const d = etats.get('a-classer');
    const index = d.documents.findIndex((doc) => doc.id === d.courant?.id);
    const suivant = d.documents[(index + 1) % d.documents.length];
    if (suivant) charger(widget, { doc: suivant.id });
  }

  if (boutonEditer) boutonEditer.disabled = false;

}
