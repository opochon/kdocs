
class Component extends DCLogic {
  renderVals() {
    return {
      taches: [['Facture n° 4471 — matériel réseau', 'Factures fournisseurs', 'Étape 2/3 : validation direction', 'Marie B.', 'aujourd’hui', '#c4314b'], ['Contrat de maintenance informatique 2027', 'Contrats', 'Étape 1/2 : relecture', 'Direction', 'lundi', '#616161'], ['Avis de prime 2027 — RC entreprise', 'Assurances', 'Étape 3/3 : signature', 'Comptabilité', 'mercredi', '#616161']].map((t, i) => ({ doc: t[0], circuit: t[1], etape: t[2], par: t[3], echeance: t[4], coul: t[5],
        style: 'display:flex;align-items:center;gap:14px;padding:14px 20px;border-bottom:1px solid #f0f0f0;' + (i === 0 ? 'background:#ebf3fc;box-shadow:inset 3px 0 #0f6cbd' : '') })),
      circuits: [['Factures fournisseurs', 'classement « Facture »', ['Contrôle', 'Validation direction', 'Paiement'], '4', 'Actif'], ['Contrats', 'classement « Contrat »', ['Relecture', 'Signature'], '1', 'Actif'], ['Assurances', 'dossier Police d’assurance', ['Contrôle', 'Comptabilité', 'Signature'], '1', 'Actif'], ['Notes de frais', 'dépôt dans « Frais »', ['Responsable', 'Comptabilité'], '0', 'Brouillon']].map(c => ({ nom: c[0], declencheur: c[1], encours: c[3], etat: c[4], bg: c[4] === 'Actif' ? '#f1faf1' : '#f5f5f5', fg: c[4] === 'Actif' ? '#0e700e' : '#616161',
        etapes: c[2].map((n, i) => ({ n, f: i < c[2].length - 1 ? '→' : '' })) })),
      suivi: [['✓', 'Contrôle', 'Marie B. · hier 14:02 · « montant conforme au bon »', '#0e700e'], ['2', 'Validation direction', 'vous · à faire aujourd’hui', '#0f6cbd'], ['3', 'Paiement', 'Comptabilité · en attente', '#bdbdbd']].map(s => ({ sym: s[0], etape: s[1], detail: s[2], coul: s[3] }))
    };
  }
}
