
class Component extends DCLogic {
  renderVals() {
    const C = { 'Consultation': '#8a8886', 'Dépôt': '#0f6cbd', 'Métadonnées': '#8764b8', 'Classement': '#038387', 'Partage': '#ca5010', 'Suppression': '#c4314b', 'Approbation': '#0e700e', 'Téléchargement': '#8a8886' };
    const L = [['04.12 10:42', 'Dépôt surveillé', 'Dépôt', 'scan_20261204_104155.pdf', 'Scanner'], ['04.12 10:31', 'Dépôt surveillé', 'Classement', 'Facture_4471.pdf → 2026 › Facture', 'Automatique'], ['04.12 10:12', 'Marie B.', 'Métadonnées', 'Facture n° 4471 — matériel réseau', 'Navigateur'], ['04.12 09:58', 'Olivier P.', 'Approbation', 'Contrat de maintenance 2027 · étape Relecture', 'Navigateur'], ['04.12 09:40', 'Fiduciaire', 'Téléchargement', 'Relevé de compte n° 010', 'Lien de partage'], ['04.12 09:31', 'Luc R.', 'Consultation', 'Plan atelier rez', 'Navigateur'], ['04.12 09:02', 'Olivier P.', 'Partage', 'Dossier 2026 › Facture → Fiduciaire (lecture, 30 j)', 'Navigateur'], ['03.12 17:44', 'Sophie M.', 'Suppression', 'Brouillon note interne', 'Navigateur'], ['03.12 16:20', 'Marie B.', 'Classement', 'Relevé n° 009 → 2026 › Relevé', 'Navigateur'], ['03.12 15:03', 'Olivier P.', 'Consultation', 'Police RC entreprise', 'Mobile'], ['03.12 14:11', 'Dépôt surveillé', 'Dépôt', 'contrat_maintenance_2027.docx', 'E-mail'], ['03.12 11:26', 'Luc R.', 'Métadonnées', 'Bon de livraison 8812', 'Navigateur']];
    const detailDe = (l) => ({
      titre: 'Modification de métadonnées', sous_titre: '04.12.2026 10:12:44 · Marie B. · navigateur, 192.168.1.20', objet: 'Facture n° 4471 — matériel réseau',
      champs: [{ libelle: 'Horodatage', valeur: '04.12.2026 10:12:44', mono: true }, { libelle: 'Événement', valeur: l[2] }, { libelle: 'Auteur', valeur: l[1] }, { libelle: 'Objet', valeur: l[3] }, { libelle: 'Source', valeur: l[4] }],
      avant_apres: [{ champ: 'Émetteur', avant: '—', apres: 'Fournisseur réseau SA' }, { champ: 'Date', avant: '—', apres: '28.11.2026' }],
      a_avant_apres: true, empreinte: '7f3a…c91e', precedent: '41b0…02d7', lien: 'Fiche.dc.html', vide: false
    });
    const lignes = L.map((l, i) => ({ d: l[0], p: l[1], a: l[2], o: l[3], src: l[4], c: C[l[2]], detailJson: JSON.stringify(detailDe(l)),
      style: (i === 2 ? 'background:#ebf3fc;box-shadow:inset 3px 0 #0f6cbd;' : '') }));
    const detail = detailDe(L[2]);
    const actions = [...new Set(L.map((l) => l[2]))].map((a) => ({ valeur: a, libelle: a, sel: false }));
    const utilisateurs = [...new Set(L.map((l) => l[1]))].map((u) => ({ valeur: u, libelle: u, sel: false }));
    const periodes = [['', 'Toute la période'], ['24h', '24 heures'], ['7j', '7 jours'], ['30j', '30 jours'], ['90j', '90 jours']].map(([valeur, libelle]) => ({ valeur, libelle, sel: valeur === '7j' }));
    const onglets = [['activite', 'Activité'], ['connexions', 'Connexions'], ['administration', 'Administration'], ['systeme', 'Système et tâches']].map(([id, libelle]) => ({ id, libelle, url: '/journaux?onglet=' + id, style: id === 'activite' ? 'color:#242424;font-weight:600;border-bottom-color:#0f6cbd' : '' }));
    return { lignes, detail, onglets, actions, utilisateurs, periodes, par_page: 50,
      onglet: 'activite', q: '', resume: '1 284 événements · chaîne d’intégrité vérifiée ✓', verifiees: 1284,
      integrite_ok: false, integrite_ecarts: false, erreur: '', vide: false, csrf: '', export_url: '/journaux/export.csv' };
  }
}
