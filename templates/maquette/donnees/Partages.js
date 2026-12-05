
class Component extends DCLogic {
  renderVals() {
    const doss = 'M1.5 4.5h6l1.5 1.5h9.5v10h-17z', doc = 'M4 1.5h8l4 4v13H4z';
    const R = [
      ['Comptes annuels 2025', 'dossier · 14 documents', 'Marie B.', 'MB', '#8764b8', '02.12.2026', 'Modification', '—', 1],
      ['Contrat de bail — locaux', 'Documents › 2024 › Contrat', 'Direction', 'DI', '#0f6cbd', '28.11.2026', 'Lecture', '31.12.2026', 0],
      ['Procès-verbal assemblée 2026', 'Documents › 2026 › Courrier', 'Marie B.', 'MB', '#8764b8', '25.11.2026', 'Lecture', 'dans 3 jours', 0],
      ['Factures fournisseurs T4', 'dossier · 22 documents', 'Comptabilité', 'CO', '#038387', '20.11.2026', 'Lecture', '—', 1],
      ['Attestation d’assurance 2027', 'Documents › 2026 › Attestation', 'Direction', 'DI', '#0f6cbd', '18.11.2026', 'Contrôle total', '—', 0],
      ['Offre — rénovation bureaux', 'Documents › 2026 › Offre', 'Marie B.', 'MB', '#8764b8', '10.11.2026', 'Commentaire', '15.12.2026', 0]
    ];
    return { rows: R.map(r => ({ nom: r[0], chemin: r[1], par: r[2], ini: r[3], coul: r[4], le: r[5], droit: r[6], expire: r[7], expCoul: r[7].startsWith('dans') ? '#bc4b09' : '#424242',
      ico: r[8] ? doss : doc, fond: r[8] ? '#ffc83d' : '#fff', trait: r[8] ? '#e0a800' : '#8a8886' })) };
  }
}
