/* Lot v5-brancher-reste — gestes réels de l'écran Instantanés.
   Le gabarit de la maquette reste la référence visuelle ; ce script remplace les
   valeurs d'exemple par la frise, les événements et le détail réels, et branche
   les onglets, filtres, prises d'instantané et restaurations sur les routes
   existantes (POST CSRF). Aucun secret n'est lu ni affiché. */
(function () {
  'use strict';
  const data = JSON.parse(document.getElementById('ged-maquette-valeurs')?.textContent || '{}');
  const meta = data._meta || {};
  const csrf = meta.csrf || document.querySelector('meta[name="ged-csrf"]')?.content || '';
  const $ = (s, r) => (r || document).querySelector(s);
  const $$ = (s, r) => Array.from((r || document).querySelectorAll(s));
  const texte = (el, valeur) => { if (el) el.textContent = valeur == null ? '' : String(valeur); };

  document.documentElement.dataset.maquetteInstantanes = 'reel';

  // Cadre commun : les compteurs du rail sont neutralisés par le vérificateur R10.
  document.querySelectorAll('nav.rail a > span:last-child').forEach((badge) => { if ((badge.textContent || '').trim() !== '') badge.classList.add('compte'); });

  // Onglets réels : chaque bouton porte SON URL (calculée par le service, filtres conservés).
  const onglets = $$('[role="tablist"] button');
  onglets.forEach((bouton) => {
    const url = bouton.dataset.url || '';
    if (url !== '') bouton.addEventListener('click', () => { location.href = url; });
  });

  // Dépliage du journal : une ligne de dépôt regroupe plusieurs traces BRUTES ; le détail reste
  // accessible et n'est jamais réécrit (mêmes libellés techniques que le journal d'audit).
  $$('[data-testid^="instantanes-deplier-"]').forEach((bouton) => {
    bouton.addEventListener('click', () => {
      const cible = document.querySelector(`[data-testid="${bouton.dataset.cible || ''}"]`);
      if (!cible) return;
      const ouvert = !cible.hidden;
      cible.hidden = ouvert;
      bouton.setAttribute('aria-expanded', ouvert ? 'false' : 'true');
    });
  });

  // Puces de filtre d'ACTION : le serveur a déjà posé les libellés et les URL réels.
  // Les deux menus (Personne, Par) ne sont pas des filtres de source : ils gardent
  // leur libellé et ne sont jamais remplacés par une puce « Application ».
  $$('.k-chip[data-filtre-action]').forEach((puce) => {
    const url = puce.getAttribute('data-url') || '';
    puce.style.cursor = 'pointer';
    if (url !== '') puce.addEventListener('click', () => { location.href = url; });
  });

  // Boutons de la barre et du pied.
  const parTestId = (id) => $(`[data-testid="${id}"]`);
  const prendre = parTestId('prendre-un-instantane');
  if (prendre) prendre.addEventListener('click', () => {
    const form = document.createElement('form');
    form.method = 'post'; form.action = meta.prendre_url || '/instantanes/prendre';
    const jeton = document.createElement('input'); jeton.type = 'hidden'; jeton.name = 'csrf'; jeton.value = csrf;
    form.appendChild(jeton); document.body.appendChild(form); form.submit();
  });
  const reglages = parTestId('reglages');
  if (reglages) reglages.addEventListener('click', () => { location.href = meta.url_instantanes || '/instantanes?onglet=instantanes'; });
  const exporter = parTestId('exporter-le-rapport');
  if (exporter) exporter.addEventListener('click', () => { location.href = meta.export_url || '/instantanes/rapport.csv'; });

  // Restauration : un POST par sélection, jeton CSRF, aucun écrasement silencieux.
  const selection = $$('.k-row input[type="checkbox"]:checked');
  const restaurer = parTestId('restaurer-la-selection-2');
  if (restaurer) restaurer.addEventListener('click', () => {
    const evenement = meta.evenement || {};
    if (!evenement.id) { location.href = meta.url_restaurer || '/instantanes?onglet=restaurer'; return; }
    const form = document.createElement('form');
    form.method = 'post'; form.action = meta.restaurer_url || '/instantanes/restaurer';
    const champs = { csrf, evt: evenement.id, copie: (meta.copies || [])[0]?.id || '' };
    Object.entries(champs).forEach(([nom, valeur]) => {
      const champ = document.createElement('input'); champ.type = 'hidden'; champ.name = nom; champ.value = valeur;
      form.appendChild(champ);
    });
    document.body.appendChild(form); form.submit();
  });

  // Volet de droite : l'événement sélectionné et ses copies réelles.
  const volet = $('[data-testid="ecran-instantanes"] aside');
  if (volet) {
    const evenement = meta.evenement;
    const titre = $('h2', volet);
    if (evenement) {
      texte(titre, evenement.titre || '—');
      const paires = $$('div[style*="grid-template-columns:90px"] span', volet);
      const valeurs = [evenement.qui || 'compte inconnu', evenement.quand || '—', evenement.par || '—', evenement.dossier || '—', ''];
      paires.forEach((el, i) => { if (i % 2 === 1 && valeurs[(i - 1) / 2] !== undefined) texte(el, valeurs[(i - 1) / 2]); });
    } else {
      texte(titre, 'Aucun événement sélectionné');
    }
    const copies = $$('label', volet);
    const liste = meta.copies || [];
    copies.forEach((label, i) => {
      const copie = liste[i];
      const champ = $('input', label);
      if (!copie) { label.style.display = 'none'; return; }
      if (champ) champ.value = copie.id || '';
      // Le libellé de la copie est le dernier nœud texte du label.
      const noeuds = Array.from(label.childNodes).filter((n) => n.nodeType === Node.TEXT_NODE && n.textContent.trim() !== '');
      if (noeuds[0]) noeuds[0].textContent = copie.libelle || copie.date_affichage || copie.id || 'Copie';
    });
  }
})();
