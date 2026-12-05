
class Component extends DCLogic {
  renderVals() {
    const fil = [
      { label: 'Documents', href: 'Main.dc.html', lien: true, actif: false },
      { label: '2026', href: 'Main.dc.html?dossier=2026', lien: true, actif: false },
      { label: 'Contrat', href: 'Main.dc.html?dossier=2026%2FContrat', lien: true, actif: false },
      { label: 'Contrat de maintenance informatique 2027', href: 'Fiche.dc.html', lien: false, actif: true }
    ];
    return {
      fil,
      bandeau: {
        titre: 'Marie B. a enregistré une version pendant que vous travailliez',
        detail: 'Vous avez extrait le document à 09:40. Marie a déposé la v4 à 10:52. Vous réintégrez à 11:20 : votre copie est conservée, rien n’est écrasé. Choisissez comment continuer.'
      },
      autre: {
        auteur: 'Marie B.', initiales: 'MB', couleur: '#8764b8', version: 4,
        quand: 'aujourd’hui 10:52', commentaire: 'délais revus avec le prestataire',
        changements: [
          { titre: 'Art. 2 Durée', mots: [{ texte: '— inchangé', del: false, ins: false, egal: true }] },
          { titre: 'Art. 4 Délais d’intervention', mots: [{ texte: 'Le prestataire intervient dans les', del: false, ins: false, egal: true }, { texte: 'quatre', del: true, ins: false, egal: false }, { texte: 'deux', del: false, ins: true, egal: false }, { texte: 'heures ouvrables pour les pannes bloquantes…', del: false, ins: false, egal: true }] },
          { titre: 'Art. 7 Résiliation', mots: [{ texte: 'Préavis de', del: false, ins: false, egal: true }, { texte: 'trois', del: true, ins: false, egal: false }, { texte: 'six', del: false, ins: true, egal: false }, { texte: 'mois avant l’échéance.', del: false, ins: false, egal: true }] }
        ],
        texte: '', texte_seul: false, compte: '2 changements par rapport à la v3'
      },
      mien: {
        auteur: 'Olivier P.', initiales: 'OP', couleur: '#038387', version: 0,
        quand: 'aujourd’hui 11:20', commentaire: '',
        changements: [
          { titre: 'Art. 2 Durée', mots: [{ texte: 'Le contrat prend effet le 1er janvier 2027 pour une durée', del: false, ins: false, egal: true }, { texte: 'd’un an', del: true, ins: false, egal: false }, { texte: 'de deux ans', del: false, ins: true, egal: false }, { texte: '.', del: false, ins: false, egal: true }] },
          { titre: 'Art. 4 Délais d’intervention', mots: [{ texte: '— inchangé (quatre heures)', del: false, ins: false, egal: true }] },
          { titre: 'Art. 5 Confidentialité', mots: [{ texte: 'Les données du client restent hébergées en Suisse.', del: false, ins: true, egal: false }] }
        ],
        texte: '', texte_seul: false, compte: '2 changements par rapport à la v3 · aucun ne touche les mêmes articles que Marie'
      },
      base_version: 3,
      actions: {
        ouvert: true, csrf: '', fusionner_url: '/documents/1/conflit/abc/comparaison',
        poster_url: '/documents/1/conflit/abc', deposer_libelle: 'Déposer ma copie comme v5',
        garder_libelle: 'Garder la v4 de Marie, archiver ma copie', demander_libelle: 'Demander à Marie'
      },
      etat: { visible: false, texte: '', retour_url: '/documents/1' },
      note: 'Quel que soit le choix, les trois textes (v3, v4 de Marie, votre copie) restent dans l’historique des versions.',
      telechargements: { mine_url: '/documents/1/conflit/abc/copie?cote=mine', autre_url: '/documents/1/conflit/abc/copie?cote=autre', base_url: '/documents/1/conflit/abc/copie?cote=base' },
      demande_envoyee: false, succes: ''
    };
  }
}
