
class Component extends DCLogic {
  constructor(p) { super(p); this.state = { cur: 0, f: 'Tous' }; }
  renderVals() {
    const s = this.state, C = ['#c4314b', '#0f6cbd', '#038387', '#8764b8', '#ca5010', '#498205'];
    const D = [
      ['Confirmation de commande — porte de service', 'Confirmation de commande', 'Magasin Brico SA', '27.04.2026', '92 %', 'aujourd’hui 08:02', 'scan', 'mots « Confirmation de commande », « Votre commande n° », CGV', '1 254.00 CHF', '2026/Confirmation de commande/Magasin Brico SA'],
      ['Relevé de compte n° 011 — novembre', 'Relevé', 'Banque Cantonale du Jura', '30.11.2026', '97 %', 'aujourd’hui 07:41', 'scan', 'IBAN, « Solde au », période du mois', '', '2026/Relevé/Banque Cantonale du Jura'],
      ['Avis de prime 2027 — RC entreprise', 'Police d’assurance', 'Assurances Jurassiennes', '18.11.2026', '81 %', 'hier', 'courriel', '« prime », « police n° », échéance', '2 310.40 CHF', '2026/Police d’assurance/Assurances Jurassiennes'],
      ['Courrier — renouvellement maintenance', 'Courrier', 'Commune de Montagne', '20.11.2026', '74 %', 'hier', 'scan', 'formule « Lieu, le … », signature', '', '2026/Courrier/Commune de Montagne'],
      ['Facture n° 4471 — matériel réseau', 'Facture', 'Comptoir Électronique SA', '28.10.2026', '95 %', 'mardi', 'dépôt', '« Facture », total TTC, échéance', '3 980.00 CHF', '2026/Facture/Comptoir Électronique SA'],
      ['Document sans texte lisible', 'Autre', '', '', '—', 'mardi', 'scan', 'aucun texte : relancer l’OCR', '', '2026/À identifier'],
      ['Attestation de domicile', 'Attestation', 'Contrôle des habitants', '02.11.2026', '88 %', 'lundi', 'scan', '« atteste », sceau', '', '2026/Attestation/Contrôle des habitants'],
      ['Décompte de charges 2025', 'Décompte', 'Gérance des Monts SA', '15.10.2026', '79 %', 'lundi', 'courriel', '« décompte », période, solde', '412.60 CHF', '2026/Décompte/Gérance des Monts SA']
    ];
    const sc = (v) => { const n = parseInt(v, 10); const c = isNaN(n) ? ['#fdf3f4', '#b10e1c'] : n >= 90 ? ['#f1faf1', '#0e700e'] : n >= 80 ? ['#ebf3fc', '#115ea3'] : ['#fff9f5', '#bc4b09']; return 'font-size:11px;border-radius:8px;padding:0 6px;background:' + c[0] + ';color:' + c[1]; };
    const c = D[s.cur];
    const id = 4400 + s.cur * 37;
    const docUrl = '/a-traiter?doc=' + id;
    const montantNu = (c[8] || '—').replace(' CHF', '');
    const kind = ({ 'Relevé': 'releve', 'Courrier': 'courrier', 'Police d’assurance': 'courrier', 'Attestation': 'courrier', 'Autre': 'scan', 'Confirmation de commande': 'scan' })[c[1]] || 'facture';
    const justifications = [
      { champ: 'montant', page: 1, zone: '', style: 'text-align:left;border:0;background:#fff4ce;border-radius:3px;padding:3px 6px;font-size:12px', texte: 'Montant ← « Total CHF ' + montantNu + ' », page 1, en bas du tableau' },
      { champ: 'emetteur', page: 1, zone: '', style: 'text-align:left;border:0;background:#fff;border-radius:3px;padding:3px 6px;font-size:12px', texte: 'Émetteur ← en-tête, page 1' },
      { champ: 'date', page: 1, zone: '', style: 'text-align:left;border:0;background:#fff;border-radius:3px;padding:3px 6px;font-size:12px', texte: 'Date ← « Date : ' + c[3] + ' », page 1' }
    ];
    return {
      filtres: ['Tous', 'Factures', 'Relevés', 'Courriers', 'Confiance faible', 'Erreurs de lecture'].map(l => ({ label: l, url: '/a-traiter?filtre=' + encodeURIComponent(l), pick: null, style: s.f === l ? 'background:#ebf3fc;border-color:#0f6cbd;color:#0f6cbd;font-weight:600' : '' })),
      docs: D.map((d, i) => ({ id: 4400 + i * 37, titre: d[0], type: d[1], emetteur: d[2] || 'émetteur inconnu', recu: d[5], source: d[6], score: d[4], scoreStyle: sc(d[4]), url: '/a-traiter?doc=' + (4400 + i * 37), detailJson: '{}', aria: s.cur === i ? 'true' : '', pick: null,
        style: 'display:flex;flex-direction:column;gap:3px;width:100%;text-align:left;border:0;border-bottom:1px solid #f0f0f0;padding:12px 16px;background:' + (s.cur === i ? '#ebf3fc;box-shadow:inset 3px 0 #0f6cbd' : '#fff'), regle_resume: '' })),
      cur: { id: id, titre: c[0], type: c[1], emetteur: c[2], date: c[3], date_iso: '2026-04-27', score: c[4], raison: c[7], montant: c[8], dossier: c[9], coul: C[s.cur % 6], kind: kind, num: String(id), montantNu: montantNu, montant_saisie: montantNu.replace(/ /g, ""), intitule: c[1] === 'Confirmation de commande' ? 'Confirmation de commande' : (c[1] === 'Décompte' ? 'Décompte' : 'Facture'), emetteurDoc: c[2] || 'Émetteur non lu', source: 'Règle', preuve: c[7], etiquettes_texte: 'facture, 2026', manques_texte: '', motif_suggere: 'Facture', valider_url: '/a-traiter/' + id + '/valider', suivant_url: '/a-traiter?doc=' + (4400 + ((s.cur + 1) % D.length) * 37), ecarter_url: docUrl, apercu_url: '/documents/' + id + '/apercu/fichier', apercu_categorie: 'pdf', pages: 2, justifications: justifications, regle_resume: '' },
      resume: '12 documents · 3 avec erreur de lecture',
      bilan_auto: 8, bilan_a_controler: 12, bilan_en_cours: 0,
      bilan_ligne: '12 à contrôler · 8 classés seuls',
      csrf: '', lot_url: '/a-traiter/valider-lot', lot_valide: 0, lot_refus: {}, selection_nombre: 0,
      types: ['Confirmation de commande', 'Facture', 'Relevé', 'Courrier', 'Contrat'], import: 0
    };
  }
}
