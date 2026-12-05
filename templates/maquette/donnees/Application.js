
class Component extends DCLogic {
  constructor(p) { super(p); this.state = { s: 'État et version' }; }
  renderVals() {
    const s = this.state.s;
    const T = { 'OK': ['#f1faf1', '#0e700e'], 'Attention': ['#fff4ce', '#835b00'] };
    return {
      secs: ['État et version', 'Général', 'Stockage et sauvegardes', 'Reconnaissance (OCR, classement)', 'E-mail entrant et sortant', 'Sécurité et connexion', 'Partages externes', 'Intégrations et API'].map(l => ({ l, pick: () => this.setState({ s: l }), style: 'text-align:left;height:36px;padding:0 10px;border:0;border-radius:4px;font-size:14px;' + (s === l ? 'background:#ebf3fc;color:#115ea3;font-weight:600' : 'background:transparent') })),
      sEtat: s === 'État et version', sAutre: s !== 'État et version', cur: s,
      etat: [['Version', 'rc2_261204_1106', 'à jour', '#0e700e'], ['Base de données', 'MariaDB 11.4', 'connexion OK', '#0e700e'], ['Stockage', '41,2 Go / 500 Go', '8 % utilisé', '#0e700e'], ['Dernière sauvegarde', 'cette nuit 02:00', 'vérifiée ✓', '#0e700e'], ['Index de recherche', '1 204 documents', 'à jour', '#0e700e'], ['File de traitement', '3 en attente', 'OCR en cours', '#835b00']].map(e => ({ l: e[0], v: e[1], s: e[2], c: e[3] })),
      taches: [['Veille du dépôt surveillé', 'toutes les minutes', 'il y a 40 s', 'OK'], ['Sauvegarde', 'chaque nuit 02:00', 'cette nuit', 'OK'], ['Instantanés du volume', 'toutes les heures', '10:00', 'OK'], ['Rappels de workflow', 'chaque heure', '10:00', 'OK'], ['Échéances de conservation', 'chaque lundi', '30.11.2026', 'Attention']].map(t => ({ n: t[0], f: t[1], d: t[2], e: t[3], bg: T[t[3]][0], fg: T[t[3]][1] }))
    };
  }
}
