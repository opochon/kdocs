/**
 * Numériser plusieurs pages (lot multipage) — depuis le Dépôt rapide, sur smartphone.
 *
 * Références : MDN « <input type="file"> », attribut `capture` (capture="environment" = caméra arrière) ;
 * MDN « IndexedDB API » ; MDN « MediaDevices.getUserMedia() » (non utilisé ici : le champ fichier avec
 * `capture` ouvre l'appareil photo natif, qui marche sans HTTPS ni autorisation de page).
 *
 * Les pages prises sont gardées dans IndexedDB jusqu'à l'envoi RÉUSSI : un rechargement, une coupure de
 * réseau ou la fermeture de l'onglet ne les perd pas. L'envoi est un seul POST /deposer (multipage=1) ;
 * le serveur assemble UN PDF dans l'ordre reçu. Aucune dépendance.
 */

const BASE = 'ged-multipage';
const MAGASIN = 'brouillon';
const CLE = 'courant';
const COTE_MAX = 2600;

const dialogue = document.querySelector('[data-multipage]');
if (dialogue) {
  const liste = dialogue.querySelector('[data-multipage-liste]');
  const message = dialogue.querySelector('[data-multipage-message]');
  const compteur = dialogue.querySelector('[data-multipage-compteur]');
  const champPhoto = dialogue.querySelector('[data-multipage-photo]');
  const champGalerie = dialogue.querySelector('[data-multipage-galerie]');
  const boutonEnvoyer = dialogue.querySelector('[data-multipage-envoyer]');
  const declencheurs = document.querySelectorAll('[data-multipage-ouvrir]');
  /** @type {Array<{id:string, nom:string, blob:Blob, url:string}>} */
  let pages = [];
  let occupe = false;

  const ouvrirBase = () => new Promise((resolve, reject) => {
    if (!('indexedDB' in window)) { reject(new Error('IndexedDB indisponible')); return; }
    const requete = indexedDB.open(BASE, 1);
    requete.onupgradeneeded = () => requete.result.createObjectStore(MAGASIN);
    requete.onsuccess = () => resolve(requete.result);
    requete.onerror = () => reject(requete.error);
  });

  async function lireBrouillon() {
    const base = await ouvrirBase();
    return new Promise((resolve, reject) => {
      const r = base.transaction(MAGASIN).objectStore(MAGASIN).get(CLE);
      r.onsuccess = () => { base.close(); resolve(Array.isArray(r.result) ? r.result : []); };
      r.onerror = () => { base.close(); reject(r.error); };
    });
  }

  async function ecrireBrouillon() {
    const base = await ouvrirBase();
    const brut = pages.map((p) => ({ id: p.id, nom: p.nom, blob: p.blob }));
    return new Promise((resolve, reject) => {
      const t = base.transaction(MAGASIN, 'readwrite');
      if (brut.length === 0) t.objectStore(MAGASIN).delete(CLE); else t.objectStore(MAGASIN).put(brut, CLE);
      t.oncomplete = () => { base.close(); resolve(); };
      t.onerror = () => { base.close(); reject(t.error); };
    });
  }

  function dire(texte, erreur = false) {
    message.textContent = texte;
    message.setAttribute('role', erreur ? 'alert' : 'status');
    message.dataset.etat = erreur ? 'erreur' : 'info';
  }

  async function sauver() {
    try { await ecrireBrouillon(); } catch (e) {
      dire('Les pages ne peuvent pas être gardées sur cet appareil : envoyez-les avant de quitter.', true);
    }
  }

  function majDeclencheurs() {
    for (const d of declencheurs) {
      const base = d.dataset.libelle || 'Numériser plusieurs pages';
      d.textContent = pages.length > 0 ? `Reprendre le scan (${pages.length} page${pages.length > 1 ? 's' : ''})` : base;
    }
  }

  function dessiner() {
    liste.replaceChildren();
    pages.forEach((page, i) => {
      const li = document.createElement('li');
      li.className = 'kg-mp-page';
      li.dataset.testid = `multipage-page-${i + 1}`;
      li.dataset.pageId = page.id;
      const img = document.createElement('img');
      img.className = 'kg-mp-vignette';
      img.src = page.url;
      img.alt = `Page ${i + 1}`;
      const num = document.createElement('span');
      num.className = 'kg-mp-numero';
      num.textContent = `Page ${i + 1}`;
      const actions = document.createElement('span');
      actions.className = 'kg-mp-actions';
      actions.append(
        bouton('↑', `Monter la page ${i + 1}`, `multipage-monter-${i + 1}`, i === 0, () => deplacer(i, -1)),
        bouton('↓', `Descendre la page ${i + 1}`, `multipage-descendre-${i + 1}`, i === pages.length - 1, () => deplacer(i, 1)),
        bouton('Supprimer', `Supprimer la page ${i + 1}`, `multipage-supprimer-${i + 1}`, false, () => retirer(i)),
      );
      li.append(img, num, actions);
      liste.append(li);
    });
    compteur.textContent = pages.length === 0 ? 'Aucune page pour l’instant.' : `${pages.length} page${pages.length > 1 ? 's' : ''}, dans l’ordre du document.`;
    boutonEnvoyer.disabled = pages.length === 0 || occupe;
    majDeclencheurs();
  }

  function bouton(texte, libelle, testid, desactive, action) {
    const b = document.createElement('button');
    b.type = 'button';
    b.className = 'kg-btn kg-btn--sm';
    b.textContent = texte;
    b.setAttribute('aria-label', libelle);
    b.dataset.testid = testid;
    b.disabled = desactive || occupe;
    b.addEventListener('click', action);
    return b;
  }

  async function deplacer(i, delta) {
    const j = i + delta;
    if (j < 0 || j >= pages.length) return;
    [pages[i], pages[j]] = [pages[j], pages[i]];
    dessiner();
    await sauver();
  }

  async function retirer(i) {
    const [page] = pages.splice(i, 1);
    if (page) URL.revokeObjectURL(page.url);   // simple retrait de la vue du brouillon : l'envoi n'a pas eu lieu
    dessiner();
    await sauver();
  }

  /** Réduit une photo de téléphone (12 Mpx) avant stockage et envoi ; en cas de doute, l'original est gardé. */
  async function reduire(fichier) {
    try {
      if (typeof createImageBitmap !== 'function') return fichier;
      const image = await createImageBitmap(fichier, { imageOrientation: 'from-image' });
      const echelle = Math.min(1, COTE_MAX / Math.max(image.width, image.height));
      if (echelle >= 1) { image.close?.(); return fichier; }
      const toile = document.createElement('canvas');
      toile.width = Math.round(image.width * echelle);
      toile.height = Math.round(image.height * echelle);
      toile.getContext('2d').drawImage(image, 0, 0, toile.width, toile.height);
      image.close?.();
      const blob = await new Promise((resolve) => toile.toBlob(resolve, 'image/jpeg', 0.85));
      return blob || fichier;
    } catch { return fichier; }
  }

  async function ajouter(fichiers) {
    const images = [...fichiers].filter((f) => f && f.size > 0 && /^image\//.test(f.type || 'image/'));
    for (const f of images) {
      if (pages.length >= 40) { dire('40 pages au plus par document : envoyez celui-ci puis recommencez.', true); break; }
      const blob = await reduire(f);
      const id = (crypto.randomUUID ? crypto.randomUUID() : String(Date.now()) + Math.random().toString(16).slice(2));
      pages.push({ id, nom: f.name || `page-${pages.length + 1}.jpg`, blob, url: URL.createObjectURL(blob) });
    }
    dessiner();
    await sauver();
    if (images.length > 0) dire(`${pages.length} page${pages.length > 1 ? 's' : ''} prête${pages.length > 1 ? 's' : ''}. Ajoutez-en ou envoyez.`);
  }

  async function jeton() {
    const r = await fetch('/explorateur/jeton', { credentials: 'same-origin', headers: { Accept: 'application/json' }, cache: 'no-store' });
    if (!r.ok) throw new Error('jeton de sécurité indisponible');
    const d = await r.json();
    if (!d || typeof d.csrf !== 'string' || d.csrf === '') throw new Error('jeton de sécurité absent');
    return d.csrf;
  }

  async function envoyer() {
    if (pages.length === 0 || occupe) return;
    occupe = true;
    dessiner();
    dire(`Envoi de ${pages.length} pages…`);
    try {
      const donnees = new FormData();
      pages.forEach((p, i) => donnees.append('fichiers[]', p.blob, `page-${String(i + 1).padStart(2, '0')}.jpg`));
      donnees.append('multipage', '1');
      donnees.append('destination', 'ingestion');
      donnees.append('doublon', 'refuser');
      donnees.append('contexte', 'Scan de plusieurs pages');
      const reponse = await fetch('/deposer', {
        method: 'POST', credentials: 'same-origin', body: donnees,
        headers: { 'X-CSRF-Token': await jeton(), 'X-Ged-Reponse': 'json', Accept: 'application/json' },
      });
      let corps = null;
      try { corps = await reponse.json(); } catch { corps = null; }
      if (!reponse.ok || !corps) {
        throw new Error(corps && corps.cause ? corps.cause : `envoi refusé (HTTP ${reponse.status}) : vos pages sont conservées, réessayez`);
      }
      const resultats = Array.isArray(corps.resultats) ? corps.resultats : [];
      const recu = resultats.some((r) => r.statut === 'recu');
      const doublon = resultats.some((r) => r.statut === 'doublon');
      if (!recu && !doublon) {
        throw new Error((resultats[0] && (resultats[0].cause || resultats[0].detail)) || 'le document n’a pas été reçu : vos pages sont conservées');
      }
      // Envoi réussi (ou document déjà connu) : seulement maintenant le brouillon local est vidé.
      const n = pages.length;
      for (const p of pages) URL.revokeObjectURL(p.url);
      pages = [];
      occupe = false;
      await sauver();
      dessiner();
      dire(doublon && !recu
        ? 'Ce document est déjà dans la GED : il n’a pas été ajouté une seconde fois.'
        : `Document de ${n} page${n > 1 ? 's' : ''} envoyé : il arrive dans « À traiter ».`);
      dialogue.dataset.envoye = '1';
    } catch (e) {
      occupe = false;
      dessiner();
      dire(e instanceof Error ? e.message : 'envoi interrompu : vos pages sont conservées, réessayez', true);
    }
  }

  function ouvrir() {
    delete dialogue.dataset.envoye;
    if (typeof dialogue.showModal === 'function') { if (!dialogue.open) dialogue.showModal(); } else dialogue.setAttribute('open', '');
    dessiner();
    if (pages.length > 0) dire('Scan en cours repris : vos pages sont là.');
  }

  for (const d of declencheurs) {
    d.addEventListener('click', () => {
      // Le menu « Dépôt rapide » est un <details> : on le referme avant d'ouvrir le dialogue.
      d.closest('details')?.removeAttribute('open');
      ouvrir();
    });
  }
  dialogue.querySelector('[data-multipage-prendre]').addEventListener('click', () => champPhoto.click());
  dialogue.querySelector('[data-multipage-choisir]').addEventListener('click', () => champGalerie.click());
  dialogue.querySelector('[data-multipage-fermer]').addEventListener('click', () => dialogue.close());
  boutonEnvoyer.addEventListener('click', () => { envoyer(); });
  for (const champ of [champPhoto, champGalerie]) {
    champ.addEventListener('change', () => {
      const fichiers = [...champ.files];
      champ.value = '';
      ajouter(fichiers).catch(() => dire('Cette photo n’a pas pu être ajoutée.', true));
    });
  }

  // Reprise : les pages d'un scan interrompu reviennent seules, le libellé du menu le dit.
  lireBrouillon().then((brut) => {
    pages = brut.filter((p) => p && p.blob instanceof Blob)
      .map((p) => ({ id: String(p.id), nom: String(p.nom || 'page.jpg'), blob: p.blob, url: URL.createObjectURL(p.blob) }));
    dessiner();
  }).catch(() => { dessiner(); });
  window.GedMultipage = { ouvrir };
}
