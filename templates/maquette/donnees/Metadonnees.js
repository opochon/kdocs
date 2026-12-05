
class Component extends DCLogic {
  constructor(p) { super(p); this.state = { cur: 0 }; }
  renderVals() {
    const C = ['#0f6cbd', '#038387', '#8764b8', '#ca5010', '#498205', '#c4314b'];
    const T = [['Facture', 41, 'Année › Facture › Émetteur', '« Facture », total, TVA, échéance', 'Factures fournisseurs'], ['Relevé', 62, 'Année › Relevé › Banque', 'IBAN, « Solde au », période', '—'], ['Contrat', 11, 'Année › Contrat › Émetteur', '« entre les soussignés », articles, durée', 'Contrats'], ['Courrier', 14, 'Année › Courrier › Émetteur', '« Lieu, le … », formule de politesse', '—'], ['Confirmation de commande', 6, 'Année › Commande › Émetteur', '« votre commande n° », CGV', '—'], ['Décompte', 4, 'Année › Décompte › Émetteur', '« décompte », période, solde', '—'], ['Police d’assurance', 3, 'Année › Assurance › Assureur', '« police n° », prime, échéance', 'Assurances'], ['Décision', 5, 'Année › Décision › Autorité', 'tribunal, autorité, « décide »', '—'], ['Attestation', 3, 'Année › Attestation › Émetteur', '« atteste », sceau', '—'], ['Reçu', 2, 'Année › Reçu › Émetteur', '« reçu », montant payé', '—'], ['Note de crédit', 2, 'Année › Facture › Émetteur', '« note de crédit », montant négatif', '—'], ['Autre', 14, 'Année › Autre', '—', '—']];
    const s = this.state, c = T[s.cur];
    return {
      types: T.map((t, i) => ({ nom: t[0], n: t[1], coul: C[i % 6], pick: () => this.setState({ cur: i }),
        style: 'display:flex;align-items:center;gap:10px;width:100%;height:40px;padding:0 14px;border:0;border-bottom:1px solid #f5f5f5;background:' + (s.cur === i ? '#ebf3fc;box-shadow:inset 3px 0 #0f6cbd;font-weight:600' : '#fff') })),
      cur: { nom: c[0], n: c[1], rangement: c[2], indices: c[3], workflow: c[4] },
      champs: [['Émetteur', 'Référence', 'Annuaire des émetteurs', 'Oui'], ['Date du document', 'Date', 'JJ.MM.AAAA', 'Oui'], ['Montant', 'Montant', 'CHF, 2 décimales', 'Non'], ['Échéance', 'Date', 'JJ.MM.AAAA', 'Non'], ['N° de pièce', 'Texte', 'libre', 'Non'], ['Statut de paiement', 'Liste', 'Payé / À payer / Litige', 'Non']].map(f => ({ nom: f[0], nature: f[1], format: f[2], obl: f[3] }))
    };
  }
}
