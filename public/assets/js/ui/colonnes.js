// Un profil se décrit en données, indépendamment de l'écran métier.
export const COLONNES_PAR_TYPE = {
  defaut: [
    { cle: 'titre', libelle: 'Nom' }, { cle: 'date', libelle: 'Date' },
    { cle: 'emetteur', libelle: 'Émetteur' }, { cle: 'type', libelle: 'Catégorie' },
    { cle: 'statut', libelle: 'Statut' }, { cle: 'taille', libelle: 'Taille' },
  ],
  facture: [
    { cle: 'emetteur', libelle: 'Émetteur' }, { cle: 'titre', libelle: 'N° · titre' },
    { cle: 'date', libelle: 'Date' }, { cle: 'montant', libelle: 'Montant CHF', alignement: 'droite' },
    { cle: 'statut', libelle: 'Statut' },
  ],
};

export function configurerColonnes(table, schema) {
  if (!table || !Array.isArray(schema)) return;
  const cles = new Set(schema.map((c) => c.cle));
  for (const ligne of table.rows) {
    const cellules = [...ligne.cells];
    const gerees = cellules.filter((c) => c.dataset.colonne);
    if (!gerees.length) continue;
    const debut = cellules.indexOf(gerees[0]);
    const avant = cellules.slice(0, debut);
    const apres = cellules.slice(debut).filter((c) => !c.dataset.colonne);
    const ordonnees = [];
    for (const colonne of schema) {
      const cellule = gerees.find((c) => c.dataset.colonne === colonne.cle);
      if (!cellule) continue;
      cellule.hidden = false;
      cellule.classList.toggle('montant-chf', colonne.alignement === 'droite');
      if (cellule.tagName === 'TH') cellule.textContent = colonne.libelle;
      ordonnees.push(cellule);
    }
    const autres = gerees.filter((c) => !cles.has(c.dataset.colonne));
    autres.forEach((c) => { c.hidden = true; });
    ligne.replaceChildren(...avant, ...ordonnees, ...autres, ...apres);
  }
  table.classList.add('table-dense', 'table-collante');
}
