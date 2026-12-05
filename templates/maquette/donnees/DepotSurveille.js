
class Component extends DCLogic {
  renderVals() {
    const E = { 'Classé': ['#f1faf1', '#0e700e'], 'À traiter': ['#ebf3fc', '#115ea3'], 'Doublon': ['#fff4ce', '#835b00'], 'Erreur': ['#fdf3f4', '#b10e1c'] };
    return {
      kpis: [['Reçus aujourd’hui', '18', 'dont 4 par e-mail', '#242424'], ['Garantis (copie vérifiée)', '262 / 262', 'aucune perte', '#0e700e'], ['En attente de classement', '12', 'dans À traiter', '#0f6cbd'], ['Erreurs', '1', 'fichier illisible', '#b10e1c']].map(k => ({ l: k[0], v: k[1], s: k[2], c: k[3] })),
      sources: [['Scanner bureau', '\\\\NAS\\scans\\entree', 'OCR · vers À traiter', 'il y a 40 s', '#0e700e'], ['Boîte e-mail', 'depot@k-ged.local', 'pièces jointes · vers À traiter', 'il y a 3 min', '#0e700e'], ['Export comptabilité', 'D:\\Export\\Factures', 'type Facture imposé', 'hier 18:02', '#bdbdbd']].map((s, i) => ({ nom: s[0], chemin: s[1], regle: s[2], dernier: s[3], pt: s[4],
        style: 'display:grid;grid-template-columns:14px minmax(200px,1.5fr) minmax(160px,1fr) 110px;gap:12px;align-items:center;padding:10px 14px;border-top:' + (i ? '1px solid #f0f0f0' : '0') + ';' + (i === 0 ? 'background:#ebf3fc;box-shadow:inset 3px 0 #0f6cbd' : '') })),
      recus: [['10:42', 'scan_20261204_104155.pdf', 'Scanner bureau', 'Facture · Swisscom · 04.12.2026', 'À traiter'], ['10:31', 'Facture_4471.pdf', 'Boîte e-mail', 'Facture · Fournisseur réseau SA', 'Classé'], ['10:05', 'scan_20261204_100422.pdf', 'Scanner bureau', 'Relevé · Banque cantonale', 'Classé'], ['09:48', 'Facture_4471 (1).pdf', 'Boîte e-mail', 'identique à Facture_4471.pdf', 'Doublon'], ['09:12', 'scan_20261204_091030.pdf', 'Scanner bureau', 'Courrier · émetteur à confirmer', 'À traiter'], ['08:55', 'photo_recu.heic', 'Boîte e-mail', 'format non lisible', 'Erreur'], ['08:30', 'contrat_maintenance_2027.docx', 'Boîte e-mail', 'Contrat · 2027', 'À traiter']].map(r => ({ h: r[0], f: r[1], src: r[2], res: r[3], etat: r[4], bg: E[r[4]][0], fg: E[r[4]][1] }))
    };
  }
}
