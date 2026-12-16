<?php

declare(strict_types=1);

namespace Ged\Ui\Maquette;

use Ged\Ui\Ecrans;
use Ged\Ui\Journaux;
use Ged\Ui\Libelles;
use Psr\Http\Message\ServerRequestInterface as Requete;

/**
 * Fournisseur de l'écran JOURNAUX : rend EXACTEMENT les clés de `renderVals()`
 * de la maquette (`templates/maquette/donnees/Journaux.js`), calculées depuis
 * le journal d'audit réel (`Ged\Ui\Journaux`, lecture seule, ajout seul).
 *
 * Les textes figés de la maquette deviennent des valeurs : le compteur
 * « N événements », l'état de la chaîne d'intégrité, les onglets, les filtres,
 * la page et le VOLET DE DÉTAIL de la ligne sélectionnée (avant / après,
 * empreinte chaînée).
 */
final class FournisseurJournaux implements Fournisseur
{
    public function __construct(private readonly ?string $racine = null)
    {
    }

    /** @return array<string, mixed> */
    public function valeurs(Requete $requete): array
    {
        $parametres = $requete->getQueryParams();
        $donnees = Journaux::pourRequete($requete, $this->racine)->donnees($parametres);

        $lignes = [];
        $details = [];
        foreach ($donnees['entrees'] as $entree) {
            $entree['source'] = ucfirst((string) $entree['source']);
            $detail = $this->detail($entree);
            $details[] = $detail;
            $lignes[] = [
                // Distinguer deux événements intervenus dans la même minute.
                'd' => (string) preg_replace('/^(\d{2}\.\d{2})\.\d{4} /', '$1 ', (string) $entree['horodatage']),
                'p' => (string) ($entree['utilisateur'] !== '' ? $entree['utilisateur'] : '—'),
                'a' => Libelles::pour((string) $entree['action']),
                'o' => $this->objet($entree),
                'src' => (string) $entree['source'],
                'c' => $this->couleur((string) $entree['action']),
                'detailJson' => (string) json_encode($detail, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'style' => '',
            ];
        }

        $total = (int) $donnees['total_filtre'];
        $integrite = (string) ($parametres['integrite'] ?? '');
        $actions = [];
        foreach ($donnees['actions'] as $action) {
            $actions[] = ['valeur' => $action, 'libelle' => Libelles::pour($action), 'sel' => $action === $donnees['action']];
        }
        $utilisateurs = [];
        foreach ($donnees['utilisateurs'] as $utilisateur) {
            $utilisateurs[] = ['valeur' => $utilisateur, 'libelle' => $utilisateur, 'sel' => $utilisateur === $donnees['utilisateur']];
        }
        $periodes = [];
        foreach ($donnees['periodes'] as $valeur => $libelle) {
            $periodes[] = ['valeur' => (string) $valeur, 'libelle' => (string) $libelle, 'sel' => (string) $valeur === $donnees['periode']];
        }
        $onglets = [];
        foreach ($donnees['onglets'] as $onglet) {
            $actif = $onglet['id'] === $donnees['onglet'];
            $onglets[] = [
                'id' => (string) $onglet['id'],
                'libelle' => (string) $onglet['libelle'],
                'url' => (string) $onglet['url'],
                'style' => $actif ? 'kg-actif' : '',
            ];
        }

        return [
            'lignes' => $lignes,
            'detail' => $details[0] ?? self::detailVide(),
            'onglets' => $onglets,
            'actions' => $actions,
            'utilisateurs' => $utilisateurs,
            'periodes' => $periodes,
            'par_page' => (int) $donnees['lignes'],
            'onglet' => (string) $donnees['onglet'],
            'q' => (string) $donnees['q'],
            'resume' => self::resume($total, $integrite === 'ok'),
            'verifiees' => (int) ($parametres['verifiees'] ?? 0),
            'integrite_ok' => $integrite === 'ok',
            'integrite_ecarts' => $integrite === 'ecarts',
            'erreur' => (string) $donnees['erreur'],
            'vide' => $lignes === [],
            'csrf' => Ecrans::jetonCsrf($requete),
            'export_url' => '/journaux/export.csv' . ($donnees['query_base'] !== '' ? '?' . $donnees['query_base'] : ''),
        ];
    }

    private static function resume(int $total, bool $integriteVerifiee): string
    {
        return number_format($total, 0, ',', ' ') . ' événement' . ($total > 1 ? 's' : '')
            . ' · chaîne d’intégrité ' . ($integriteVerifiee ? 'vérifiée ✓' : 'vérifiable');
    }

    /** @param array<string, mixed> $entree */
    private function objet(array $entree): string
    {
        $contexte = is_array($entree['contexte'] ?? null) ? $entree['contexte'] : [];
        foreach (['objet', 'chemin', 'cible', 'titre'] as $cle) {
            $valeur = $contexte[$cle] ?? null;
            if (is_scalar($valeur) && trim((string) $valeur) !== '') {
                // « document:143 » ne dit rien à une personne : on nomme la pièce (titre, sinon nom du fichier).
                if (preg_match('~^document:\d+$~', (string) $valeur) === 1) {
                    $nom = trim((string) ($contexte['titre'] ?? ''));
                    foreach (['nouveau_chemin', 'chemin'] as $chemin) {
                        if ($nom === '' && is_string($contexte[$chemin] ?? null) && $contexte[$chemin] !== '') {
                            $nom = (string) pathinfo((string) $contexte[$chemin], PATHINFO_FILENAME);
                        }
                    }
                    return $nom !== '' ? $nom : 'Document n° ' . substr((string) $valeur, strlen('document:'));
                }
                return (string) preg_replace(['~^route:/journaux$~', '~^route:/administration/comptes$~', '~^compte:~'], ['Journaux', 'Comptes', 'Compte · '], (string) $valeur);
            }
        }

        return '—';
    }

    /** @param array<string, mixed> $entree
     *  @return array<string, mixed>
     */
    private function detail(array $entree): array
    {
        $contexte = is_array($entree['contexte'] ?? null) ? $entree['contexte'] : [];
        $objet = $this->objet($entree);
        $champs = [
            ['libelle' => 'Horodatage', 'valeur' => (string) $entree['horodatage'], 'mono' => true],
            ['libelle' => 'Événement', 'valeur' => Libelles::pour((string) $entree['action'])],
            ['libelle' => 'Auteur', 'valeur' => (string) ($entree['utilisateur'] !== '' ? $entree['utilisateur'] : '—')],
            ['libelle' => 'Objet', 'valeur' => $objet],
            ['libelle' => 'Source', 'valeur' => (string) $entree['source']],
        ];
        $avant = trim((string) ($entree['avant'] ?? ''));
        $apres = trim((string) ($entree['apres'] ?? ''));
        $empreinte = (string) ($entree['empreinte'] ?? '');
        $precedent = (string) ($entree['precedent'] ?? '');
        $document = (int) ($entree['document'] ?? 0);
        if ($empreinte !== '') {
            $champs[] = ['libelle' => 'Empreinte', 'valeur' => substr($empreinte, 0, 12) . '…', 'mono' => true];
            $champs[] = ['libelle' => 'Précédent', 'valeur' => $precedent !== '' ? substr($precedent, 0, 12) . '…' : '—', 'mono' => true];
        }

        return [
            'titre' => Libelles::pour((string) $entree['action']),
            'sous_titre' => (string) $entree['horodatage'] . ' · '
                . ($entree['utilisateur'] !== '' ? (string) $entree['utilisateur'] : '—')
                . ' · ' . (string) $entree['source'],
            'objet' => $objet,
            'champs' => $champs,
            'avant_apres' => ($avant !== '' || $apres !== '')
                ? [['champ' => 'Valeur', 'avant' => $avant !== '' ? $avant : '—', 'apres' => $apres !== '' ? $apres : '—']]
                : [],
            'a_avant_apres' => $avant !== '' || $apres !== '',
            'empreinte' => $empreinte !== '' ? substr($empreinte, 0, 12) . '…' : '—',
            'precedent' => $precedent !== '' ? substr($precedent, 0, 12) . '…' : '—',
            'lien' => $document > 0 ? '/documents/' . $document : '',
            // Référence stable de la pièce, conservée dans les données sans être affichée seule.
            'reference' => $document > 0 ? 'document:' . $document : '',
            'vide' => false,
        ];
    }

    /** @return array<string, mixed> */
    private static function detailVide(): array
    {
        return [
            'titre' => 'Aucun événement sélectionné',
            'sous_titre' => '',
            'objet' => '',
            'champs' => [],
            'avant_apres' => [],
            'a_avant_apres' => false,
            'empreinte' => '—',
            'precedent' => '—',
            'lien' => '',
            'vide' => true,
        ];
    }

    private function couleur(string $action): string
    {
        $action = mb_strtolower($action, 'UTF-8');

        return match (true) {
            $action === 'refus', $action === 'echec_connexion' => '#c4314b',
            $action === 'connexion' => '#0e700e',
            $action === 'instantane_cree', $action === 'instantane cree' => '#038387',
            str_contains($action, 'depot') => '#0f6cbd',
            str_contains($action, 'classement') => '#038387',
            str_contains($action, 'metadonnees'), str_contains($action, 'modification') => '#8764b8',
            str_contains($action, 'partage'), str_contains($action, 'lien') => '#ca5010',
            str_contains($action, 'suppression'), str_contains($action, 'corbeille') => '#c4314b',
            str_contains($action, 'approbation'), str_contains($action, 'validation'),
            str_contains($action, 'workflow') => '#0e700e',
            default => '#8a8886',
        };
    }
}
