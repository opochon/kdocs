
class Component extends DCLogic {
  renderVals() {
    const C = ['#0f6cbd', '#c4314b', '#038387', '#8764b8', '#ca5010', '#498205'];
    const R = [
      ['Contrat de maintenance informatique 2027', 'Contrat', 'Informatique des Monts Sàrl', '20.11.2026', 'Documents › 2026 › Contrat', 'Le présent', 'contrat de maintenance', 'couvre les postes et serveurs du site principal'],
      ['Avenant — maintenance imprimantes', 'Contrat', 'Bureautique Romande SA', '03.06.2026', 'Documents › 2026 › Contrat', 'avenant au', 'contrat de maintenance', 'n° 2019-114 portant sur trois copieurs'],
      ['Courrier — renouvellement contrat de maintenance', 'Courrier', 'Commune de Montagne', '20.11.2026', 'Documents › 2026 › Courrier', 'nous confirmons le renouvellement du', 'contrat de maintenance', 'pour l’année 2027'],
      ['Contrat de maintenance chaudière', 'Contrat', 'ChaufTech Sàrl', '12.01.2025', 'Documents › 2025 › Contrat', 'objet du', 'contrat de maintenance', ': révision annuelle et dépannage'],
      ['Résiliation — contrat de maintenance ascenseur', 'Courrier', 'Gérance des Monts SA', '30.09.2024', 'Documents › 2024 › Courrier', 'nous résilions le', 'contrat de maintenance', 'au 31 décembre 2024'],
      ['Offre — contrat de maintenance réseau', 'Offre', 'Comptoir Électronique SA', '14.08.2024', 'Documents › 2024 › Offre', 'proposition de', 'contrat de maintenance', 'avec temps d’intervention de 4 heures']
    ];
    return { res: R.map((r, i) => ({ titre: r[0], type: r[1], emetteur: r[2], date: r[3], chemin: r[4], avant: r[5], terme: r[6], apres: r[7], coul: C[i % 6],
      style: 'display:flex;gap:14px;align-items:flex-start;padding:14px 20px;border-bottom:1px solid #f0f0f0;' + (i === 0 ? 'background:#ebf3fc;box-shadow:inset 3px 0 #0f6cbd' : '') })) };
  }
}
