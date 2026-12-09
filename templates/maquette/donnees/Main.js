
class Component extends DCLogic {
  constructor(p) { super(p); this.state = { vue: 'liste', taille: 'M', navW: 260, detW: 360, details: true, tab: 'Aperçu', open: { '2025': true }, folder: '2025/Facture', sel: {}, cur: 3, drag: null }; }
  renderVals() {
    const s = this.state;
    const menu = [['Accueil', null, false, 'Accueil'], ['À traiter', '12', false, 'ATraiter'], ['Documents', null, true, 'Main'], ['Recherche', null, false, 'Recherche'], ['Partagés avec moi', null, false, 'Partages'], ['Mon espace', null, false, 'MonEspace'], ['Workflows', '3', false, 'Workflows'], ['Corbeille', null, false, 'Corbeille'], ['Administration ›', null, false, 'Metadonnees']].map(([label, badge, on, b]) => ({
      label, badge: badge || '', href: b + '.dc.html',
      style: 'rail-link' + (on ? ' rail-link--actif' : ''),
      badgeStyle: badge ? 'rail-badge' : 'invisible'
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
      titre: d[0], type: d[1], emetteur: d[2], date: d[3], statut: d[4], par: d[5], num: d[8], montant: d[9], kind: d[10], coul: ['#0f6cbd', '#c4314b', '#038387', '#8764b8', '#ca5010'][i % 5],
      // Icône de CLASSE/TYPE (dépassement M-Files) : jeton + couleur issus de l'extension réelle.
      icone: { court: 'PDF', couleur: '#c4314b', extension: 'pdf' },
      iconeTestid: '', sel: !!s.sel[i],
      badgeStyle: 'kg-badge kg-badge--info',
      style: 'kg-row kg-cols-documents' + (s.cur === i ? ' kg-row--sel' : ''),
      tileStyle: 'kg-tile' + (s.cur === i ? ' kg-tile--sel' : ''),
      thumbBox: 'kg-thumb kg-thumb--m',
      logo: 'kg-proportion',
      id: i, fiche: '/documents/' + i, dossier: '', ouvert: null,
      pick: () => this.setState({ cur: i, details: true }),
      check: () => this.setState({ sel: { ...s.sel, [i]: !s.sel[i] } }),
      stop: (e) => e.stopPropagation()
    }));
    const c = D[s.cur] || D[0];
    const tabs = ['Aperçu', 'Propriétés', 'Accès', 'Versions'].map(l => ({ label: l, pick: () => this.setState({ tab: l }), style: s.tab === l ? 'kg-actif' : '' }));
    const av = (bg) => 'kg-avatar--m kg-bg-var-kg-' + ({ '#0f6cbd': 'accent', '#8764b8': 'purple', '#038387': 'teal', '#8a8886': 'text-2' }[bg] || 'text-2');
    return {
      navW: s.navW, detW: s.detW, menu, tree, rows, csrf: '', cols: this.cols(), tabs,
      isTuiles: s.vue === 'tuiles', isListe: s.vue === 'liste', tileW: this.tile().w, apercus: s.taille !== 'S', icones: s.taille === 'S',
      btnListe: s.vue === 'liste' ? 'kg-toolbar-actif' : '', btnTuiles: s.vue === 'tuiles' ? 'kg-toolbar-actif' : '',
      voirListe: () => this.setState({ vue: 'liste' }), voirTuiles: () => this.setState({ vue: 'tuiles' }),
      tailles: [['S', 'Petites icônes'], ['M', 'Aperçus moyens'], ['L', 'Grands aperçus']].map(([k, label]) => ({ court: k, label, pick: () => this.setState({ taille: k }), style: s.taille === k ? 'kg-chip--actif' : '' })),
      noSel: nSel === 0, hasSel: nSel > 0, selCount: nSel, showDetails: s.details,
      infoBtnStyle: s.details ? 'kg-toolbar-actif' : '',
      cur: { titre: c[0], type: c[1], taille: c[6], version: c[7], emetteur: c[2], date: c[3], num: c[8], montant: c[9], kind: c[10], coul: ['#0f6cbd', '#c4314b', '#038387', '#8764b8', '#ca5010'][s.cur % 5] },
      pieceEch: String(this.tile().h / 600), detEch: String((s.detW - 34) / 430),
      barStyle: 'kg-toolbar' + (nSel ? ' kg-toolbar--sel' : ''),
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
      style: 'k-tree kg-tree--ligne kg-pl-' + (4 + depth * 18) + 'px' + (on ? ' kg-tree--sel' : ''),
      chemin: key,
      chevStyle: kids ? '' : 'kg-invisible', chevPath: open ? 'M2 3.5l3 3 3-3' : 'M3.5 2l3 3-3 3',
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
