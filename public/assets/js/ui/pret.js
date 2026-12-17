/**
 * Drapeau de fin de chargement : `data-kg-pret="1"` sur <html> quand la page est chargée et qu'aucune
 * requête asynchrone (fetch, XMLHttpRequest : listes, aperçu…) n'est en cours.
 * Il est retiré dès qu'une requête part ou qu'une navigation interne commence, puis reposé à la fin.
 * Sert aux tests de bout en bout (`attendrePret`) ; aucun effet visible. Fichier du dépôt (CSP `script-src 'self'`).
 */
(() => {
  'use strict';
  const racine = document.documentElement;
  let enCours = 0;
  let charge = document.readyState === 'complete';
  let minuterie = 0;
  let reprise = 0;

  const verifier = () => {
    clearTimeout(minuterie);
    if (!charge || enCours > 0) { racine.removeAttribute('data-kg-pret'); return; }
    // Laisse passer les enchaînements (réponse → nouvelle requête, rendu) avant de déclarer la page prête.
    minuterie = setTimeout(() => {
      requestAnimationFrame(() => {
        if (charge && enCours === 0) racine.setAttribute('data-kg-pret', '1');
      });
    }, 0);
  };
  // Navigation annoncée : le drapeau tombe. Si la page est encore là ensuite (protocole externe comme kdocs://,
  // téléchargement, navigation annulée), elle se revérifie et reprend son drapeau ; une vraie navigation détruit la page.
  const suspendre = () => {
    racine.removeAttribute('data-kg-pret');
    clearTimeout(reprise);
    reprise = setTimeout(verifier, 1500);
  };
  const debut = () => { enCours++; racine.removeAttribute('data-kg-pret'); };
  const fin = () => { enCours = Math.max(0, enCours - 1); verifier(); };

  if (typeof window.fetch === 'function') {
    const original = window.fetch.bind(window);
    window.fetch = (...args) => {
      debut();
      let promesse;
      try { promesse = original(...args); } catch (e) { fin(); throw e; }
      return promesse.finally(fin);
    };
  }
  const ouvrir = XMLHttpRequest.prototype.send;
  XMLHttpRequest.prototype.send = function (...args) {
    debut();
    let termine = false;
    const clore = () => { if (!termine) { termine = true; fin(); } };
    this.addEventListener('loadend', clore);
    try { return ouvrir.apply(this, args); } catch (e) { clore(); throw e; }
  };

  // Navigation interne : le drapeau tombe dès le clic sur un lien du même site ou l'envoi d'un formulaire.
  document.addEventListener('click', (e) => {
    const a = e.target instanceof Element ? e.target.closest('a[href]') : null;
    if (!a || a.origin !== location.origin || a.target === '_blank' || a.hasAttribute('download')
        || (a.hash && a.pathname === location.pathname && a.search === location.search)) return;
    // Après les gestionnaires de la page : un lien traité en JS (preventDefault) ne quitte pas la page.
    setTimeout(() => { if (!e.defaultPrevented) suspendre(); }, 0);
  }, true);
  window.addEventListener('beforeunload', suspendre);
  window.addEventListener('pageshow', () => { charge = true; verifier(); });
  if (charge) verifier();
  else window.addEventListener('load', () => { charge = true; verifier(); });
})();
