
class Component extends DCLogic {
  renderVals() {
    const A = [['ARC-2026-00412', 'Facture n° 3920 — fournitures', 'Facture', '02.12.2026', '31.12.2036', 'PDF/A-2b'], ['ARC-2026-00411', 'Relevé de compte n° 009', 'Relevé', '02.12.2026', '31.12.2036', 'PDF/A-2b'], ['ARC-2026-00405', 'Contrat de bail locaux', 'Contrat', '28.11.2026', '10 ans après fin', 'PDF/A-2b'], ['ARC-2026-00398', 'Décompte TVA T3', 'Décompte', '20.11.2026', '31.12.2036', 'PDF/A-2b'], ['ARC-2026-00377', 'Police RC entreprise 2026', 'Police d’assurance', '05.11.2026', '31.12.2031', 'PDF/A-2b'], ['ARC-2016-00102', 'Facture n° 1104 — mobilier', 'Facture', '14.02.2016', '31.12.2026', 'PDF/A-1b'], ['ARC-2016-00099', 'Relevé de compte n° 001 (2016)', 'Relevé', '10.02.2016', '31.12.2026', 'PDF/A-1b'], ['ARC-2025-00950', 'Procès-verbal assemblée 2025', 'Courrier', '30.06.2025', 'permanent', 'PDF/A-2b'], ['ARC-2025-00877', 'Attestation de domicile', 'Attestation', '12.05.2025', '31.12.2030', 'PDF/A-2b'], ['ARC-2025-00610', 'Note de crédit 7781', 'Note de crédit', '03.03.2025', '31.12.2035', 'PDF/A-2b']];
    return { arch: A.map((a, i) => ({ n: a[0], t: a[1], ty: a[2], le: a[3], jusq: a[4], f: a[5], cc: a[4] === '31.12.2026' ? '#b10e1c' : '#242424',
      style: 'display:grid;grid-template-columns:140px minmax(220px,2fr) minmax(120px,1fr) 100px 130px 110px;gap:10px;padding:0 20px;min-height:42px;align-items:center;border-top:1px solid #f0f0f0;font-size:13px;' + (i === 0 ? 'background:#ebf3fc;box-shadow:inset 3px 0 #0f6cbd' : '') })) };
  }
}
