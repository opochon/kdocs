
class Component extends DCLogic {
  renderVals() {
    const doss = 'M1.5 4.5h6l1.5 1.5h9.5v10h-17z', doc = 'M4 1.5h8l4 4v13H4z';
    const X = [['Brouillon note interne', '2026 › Courrier', '03.12.2026', 'Sophie M.', 'restaurable', 0, 1], ['Facture_4471 (1).pdf', 'À traiter', '04.12.2026', 'Dépôt surveillé', 'restaurable', 0, 1], ['Anciens plans', 'Atelier', '20.11.2026', 'Luc R.', 'restaurable', 1, 0], ['Offre caduque 2025', '2025 › Offre', '15.11.2026', 'Olivier P.', 'restaurable', 0, 0], ['Scan illisible', 'À traiter', '10.11.2026', 'Marie B.', 'restaurable', 0, 0], ['Relevé n° 004 (doublon)', '2026 › Relevé', '07.11.2026', 'Marie B.', 'restaurable', 0, 0], ['Facture n° 3001', '2026 › Facture', '05.11.2026', 'Luc R.', 'conservation légale', 0, 0]];
    const items = X.map((x, i) => ({ id: i + 1, n: x[0], o: x[1], le: x[2], par: x[3], purge: x[4], sel: !!x[6], gel: /conservation/.test(x[4]),
      ico: x[5] ? doss : doc, fond: x[5] ? '#ffc83d' : '#fff', trait: x[5] ? '#e0a800' : '#8a8886', pc: /conservation/.test(x[4]) ? '#835b00' : '#616161',
      restaurer_url: '/corbeille/' + (i + 1) + '/restaurer', purger_url: '/corbeille/' + (i + 1) + '/purger',
      detailJson: JSON.stringify({ titre: x[0], sous_titre: 'Document à la corbeille', champs: [{ libelle: 'Emplacement d’origine', valeur: x[1], mono: true }, { libelle: 'Supprimé le', valeur: x[2] }, { libelle: 'Supprimé par', valeur: x[3] }, { libelle: 'État', valeur: x[4] }] }),
      style: (x[6] ? 'background:#ebf3fc;' : '') }));
    const selection = items.filter((x) => x.sel).length;
    return { items, total: items.length, taille: '14,2 Mo', selection_nombre: selection, selection_texte: selection + ' sélectionnés sur ' + items.length + ' · 14,2 Mo', restaurer_desactive: selection === 0,
      message: '', indisponible: false, vide: false, csrf: '' };
  }
}
