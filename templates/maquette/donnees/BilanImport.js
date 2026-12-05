
class Component extends DCLogic {
  renderVals() {
    return {
      fond: ['Contrat', 'Courrier', 'Décompte', 'Facture', 'Police d’assurance', 'Relevé', 'Attestation', 'Offre'],
      kpi: [['12', 'reçus', '#242424', '#f5f5f5'], ['8', 'classés', '#0e700e', '#f1faf1'], ['3', 'à vérifier', '#bc4b09', '#fff9f5'], ['1', 'doublon', '#835b00', '#fffbea']].map((k, i) => ({ n: k[0], l: k[1], c: k[2], bg: k[3], testid: i === 3 ? 'bilan-doublons' : '' })),
      verif: [['scan_0007.pdf', 'émetteur non reconnu'], ['scan_0011.pdf', 'date absente sur la pièce'], ['Courrier commune.pdf', 'type incertain : Courrier ou Décision']].map((v, i) => ({ f: v[0], p: v[1], index: i, url: '/a-traiter?import=1&doc=' + (i + 1) })),
      ok: [['Facture fibre décembre.pdf', '2026 › Facture'], ['Relevé n° 012.pdf', '2026 › Relevé'], ['Avis de prime RC.pdf', '2026 › Police d’assurance'], ['Facture fournitures.pdf', '2026 › Facture'], ['Décompte TVA T4.pdf', '2026 › Décompte'], ['Facture hébergement.pdf', '2026 › Facture'], ['Attestation AVS.pdf', '2026 › Attestation'], ['Offre imprimante.pdf', '2026 › Offre']].map((o, i) => ({ f: o[0], o: o[1], index: i, url: '/documents/' + (100 + i) })),
      annee: '2026',
      resume: 'Glissé dans « 2026 » à 11:42 · 12 fichiers',
      import_id: 1, csrf: '',
      verif_nombre: 3, ok_nombre: 8, doublon_nombre: 1,
      verifier_url: '/a-traiter?import=1', fermer_url: '/imports', bilan_url: '/imports?import=1',
      doublon: { index: 0, nom: 'Facture_4471 (1).pdf', original_titre: 'Facture n° 4471', original_url: '/documents/101', date: '28.10.', tenu: true, action_url: '/imports/1/doublon' },
      message: '', erreur: '', recents: []
    };
  }
}
