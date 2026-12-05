
class Component extends DCLogic {
  renderVals() {
    return { p: [
      ['facture', 'Comptoir Électronique SA', '4471', '28.10.2025', '1 284.30', '#0f6cbd', 'Facture QR suisse', 'section paiement et QR en bas'],
      ['courrier', 'Assurances Jurassiennes', 'RC-55021', '18.11.2026', '2 310.40', '#038387', 'Courrier signé', 'formule, signature manuscrite'],
      ['contrat', 'Services Informatiques Exemple SA', 'CM-2027-04', '20.11.2026', '9 600.00', '#8764b8', 'Contrat multipage', 'page 1 sur 6, pages empilées'],
      ['releve', 'Banque Cantonale du Jura', '011', '30.11.2026', '21 734.10', '#ca5010', 'Relevé dense', '18 lignes, chiffres alignés'],
      ['scan', 'ChaufTech Sàrl', '2025-417', '14.11.2025', '486.50', '#c4314b', 'Scan de travers', 'gris, légèrement pivoté']
    ].map(x => ({ k: x[0], e: x[1], n: x[2], d: x[3], m: x[4], c: x[5], t: x[6], s: x[7] })) };
  }
}
