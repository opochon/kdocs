// Ingestion — formulaires des comptes courrier, sans secret OAuth dans le DOM.
for (const formulaire of document.querySelectorAll('[data-testid="formulaire-compte"], [data-testid="formulaire-compte-edition"]')) {
  const type = formulaire.querySelector('[name="type_compte"]');
  const mot = formulaire.querySelector('[name="mot_de_passe"]');
  const serveur = formulaire.querySelector('[name="serveur"]');
  const port = formulaire.querySelector('[name="port"]');
  const securite = formulaire.querySelector('[name="securite"]');
  const actualiser = () => {
    const oauth = type.value !== '1';
    mot.disabled = oauth;
    serveur.readOnly = oauth;
    port.readOnly = oauth;
    securite.disabled = oauth;
    if (oauth) {
      serveur.value = type.value === '2' ? 'imap.gmail.com' : 'outlook.office365.com';
      port.value = '993';
      securite.value = '2';
    }
  };
  type.addEventListener('change', actualiser);
  actualiser();
}
