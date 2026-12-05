
class Component extends DCLogic {
  renderVals() {
    const a = this.props.actif ?? 'accueil';
    const I = {
      maison: 'M3 8l6-5 6 5v7H3zM7 15v-4h4v4', boite: 'M2 10l2-6h10l2 6v5H2zM2 10h4l1 2h4l1-2h4', docs: 'M3 2h5v14H3zM10 2h5v14h-5z',
      loupe: 'M8 3a5 5 0 110 10A5 5 0 018 3zM12 12l4 4', partage: 'M5 9a2 2 0 110 .1M13 4a2 2 0 110 .1M13 14a2 2 0 110 .1M7 8l4-3M7 10l4 3',
      etoile: 'M9 2l2 5h5l-4 3 2 5-5-3-5 3 2-5-4-3h5z', flux: 'M3 4h4v4H3zM11 10h4v4h-4zM7 6h4v6', corbeille: 'M3 5h12M7 5V3h4v2M5 5l1 11h6l1-11',
      liste: 'M3 4h12M3 9h12M3 14h12', gens: 'M6 8a2.5 2.5 0 100-5 2.5 2.5 0 000 5zM1.5 15c0-2.5 2-4 4.5-4s4.5 1.5 4.5 4M12 8a2 2 0 100-4M13 11c2 .3 3.5 1.6 3.5 4',
      depot: 'M9 2v9M5 7l4 4 4-4M2 12v4h14v-4', journal: 'M4 2h10v14H4zM7 6h4M7 9h4M7 12h2', archive: 'M2 3h14v4H2zM3 7v9h12V7M7 10h4',
      app: 'M9 6a3 3 0 110 6 3 3 0 010-6zM9 1v3M9 14v3M1 9h3M14 9h3', horloge: 'M9 2a7 7 0 110 14A7 7 0 019 2zM9 5v4l3 2', moi: 'M9 8a3 3 0 100-6 3 3 0 000 6zM3 16c0-3 2.5-5 6-5s6 2 6 5'
    };
    const ent = ([id, label, ico, badge, href]) => ({
      label, ico: I[ico], badge: badge || '', href: href || '#', testid: 'menu-' + id,
      style: 'display:flex;align-items:center;gap:10px;height:36px;padding:0 16px;text-decoration:none;color:#242424;' + (a === id ? 'background:#ebebeb;font-weight:600;box-shadow:inset 3px 0 #0f6cbd;' : ''),
      badgeStyle: badge ? 'margin-left:auto;font-size:12px;background:#0f6cbd;color:#fff;border-radius:10px;padding:0 7px;font-weight:400' : 'display:none'
    });
    return {
      haut: [['accueil', 'Accueil', 'maison', '', 'Accueil.dc.html'], ['atraiter', 'À traiter', 'boite', '12', 'ATraiter.dc.html'], ['documents', 'Documents', 'docs', '', 'Main.dc.html'], ['recherche', 'Recherche', 'loupe', '', 'Recherche.dc.html'], ['partages', 'Partagés avec moi', 'partage', '', 'Partages.dc.html'], ['monespace', 'Mon espace', 'etoile', '', 'MonEspace.dc.html'], ['workflows', 'Workflows', 'flux', '3', 'Workflows.dc.html'], ['corbeille', 'Corbeille', 'corbeille', '', 'Corbeille.dc.html']].map(ent),
      admin: [['metadonnees', 'Métadonnées', 'liste', '', 'Metadonnees.dc.html'], ['personnes', 'Personnes et groupes', 'gens', '', 'Personnes.dc.html'], ['depot', 'Dépôt surveillé', 'depot', '', 'DepotSurveille.dc.html'], ['journaux', 'Journaux', 'journal', '', 'Journaux.dc.html'], ['instantanes', 'Instantanés', 'horloge', '', 'Instantanes.dc.html'], ['archives', 'Archives', 'archive', '', 'Archives.dc.html'], ['application', 'Application', 'app', '', 'Application.dc.html']].map(ent),
      bas: [['reglages', 'Mes réglages', 'moi', '', 'Reglages.dc.html']].map(ent)
    };
  }
}
