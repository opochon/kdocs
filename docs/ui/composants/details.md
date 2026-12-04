# Volet de détails à onglets

Composant `partiels/onglets-details.twig`, paramètre `prefixe` unique par volet.
Quatre onglets : Aperçu, Propriétés, Accès, Versions. Chaque panneau porte un id `<prefixe>-<cle>`,
`role=tabpanel` et `data-panneau-detail`. Un seul est visible ; le module fixe aria-labelledby.
`cadre.js` fournit clic, flèches gauche/droite, Home/End et tabindex mobile entre les onglets.
Le consommateur remplit ses panneaux avec ses vraies données. Documents garde ses repères existants
et sa visionneuse ; Accès et Versions ouvrent les onglets réels de la fiche du document consulté.
Le document consulté est indépendant de la sélection ; `?doc=` ouvre le volet sans cocher.
Oracle : cadre-v5, quatre noms, un seul panneau visible, aucune case cochée.
