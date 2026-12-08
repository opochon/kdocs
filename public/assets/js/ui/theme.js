/**
 * Thème clair / sombre, posé avant le premier rendu pour éviter tout clignotement.
 * Fichier du dépôt : conforme à `script-src 'self'` (aucun script en ligne).
 */
(() => {
  'use strict';
  const racine = document.documentElement;
  const systeme = window.matchMedia('(prefers-color-scheme: dark)');
  const appliquer = () => {
    let choisi = '';
    try { choisi = localStorage.getItem('ged-theme') || ''; } catch { /* stockage refusé : préférence système */ }
    racine.dataset.theme = choisi === 'dark' || choisi === 'light' ? choisi : (systeme.matches ? 'dark' : 'light');
    racine.dataset.bsTheme = racine.dataset.theme;
  };
  appliquer();
  systeme.addEventListener?.('change', () => {
    try { if (localStorage.getItem('ged-theme')) return; } catch { /* ignore */ }
    appliquer();
  });
})();
