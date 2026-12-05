
class Component extends DCLogic {
  renderVals() {
    return {
      fond: ['Contrat', 'Courrier', 'Décompte', 'Facture', 'Police d’assurance', 'Relevé', 'Attestation', 'Offre'],
      kpi: [['12', 'reçus', '#242424', '#f5f5f5'], ['8', 'classés', '#0e700e', '#f1faf1'], ['3', 'à vérifier', '#bc4b09', '#fff9f5'], ['1', 'doublon', '#835b00', '#fffbea']].map(k => ({ n: k[0], l: k[1], c: k[2], bg: k[3] })),
      verif: [['scan_0007.pdf', 'émetteur non reconnu'], ['scan_0011.pdf', 'date absente sur la pièce'], ['Courrier commune.pdf', 'type incertain : Courrier ou Décision']].map(v => ({ f: v[0], p: v[1] })),
      ok: [['Facture fibre décembre.pdf', '2026 › Facture'], ['Relevé n° 012.pdf', '2026 › Relevé'], ['Avis de prime RC.pdf', '2026 › Police d’assurance'], ['Facture fournitures.pdf', '2026 › Facture'], ['Décompte TVA T4.pdf', '2026 › Décompte'], ['Facture hébergement.pdf', '2026 › Facture'], ['Attestation AVS.pdf', '2026 › Attestation'], ['Offre imprimante.pdf', '2026 › Offre']].map(o => ({ f: o[0], o: o[1] }))
    };
  }
}
