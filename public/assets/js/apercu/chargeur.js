/**
 * Chargement PARESSEUX des briques navigateur, depuis `public/assets/vendor/` uniquement (aucun CDN).
 * Un script n'est injecté qu'à la première pièce de son type, une seule fois, et la promesse est
 * partagée : deux aperçus simultanés n'ouvrent pas deux fois PDF.js ou SheetJS.
 */

const chargements = new Map();

export function chargerScript(url) {
  if (chargements.has(url)) return chargements.get(url);
  const promesse = new Promise((resolve, reject) => {
    const script = document.createElement('script');
    script.src = url;
    script.async = true;
    script.dataset.brique = url;
    script.addEventListener('load', () => resolve(), { once: true });
    script.addEventListener('error', () => reject(new Error(`brique indisponible : ${url}`)), { once: true });
    document.head.append(script);
  });
  chargements.set(url, promesse);
  return promesse;
}

export async function briqueGlobale(url, nomGlobal) {
  if (!window[nomGlobal]) await chargerScript(url);
  if (!window[nomGlobal]) throw new Error(`brique ${nomGlobal} indisponible`);
  return window[nomGlobal];
}
