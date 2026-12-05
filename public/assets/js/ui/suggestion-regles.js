/**
 * Bloc « Suggéré » de l'écran À traiter (lot v5-suggestion-regles).
 *
 * - ouvre le dialogue « Retenir comme règle ? » dès qu'une valeur suggérée change (type, dossier,
 *   étiquette retirée ou ajoutée) ;
 * - garde le motif pré-rempli par le serveur (mot le plus discriminant) et met à jour le résultat ;
 * - retire une étiquette d'un clic et alimente `etiquettes_retirees` pour que la correction devienne
 *   une règle de retrait côté serveur.
 *
 * Aucune dépendance : le formulaire fonctionne aussi sans JavaScript (la case reste cochée et le
 * serveur compare la suggestion au `.meta.json`).
 */

const champType = document.querySelector('[data-testid="champ-type"]');
const champDossier = document.querySelector('[data-testid="champ-dossier"]');
const champEtiquettes = document.querySelector('[data-testid="champ-etiquettes"]');
const dialogue = document.querySelector('[data-testid="dialogue-regle"]');
const resultat = document.querySelector('[data-testid="regle-resultat"]');
const retirees = document.querySelector('[data-testid="etiquettes-retirees"]');

if (champType && dialogue && resultat) {
  const suggestionType = dialogue.dataset.suggestionType || champType.value;
  const suggestionDossier = dialogue.dataset.suggestionDossier || (champDossier ? champDossier.value : '');
  const suggestionEtiquettes = dialogue.dataset.suggestionEtiquettes || '';
  const initial = { type: suggestionType, dossier: suggestionDossier, etiquettes: suggestionEtiquettes };

  const normaliser = (valeur) => (valeur || '').split(',').map((e) => e.trim()).filter(Boolean).join(', ');

  const lireEtiquettes = () => normaliser(champEtiquettes ? champEtiquettes.value : '');

  const ouvrir = () => {
    dialogue.hidden = false;
    rafraichir();
  };

  const rafraichir = () => {
    const morceaux = [];
    if (champType.value !== initial.type && champType.value !== '') {
      morceaux.push('catégorie → ' + champType.value);
    }
    // Le champ dossier vide n'est PAS une correction : « vide = rangement proposé », le serveur
    // recalcule alors type · émetteur · date. Seule une valeur réellement saisie et différente de
    // la suggestion entre dans le résultat (même règle que ATraiter::valider).
    const dossierSaisi = champDossier ? normaliser(champDossier.value) : '';
    if (champDossier && dossierSaisi !== '' && dossierSaisi !== normaliser(initial.dossier)) {
      morceaux.push('dossier → ' + dossierSaisi);
    }
    const etiquettes = lireEtiquettes();
    if (etiquettes !== normaliser(initial.etiquettes)) {
      morceaux.push('étiquettes → ' + (etiquettes || '—'));
    }
    resultat.textContent = morceaux.length > 0 ? morceaux.join(' ; ') : 'la valeur corrigée';
    if (morceaux.length > 0 && dialogue.hidden) {
      dialogue.hidden = false;
    }
  };

  champType.addEventListener('change', rafraichir);
  if (champDossier) {
    champDossier.addEventListener('input', rafraichir);
    champDossier.addEventListener('change', rafraichir);
  }
  if (champEtiquettes) {
    champEtiquettes.addEventListener('input', rafraichir);
    champEtiquettes.addEventListener('change', rafraichir);
    // Entrée dans le champ d'étiquettes ajoute l'étiquette au lieu de valider la pièce.
    champEtiquettes.addEventListener('keydown', (evenement) => {
      if (evenement.key !== 'Enter') {
        return;
      }
      evenement.preventDefault();
      champEtiquettes.value = lireEtiquettes();
      rafraichir();
    });
  }

  document.querySelectorAll('[data-retirer-etiquette]').forEach((bouton) => {
    bouton.addEventListener('click', (evenement) => {
      evenement.preventDefault();
      const etiquette = (bouton.dataset.retirerEtiquette || '').trim();
      if (!etiquette) {
        return;
      }
      const restantes = lireEtiquettes().split(',').map((e) => e.trim())
        .filter((e) => e && e.toLowerCase() !== etiquette.toLowerCase());
      if (champEtiquettes) {
        champEtiquettes.value = restantes.join(', ');
      }
      if (retirees) {
        const liste = retirees.value.split(',').map((e) => e.trim()).filter(Boolean);
        if (!liste.some((e) => e.toLowerCase() === etiquette.toLowerCase())) {
          liste.push(etiquette);
        }
        retirees.value = liste.join(', ');
      }
      const puce = bouton.closest('[data-testid^="etiquette-"], .chip');
      if (puce) {
        puce.remove();
      }
      ouvrir();
    });
  });

  if (dialogue.dataset.motifSuggere) {
    const champMotif = document.querySelector('[data-testid="regle-motif"]');
    if (champMotif && !champMotif.value) {
      champMotif.value = dialogue.dataset.motifSuggere;
    }
  }
}
