import { preferences } from './preferences.js';

// Volets réutilisables : souris, stylet, tactile et clavier. Aucune taille métier ici.
for (const volet of document.querySelectorAll('[data-redimensionnable]')) {
  const nom = volet.dataset.redimensionnable;
  const memo = preferences(`volet:${nom}`);
  const sens = Number(volet.dataset.redimensionSens) === -1 ? -1 : 1;
  const prise = document.createElement('button');
  prise.type = 'button';
  prise.className = 'redimension-poignee';
  prise.dataset.testid = `redimension-${nom}`;
  prise.setAttribute('role', 'separator');
  prise.setAttribute('aria-orientation', 'vertical');
  prise.setAttribute('aria-label', `Largeur du volet ${nom}`);
  prise.setAttribute('aria-valuemin', '160');
  const appliquer = (valeur) => {
    const max = Math.min(640, Math.max(160, innerWidth - 680));
    const largeur = Math.round(Math.min(max, Math.max(160, Number(valeur) || 280)));
    volet.style.setProperty('--largeur-volet', `${largeur}px`);
    prise.setAttribute('aria-valuemax', String(max));
    prise.setAttribute('aria-valuenow', String(largeur));
    return largeur;
  };
  volet.prepend(prise);
  appliquer(memo.lire('largeur', nom === 'details' ? 340 : 210));
  let depart = null;
  prise.addEventListener('pointerdown', (e) => {
    depart = { x: e.clientX, largeur: volet.getBoundingClientRect().width };
    prise.setPointerCapture(e.pointerId);
    e.preventDefault();
  });
  prise.addEventListener('pointermove', (e) => {
    if (depart) appliquer(depart.largeur + sens * (e.clientX - depart.x));
  });
  const finir = () => {
    if (!depart) return;
    memo.ecrire('largeur', Number(prise.getAttribute('aria-valuenow')));
    depart = null;
  };
  prise.addEventListener('pointerup', finir);
  prise.addEventListener('pointercancel', finir);
  prise.addEventListener('keydown', (e) => {
    if (!['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(e.key)) return;
    e.preventDefault();
    const valeur = e.key === 'Home' ? 160 : e.key === 'End' ? 640
      : Number(prise.getAttribute('aria-valuenow')) + (e.key === 'ArrowRight' ? 16 : -16) * sens;
    memo.ecrire('largeur', appliquer(valeur));
  });
  window.addEventListener('resize', () => appliquer(prise.getAttribute('aria-valuenow')));
}

for (const onglets of document.querySelectorAll('[data-onglets-details]')) {
  const boutons = [...onglets.querySelectorAll('[role="tab"]')];
  const activer = (bouton) => {
    for (const b of boutons) {
      const choisi = b === bouton;
      b.classList.toggle('active', choisi);
      b.setAttribute('aria-selected', String(choisi));
      b.tabIndex = choisi ? 0 : -1;
      const panneau = document.getElementById(b.getAttribute('aria-controls'));
      if (panneau) {
        panneau.hidden = !choisi;
        panneau.setAttribute('aria-labelledby', b.id);
      }
    }
  };
  onglets.addEventListener('click', (e) => {
    const bouton = e.target.closest('[role="tab"]');
    if (bouton) activer(bouton);
  });
  onglets.addEventListener('keydown', (e) => {
    if (!['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(e.key)) return;
    e.preventDefault();
    const i = boutons.indexOf(document.activeElement);
    const index = e.key === 'Home' ? 0 : e.key === 'End' ? boutons.length - 1
      : (i + (e.key === 'ArrowRight' ? 1 : -1) + boutons.length) % boutons.length;
    activer(boutons[index]);
    boutons[index].focus();
  });
  if (boutons[0]) activer(boutons[0]);
}
