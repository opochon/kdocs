
class Component extends DCLogic {
  constructor(p) { super(p); this.state = { vue: 'liste', taille: 'M', navW: 260, detW: 360, details: true, tab: 'Aperçu', open: { '2025': true }, folder: '2025/Facture', sel: {}, cur: 3, drag: null }; }
  renderVals() {
    const s = this.state;
    const menu = [['Accueil', null, false, 'Accueil'], ['À traiter', '12', false, 'ATraiter'], ['Documents', null, true, 'Main'], ['Recherche', null, false, 'Recherche'], ['Partagés avec moi', null, false, 'Partages'], ['Mon espace', null, false, 'MonEspace'], ['Workflows', '3', false, 'Workflows'], ['Corbeille', null, false, 'Corbeille'], ['Administration ›', null, false, 'Metadonnees']].map(([label, badge, on, b]) => ({
      label, badge: badge || '', href: b + '.dc.html',
      style: 'display:flex;align-items:center;height:36px;padding:0 16px;text-decoration:none;color:#242424;' + (on ? 'background:#ebebeb;font-weight:600;box-shadow:inset 3px 0 #0f6cbd;' : ''),
      badgeStyle: badge ? 'background:#0f6cbd;color:#fff;border-radius:10px;padding:0 7px' : 'display:none'
    }));
    const T = [['2022', 18], ['2023', 21], ['2024', 24], ['2025', 31, ['Contrat', 'Courrier', 'Décompte', 'Facture', 'Police d’assurance', 'Relevé'], [3, 7, 4, 9, 2, 6]], ['2026', 17], ['Sans date', 32]];
    const tree = [];
    T.forEach(([y, c, kids, kc]) => {
      const op = !!s.open[y];
      tree.push(this.node(y, y, c, 0, !!kids, op));
      if (kids && op) kids.forEach((k, i) => tree.push(this.node(y + '/' + k, k, kc[i], 1, false, false)));
    });
    const D = [
      ['Abonnement fibre — novembre', 'Facture', 'Réseaux du Jura SA', '30.11.2025', 'Classé auto', 'OP', '182 Ko', 2, '25-11-0381', '89.90', 'facture'],
      ['Entretien chaudière', 'Facture', 'ChaufTech Sàrl', '14.11.2025', 'À contrôler', 'OP', '96 Ko', 1, '2025-417', '486.50', 'scan'],
      ['Licences bureautique 2026', 'Facture', 'Logiciels Alpins SA', '03.11.2025', 'Validé', 'MB', '240 Ko', 1, 'LA-88120', '2 145.00', 'facture'],
      ['Matériel réseau — commande 4471', 'Facture', 'Comptoir Électronique SA', '28.10.2025', 'Validé', 'OP', '311 Ko', 3, '4471', '1 284.30', 'facture'],
      ['Téléphonie — octobre', 'Facture', 'Télécom Romande SA', '31.10.2025', 'Classé auto', 'OP', '120 Ko', 1, 'TR-1025-7731', '142.65', 'facture'],
      ['Fournitures de bureau', 'Facture', 'Papeterie du Lac', '17.10.2025', 'Validé', 'MB', '75 Ko', 1, '10-2291', '63.20', 'facture'],
      ['Hébergement serveurs T4', 'Facture', 'Nuage Helvète SA', '01.10.2025', 'À contrôler', 'OP', '158 Ko', 1, 'NH-25-0912', '1 020.00', 'facture'],
      ['Révision véhicule', 'Facture', 'Garage des Monts', '22.09.2025', 'Validé', 'OP', '210 Ko', 2, '7704', '734.80', 'scan'],
      ['Assurance flotte — acompte', 'Facture', 'Assurances Jurassiennes', '05.09.2025', 'Classé auto', 'MB', '133 Ko', 1, 'AJ-55021', '1 900.00', 'facture']
    ];
    const badge = { 'Validé': ['#f1faf1', '#0e700e'], 'À contrôler': ['#fff9f5', '#bc4b09'], 'Classé auto': ['#ebf3fc', '#115ea3'] };
    const nSel = Object.keys(s.sel).filter(k => s.sel[k]).length;
    const rows = D.map((d, i) => ({
      titre: d[0], type: d[1], emetteur: d[2], date: d[3], statut: d[4], par: d[5], num: d[8], montant: d[9], kind: d[10], coul: ['#0f6cbd', '#c4314b', '#038387', '#8764b8', '#ca5010'][i % 5], sel: !!s.sel[i],
      badgeStyle: 'justify-self:start;align-self:center;font-size:11px;line-height:16px;padding:0 6px;border-radius:8px;background:' + badge[d[4]][0] + ';color:' + badge[d[4]][1],
      style: 'display:grid;grid-template-columns:' + this.cols() + ';align-items:center;min-height:52px;padding:0 14px;border-bottom:1px solid #f0f0f0;cursor:pointer;' + (s.cur === i ? 'background:#ebf3fc;' : ''),
      tileStyle: 'display:flex;flex-direction:column;border-radius:6px;background:#fff;cursor:pointer;border:1px solid ' + (s.cur === i ? '#0f6cbd;box-shadow:0 0 0 1px #0f6cbd' : '#e0e0e0') + ';',
      thumbBox: 'height:' + this.tile().h + 'px;display:flex;align-items:center;justify-content:center;background:#f5f5f5;border-radius:6px 6px 0 0;overflow:hidden',
      logo: 'height:6%;width:' + (30 + (i * 13) % 35) + '%;background:' + ['#0f6cbd', '#c4314b', '#038387', '#8764b8', '#ca5010'][i % 5] + ';border-radius:2px',
      pick: () => this.setState({ cur: i, details: true }),
      check: () => this.setState({ sel: { ...s.sel, [i]: !s.sel[i] } }),
      stop: (e) => e.stopPropagation()
    }));
    const c = D[s.cur] || D[0];
    const tabs = ['Aperçu', 'Propriétés', 'Accès', 'Versions'].map(l => ({ label: l, pick: () => this.setState({ tab: l }), style: s.tab === l ? 'color:#242424;font-weight:600;border-bottom-color:#0f6cbd' : '' }));
    const av = (bg) => 'width:32px;height:32px;border-radius:50%;flex:none;display:grid;place-items:center;font-size:12px;font-weight:600;color:#fff;background:' + bg;
    return {
      navW: s.navW, detW: s.detW, menu, tree, rows, cols: this.cols(), tabs,
      isTuiles: s.vue === 'tuiles', isListe: s.vue === 'liste', tileW: this.tile().w, apercus: s.taille !== 'S', icones: s.taille === 'S',
      btnListe: s.vue === 'liste' ? 'background:#ebf3fc;color:#0f6cbd;font-weight:600' : '', btnTuiles: s.vue === 'tuiles' ? 'background:#ebf3fc;color:#0f6cbd;font-weight:600' : '',
      voirListe: () => this.setState({ vue: 'liste' }), voirTuiles: () => this.setState({ vue: 'tuiles' }),
      tailles: [['S', 'Petites icônes'], ['M', 'Aperçus moyens'], ['L', 'Grands aperçus']].map(([k, label]) => ({ court: k, label, pick: () => this.setState({ taille: k }), style: s.taille === k ? 'background:#ebf3fc;color:#0f6cbd;font-weight:600' : 'color:#616161' })),
      noSel: nSel === 0, hasSel: nSel > 0, selCount: nSel, showDetails: s.details,
      infoBtnStyle: s.details ? 'background:#ebf3fc;color:#0f6cbd' : '',
      cur: { titre: c[0], type: c[1], taille: c[6], version: c[7], emetteur: c[2], date: c[3], num: c[8], montant: c[9], kind: c[10], coul: ['#0f6cbd', '#c4314b', '#038387', '#8764b8', '#ca5010'][s.cur % 5] },
      pieceEch: String(this.tile().h / 600), detEch: String((s.detW - 34) / 430),
      barStyle: 'display:flex;flex-wrap:wrap;align-items:center;gap:2px;padding:8px 14px;border-bottom:1px solid #e0e0e0;' + (nSel ? 'background:#ebf3fc;' : ''),
      tabApercu: s.tab === 'Aperçu', tabProps: s.tab === 'Propriétés', tabAcces: s.tab === 'Accès', tabVersions: s.tab === 'Versions',
      props: [['Titre', c[0]], ['Type', c[1]], ['Émetteur', c[2]], ['Date du document', c[3]], ['Montant', 'CHF ' + c[9]], ['N° de facture', c[8]], ['Étiquettes', 'fournisseur, 2025']].map(([label, val]) => ({ label, val })),
      acces: [['Direction', 'Groupe', 'Contrôle total', av('#0f6cbd'), 'DI'], ['Comptabilité', 'Groupe', 'Modification', av('#8764b8'), 'CO'], ['Olivier P.', 'Compte', 'Contrôle total', av('#038387'), 'OP'], ['Fiduciaire (externe)', 'Compte', 'Lecture', av('#8a8886'), 'FI']].map(a => ({ nom: a[0], genre: a[1], niveau: a[2], avatar: a[3], ini: a[4] })),
      versions: [['3', 'Nouvelle version déposée', '12.11.2025 09:14', 'OP', 'Restaurer'], ['2', 'Métadonnées corrigées', '03.11.2025 16:02', 'MB', 'Comparer'], ['1', 'Création (dépôt surveillé)', '28.10.2025 07:41', 'Veille', 'Ouvrir']].map(v => ({ n: v[0], quoi: v[1], quand: v[2], qui: v[3], action: v[4] })),
      clearSel: () => this.setState({ sel: {} }),
      toggleDetails: () => this.setState({ details: !s.details }),
      dragNav: (e) => this.startDrag(e, 'navW', 1), dragDet: (e) => this.startDrag(e, 'detW', -1),
      moveDrag: (e) => this.moveDrag(e), endDrag: () => this.setState({ drag: null })
    };
  }
  tile() { return { S: { w: 140, h: 96 }, M: { w: 190, h: 200 }, L: { w: 260, h: 300 } }[this.state.taille]; }
  cols() { return '28px 28px minmax(150px,1.5fr) minmax(150px,1.6fr) 92px 110px 96px 36px'; }
  node(key, label, count, depth, kids, open) {
    const on = this.state.folder === key;
    return {
      label, count,
      style: 'display:flex;align-items:center;gap:4px;height:30px;padding-left:' + (4 + depth * 18) + 'px;padding-right:6px;border-radius:4px;cursor:pointer;' + (on ? 'background:#ebf3fc;font-weight:600;' : ''),
      chevStyle: kids ? '' : 'visibility:hidden', chevPath: open ? 'M2 3.5l3 3 3-3' : 'M3.5 2l3 3-3 3',
      pick: () => this.setState({ folder: key }),
      toggle: (e) => { e.stopPropagation(); this.setState({ open: { ...this.state.open, [key]: !open } }); }
    };
  }
  startDrag(e, key, dir) { e.currentTarget.setPointerCapture(e.pointerId); this.setState({ drag: { key, dir, x: e.clientX, w: this.state[key] } }); }
  moveDrag(e) {
    const d = this.state.drag; if (!d) return;
    const w = Math.max(200, Math.min(560, d.w + d.dir * (e.clientX - d.x)));
    this.setState({ [d.key]: w });
  }
}
