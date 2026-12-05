
class Component extends DCLogic {
  renderVals() {
    const C = ['#0f6cbd', '#c4314b', '#038387', '#8764b8', '#ca5010', '#498205', '#8a8886'];
    const doss = 'M1.5 4.5h6l1.5 1.5h9.5v10h-17z', doc = 'M4 1.5h8l4 4v13H4z';
    return {
      favoris: [['Contrat de maintenance informatique 2027', 'Documents › 2026 › Contrat', 'aujourd’hui', 0], ['Factures fournisseurs 2026', 'dossier · 41 documents', 'hier', 1], ['Police RC entreprise', 'Documents › 2026 › Police d’assurance', 'lundi', 0], ['Relevés bancaires', 'dossier · 62 documents', '28.11.2026', 1], ['Tarifs 2027', 'Documents › 2026 › Offre', '25.11.2026', 0], ['Statuts et registre du commerce', 'Documents › Sans date', '12.10.2026', 0]].map(f => ({ nom: f[0], lieu: f[1], quand: f[2], ico: f[3] ? doss : doc, fond: f[3] ? '#ffc83d' : '#fff', trait: f[3] ? '#e0a800' : '#8a8886' })),
      vues: [['Factures non payées', 'Type = Facture · Statut ≠ Payé', '7'], ['À échéance ce trimestre', 'Échéance ≤ 31.03.2027', '4'], ['Contrats en cours', 'Type = Contrat · Échéance ≥ aujourd’hui', '11'], ['Documents sans date', 'Date vide', '32']].map(v => ({ nom: v[0], regle: v[1], n: v[2] })),
      recents: [['Contrat de maintenance informatique 2027', 'il y a 12 min'], ['Facture abonnement fibre — novembre', 'il y a 1 h'], ['Relevé de compte n° 010', 'hier'], ['Attestation de domicile', 'hier'], ['Facture entretien chaudière', 'mardi'], ['Procès-verbal assemblée 2026', 'lundi'], ['Avis de prime 2027', 'lundi']].map((r, i) => ({ nom: r[0], quand: r[1], coul: C[i] }))
    };
  }
}
