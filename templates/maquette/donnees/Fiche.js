
class Component extends DCLogic {
  constructor(p) { super(p); this.state = { t: 'Propriétés' }; }
  renderVals() {
    const t = this.state.t;
    return {
      tabs: ['Propriétés', 'Versions', 'Accès', 'Activité', 'Liens et notes'].map(l => ({ label: l, pick: () => this.setState({ t: l }), style: t === l ? 'color:#242424;font-weight:600;border-bottom-color:#0f6cbd' : '' })),
      tProps: t === 'Propriétés', tVersions: t === 'Versions', tAcces: t === 'Accès', tActivite: t === 'Activité', tLiens: t === 'Liens et notes',
      versions: [['3', 'Modifiée hors GED (serveur de fichiers)', '21.11.2026 10:02', 'veille', 'Comparer'], ['2', 'Nouvelle version déposée', '20.11.2026 16:40', 'OP', 'Restaurer'], ['1', 'Création (dépôt surveillé)', '20.11.2026 07:41', 'veille', 'Ouvrir']].map(v => ({ n: v[0], quoi: v[1], quand: v[2], qui: v[3], action: v[4] })),
      acces: [['Direction', 'Contrôle total', 'DI', '#0f6cbd'], ['Comptabilité', 'Lecture', 'CO', '#8764b8'], ['Fiduciaire (externe)', 'Lecture · lien expire le 31.12', 'FI', '#8a8886']].map(a => ({ nom: a[0], niveau: a[1], ini: a[2], coul: a[3] })),
      activite: [['Extrait pour modification par OP', 'aujourd’hui 09:40'], ['Partagé avec Fiduciaire (lecture, 30 jours)', 'hier 15:12'], ['Classé « Contrat » et validé par OP', '20.11.2026'], ['Reçu par le dépôt surveillé', '20.11.2026']].map(a => ({ quoi: a[0], quand: a[1] }))
    };
  }
}
