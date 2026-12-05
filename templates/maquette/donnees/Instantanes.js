
class Component extends DCLogic {
  renderVals() {
    const E = { 'Supprimé': ['#fdf3f4', '#b10e1c'], 'Modifié': ['#ebf3fc', '#115ea3'], 'Renommé': ['#fff4ce', '#835b00'], 'Déplacé': ['#fff4ce', '#835b00'], 'Ajouté': ['#f1faf1', '#0e700e'] };
    const V = [['09:14', 'Plan atelier rez.pdf', 'Atelier › Plans', 'Supprimé', 'Luc R.', 'disque · PC-ATELIER', 1], ['09:14', 'Plan atelier 1er.pdf', 'Atelier › Plans', 'Supprimé', 'Luc R.', 'disque · PC-ATELIER', 1], ['08:52', 'Tarifs 2027.xlsx', '2026 › Offre', 'Modifié', 'Marie B.', 'disque · Excel', 0], ['08:40', 'Bon de livraison 8812.pdf', 'Atelier', 'Renommé', 'Luc R.', 'application', 0], ['08:31', 'Facture n° 4471.pdf', '2026 › Facture', 'Modifié', 'Marie B.', 'application', 0], ['08:05', 'Relevés 2019', '2019', 'Supprimé', 'Sophie M.', 'application → corbeille', 0], ['07:58', 'scan_20261204_075501.pdf', 'À traiter', 'Ajouté', 'Dépôt surveillé', 'scanner', 0], ['hier 19:12', 'Contrat bail locaux.pdf', '2026 › Contrat', 'Déplacé', 'Olivier P.', 'disque · Explorateur', 0], ['hier 18:20', 'ancien_logo.png', 'Communication', 'Supprimé', 'compte inconnu', 'disque · audit inactif alors', 0]];
    return {
      ticks: [['0', '27.11'], ['14', '29.11'], ['28', '01.12'], ['42', '02.12'], ['55', '03.12 18:00'], ['70', '04.12 00:00'], ['85', '04.12 06:00'], ['100', 'maintenant']].map(t => ({ x: t[0], l: t[1] })),
      ev: V.map((e, i) => ({ q: e[0], f: e[1], dos: e[2], a: e[3], qui: e[4], par: e[5], sel: !!e[6], bg: E[e[3]][0], fg: E[e[3]][1],
        style: 'display:grid;grid-template-columns:24px 110px minmax(220px,2fr) 130px 150px 110px;gap:10px;padding:0 20px;min-height:48px;align-items:center;border-top:1px solid #f0f0f0;font-size:13px;' + (i === 0 ? 'background:#ebf3fc;box-shadow:inset 3px 0 #0f6cbd' : (e[6] ? 'background:#f5f9fd' : '')) }))
    };
  }
}
