/**
 * Gestes du BILAN D'IMPORT de la maquette (lot v5-brancher-traiter).
 *
 * Le panneau porte déjà ses liens et ses formulaires réels (CSRF compris) :
 * « Vérifier les N » ouvre À traiter filtré sur l'import, chaque pièce à
 * vérifier mène à sa file, le doublon garde ses trois gestes (voir l'original,
 * importer quand même, ignorer). Ce fichier ne fait que rendre le menu des
 * imports récents utilisable au clavier et signaler les formulaires prêts.
 */

document.documentElement.dataset.gedJs = '1';

const bilan = document.querySelector('[data-testid="bilan-import"]');
if (bilan) {
  for (const lien of bilan.querySelectorAll('a[href]')) {
    lien.addEventListener('keydown', (evenement) => {
      if (evenement.key !== 'Enter' && evenement.key !== ' ') return;
      evenement.preventDefault();
      lien.click();
    });
  }
  for (const formulaire of bilan.querySelectorAll('form[action]')) {
    formulaire.dataset.gedPret = '1';
  }
}
