
class Component extends DCLogic {
  renderVals() {
    const p = this.props, k = p.kind || 'facture', e = parseFloat(p.echelle || '1');
    const mt = String(p.montant || '0.00').replace(/\s*CHF\s*/, ''), m = parseFloat(mt.replace(/[\s'\u2019]/g, '')) || 0, ht = m / 1.081;
    const f = (x) => x.toFixed(2).replace(/\B(?=(\d{3})+(?!\d))/g, "'");
    let seed = 0; for (const c of String(p.num || 'x')) seed = (seed * 31 + c.charCodeAt(0)) % 9973;
    const rnd = () => (seed = (seed * 4057 + 7) % 9973) / 9973;
    let qr = '';
    const fin = (x, y) => (x < 7 && y < 7) || (x > 17 && y < 7) || (x < 7 && y > 17);
    for (let y = 0; y < 25; y++) for (let x = 0; x < 25; x++) {
      let on = fin(x, y) ? (x % 24 === 0 || y % 24 === 0 || x === 6 || y === 6 || x === 18 || y === 18 || (x >= 2 && x <= 4 && y >= 2 && y <= 4) || (x >= 20 && x <= 22 && y >= 2 && y <= 4) || (x >= 2 && x <= 4 && y >= 20 && y <= 22)) : rnd() > .52;
      if (fin(x, y) && !((x <= 6 || x >= 18) && (y <= 6 || y >= 18))) on = false;
      if (on) qr += 'M' + x + ' ' + y + 'h1v1h-1z';
    }
    const scan = k === 'scan';
    let solde = 18420.55;
    const T = ['Virement Exemple client', 'Paiement QR Télécom Romande', 'Carte Papeterie du Lac', 'Ordre permanent loyer', 'Paiement QR ChaufTech', 'Virement salaire', 'Frais de tenue de compte', 'Paiement QR Nuage Helvète', 'Versement espèces'];
    const lignes = Array.from({ length: 18 }, (_, i) => { const v = Math.round(rnd() * 180000) / 100, cr = i % 4 === 0; solde += cr ? v : -v; return { d: String(1 + i).padStart(2, '0') + '.11', t: T[i % T.length], db: cr ? '' : f(v), cr: cr ? f(v) : '', s: f(solde) }; });
    return {
      w: Math.round(420 * e + (k === 'contrat' ? 10 * e : 0)), h: Math.round(594 * e + (k === 'contrat' ? 8 * e : 0)),
      tf: 'scale(' + e + ')',
      pgStyle: scan ? 'transform:rotate(-1.6deg) translate(4px,6px);background:#efeee9;color:#3a3a3a' : '',
      intitule: p.intitule || 'Facture', avecQR: !p.intitule || p.intitule === 'Facture',
      isFacture: k === 'facture' || scan, isCourrier: k === 'courrier', isContrat: k === 'contrat', isReleve: k === 'releve',
      emetteur: p.emetteur, num: p.num, date: p.date, montant: mt, coul: p.coul || '#0f6cbd',
      ht: f(ht), tva: f(m - ht), qr, lignes,
      hiTotal: p.surligner === 'total' ? 'background:#fff4ce;outline:2px solid #e0a800;outline-offset:1px' : ''
    };
  }
}
