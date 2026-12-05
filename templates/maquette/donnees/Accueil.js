
class Component extends DCLogic {
  constructor(p) { super(p); this.state = { cur: 0 }; }
  renderVals() {
    const C = ['#0f6cbd', '#c4314b', '#038387', '#8764b8', '#ca5010', '#498205'];
    const A = [
      ['Confirmation de commande — porte de service', 'Confirmation de commande', 'Magasin Brico SA', '27.04.2026', '92 %'],
      ['Relevé de compte n° 011 — novembre', 'Relevé', 'Banque Cantonale du Jura', '30.11.2026', '97 %'],
      ['Avis de prime 2027 — RC entreprise', 'Police d’assurance', 'Assurances Jurassiennes', '18.11.2026', '81 %'],
      ['Courrier — renouvellement contrat de maintenance', 'Courrier', 'Commune de Montagne', '20.11.2026', '74 %'],
      ['Facture n° 4471 — matériel réseau', 'Facture', 'Comptoir Électronique SA', '28.10.2026', '95 %']
    ];
    const s = this.state;
    return {
      kpi: [['12', 'À classer', '#835b00', 'ATraiter.dc.html'], ['4', 'Classés cette semaine', '#0e700e', 'Main.dc.html'], ['3', 'Tâches de workflow', '#0f6cbd', 'Workflows.dc.html'], ['131', 'Documents dans le fonds', '#242424', 'Main.dc.html']].map(k => ({ n: k[0], label: k[1], coul: k[2], href: k[3] })),
      aclasser: A.map((d, i) => ({ titre: d[0], meta: d[1] + ' · ' + d[2], pick: () => this.setState({ cur: i }),
        style: 'display:flex;flex-direction:column;gap:2px;width:100%;text-align:left;border:0;border-bottom:1px solid #f5f5f5;padding:10px 16px;background:' + (s.cur === i ? '#ebf3fc;box-shadow:inset 3px 0 #0f6cbd' : 'transparent') })),
      cur: { type: A[s.cur][1], emetteur: A[s.cur][2], date: A[s.cur][3], score: A[s.cur][4], coul: C[s.cur % 6] },
      noop: (e) => e.preventDefault(),
      taches: [['Approuver facture n° 4471', 'Étape 2/3 · validation direction', 'Aujourd’hui', '#c4314b'], ['Contrôler contrat de maintenance', 'Étape 1/2 · relecture', 'Lundi', '#616161'], ['Signer avis de prime 2027', 'Étape 3/3 · signature', 'Mercredi', '#616161']].map(t => ({ titre: t[0], etape: t[1], echeance: t[2], coul: t[3] })),
      recents: [['Facture abonnement fibre — novembre', 'Modifié il y a 12 min'], ['Contrat de maintenance 2027', 'Ouvert ce matin'], ['Relevé de compte n° 010', 'Hier'], ['Attestation de domicile', 'Hier'], ['Facture entretien chaudière', 'Mardi'], ['Procès-verbal assemblée', 'Lundi']].map((r, i) => ({ titre: r[0], quand: r[1], coul: C[i % 6] })),
      activite: [['MB', 'Marie B. a validé « Facture fournitures de bureau »', 'il y a 8 min', '#8764b8'], ['VS', 'La veille a relevé 3 nouveaux scans', 'il y a 21 min', '#038387'], ['OP', 'Vous avez partagé « Contrat de maintenance » avec la Fiduciaire', '09:12', '#0f6cbd'], ['MB', 'Marie B. a refusé l’étape « Contrôle » du circuit Factures', 'hier', '#8764b8'], ['VS', 'Nouvelle version de « Tarifs 2027 » détectée sur le serveur', 'hier', '#038387']].map(v => ({ ini: v[0], quoi: v[1], quand: v[2], coul: v[3] }))
    };
  }
}
