/**
 * Dialogue « Partager » commun.
 *
 * Ouvre le dialogue monté par le cadre (`templates/cadre/couche-kg.twig` en natif,
 * `templates/partiels/dialogue-partager.twig` en Bootstrap transitoire) pour tout élément
 * portant `data-partager-document="<id>"`. L'autocomplétion est chargée à la première
 * ouverture depuis `/partages-courriels/adresses` ; le serveur reste seul juge des droits.
 */
const modal = document.getElementById('modal-partager');

if (modal) {
  const formulaire = modal.querySelector('form');
  const champDocument = modal.querySelector('[data-partage-document]');
  const champTitre = modal.querySelector('[data-partage-titre]');
  const liste = modal.querySelector('#partage-adresses');
  let adressesChargees = false;

  function ouvrirModal(id, titre) {
    if (!Number.isFinite(id) || id < 1 || !formulaire || !champDocument) return;
    champDocument.value = String(id);
    if (champTitre) champTitre.textContent = titre && titre.trim() !== '' ? titre.trim() : 'ce document';
    chargerAdresses();
    if (modal.tagName === 'DIALOG' && typeof modal.showModal === 'function') {
      if (!modal.open) modal.showModal();
    } else if (window.bootstrap && window.bootstrap.Modal) {
      window.bootstrap.Modal.getOrCreateInstance(modal).show();
    } else {
      modal.classList.add('show');
      modal.removeAttribute('aria-hidden');
      modal.style.display = 'block';
    }
  }

  async function chargerAdresses() {
    if (adressesChargees || !liste) return;
    adressesChargees = true;
    try {
      const reponse = await fetch('/partages-courriels/adresses', {
        headers: { Accept: 'application/json' },
        credentials: 'same-origin',
      });
      if (!reponse.ok) return;
      const donnees = await reponse.json();
      for (const adresse of Array.isArray(donnees.adresses) ? donnees.adresses : []) {
        const option = document.createElement('option');
        option.value = String(adresse);
        liste.append(option);
      }
    } catch {
      // L'autocomplétion est un confort : son absence ne bloque pas la saisie d'une adresse.
      adressesChargees = false;
    }
  }

  window.ouvrirDialoguePartager = ouvrirModal;

  document.addEventListener('click', (evenement) => {
    const cible = evenement.target.closest('[data-partager-document]');
    if (!cible) return;
    evenement.preventDefault();
    ouvrirModal(Number(cible.dataset.partagerDocument || 0), cible.dataset.partagerTitre || cible.getAttribute('title') || '');
  });

  // Repli sans JavaScript d'écran : la fiche peut demander `?partager=<id>`.
  const parametres = new URLSearchParams(location.search);
  const auto = Number(parametres.get('partager') || 0);
  if (auto > 0) {
    ouvrirModal(auto, parametres.get('titre') || 'ce document');
  }
}
