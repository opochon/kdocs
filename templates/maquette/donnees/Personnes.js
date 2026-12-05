
class Component extends DCLogic {
  constructor(p) { super(p); this.state = { t: 'Personnes (6)' }; }
  renderVals() {
    const t = this.state.t, ok = '●', non = '○';
    const C = [['Olivier P.', 'olivier.p@exemple.ch', 'Direction', 'Administrateur', 'aujourd’hui', 'Actif', 'OP', '#038387'], ['Marie B.', 'marie.b@exemple.ch', 'Comptabilité, Direction', 'Gestionnaire documentaire', 'aujourd’hui', 'Actif', 'MB', '#8764b8'], ['Luc R.', 'luc.r@exemple.ch', 'Atelier', 'Contributeur', 'hier', 'Actif', 'LR', '#ca5010'], ['Fiduciaire', 'contact@fiduciaire-exemple.ch', 'Externes', 'Lecteur', '28.11.2026', 'Invité', 'FI', '#8a8886'], ['Sophie M.', 'sophie.m@exemple.ch', 'RH', 'Gestionnaire documentaire', '12.11.2026', 'Actif', 'SM', '#498205'], ['Ancien stagiaire', 'stage@exemple.ch', '—', 'Lecteur', '03.06.2026', 'Désactivé', 'AS', '#bdbdbd']];
    const E = { 'Actif': ['#f1faf1', '#0e700e'], 'Invité': ['#ebf3fc', '#115ea3'], 'Désactivé': ['#f5f5f5', '#616161'] };
    return {
      tabs: ['Personnes (6)', 'Groupes (5)', 'Rôles (4)', 'Matrice des permissions'].map(l => ({ label: l, pick: () => this.setState({ t: l }), style: t === l ? 'color:#242424;font-weight:600;border-bottom-color:#0f6cbd' : '' })),
      tComptes: t !== 'Matrice des permissions', tMatrice: t === 'Matrice des permissions',
      comptes: C.map((c, i) => ({ nom: c[0], mail: c[1], groupes: c[2], role: c[3], vu: c[4], etat: c[5], ini: c[6], coul: c[7], bg: E[c[5]][0], fg: E[c[5]][1],
        style: 'display:grid;grid-template-columns:24px 36px minmax(180px,1.6fr) minmax(120px,1.2fr) minmax(140px,1.2fr) 90px 90px;gap:10px;align-items:center;min-height:54px;padding:0 16px;border-bottom:1px solid #f0f0f0;' + (i === 1 ? 'background:#ebf3fc' : '') })),
      matrice: [['Voir les documents', ok, ok, ok, ok], ['Déposer et charger', ok, ok, ok, non], ['Classer et valider', ok, ok, non, non], ['Modifier les métadonnées', ok, ok, ok, non], ['Supprimer (corbeille)', ok, ok, non, non], ['Purger la corbeille', ok, non, non, non], ['Partager en externe', ok, ok, non, non], ['Gérer l’accès des dossiers', ok, ok, non, non], ['Concevoir les workflows', ok, non, non, non], ['Administration', ok, non, non, non]].map(m => ({ p: m[0], a: m[1], g: m[2], c: m[3], l: m[4] }))
    };
  }
}
