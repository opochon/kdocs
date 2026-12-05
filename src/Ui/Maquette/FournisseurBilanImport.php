<?php

declare(strict_types=1);

namespace Ged\Ui\Maquette;

use Ged\Ui\EcranImports;
use Ged\Ui\Ecrans;
use Psr\Http\Message\ServerRequestInterface as Requete;
use Throwable;

/**
 * Fournisseur de l'écran BILAN D'IMPORT : rend EXACTEMENT les clés de
 * `renderVals()` de la maquette (`templates/maquette/donnees/BilanImport.js`),
 * calculées depuis le bilan réel (`Ged\Ingestion\Imports` lu par
 * `Ged\Ui\EcranImports`) : compteurs, pièces à vérifier avec leur cause,
 * doublon et ses trois gestes, pièces classées avec leur dossier.
 *
 * Le panneau garde la composition de la maquette ; les liens et les gestes
 * portent les routes réelles (`/a-traiter?import=…`, `/documents/<id>`,
 * `POST /imports/<id>/doublon`).
 */
final class FournisseurBilanImport implements Fournisseur
{
    public function __construct(private readonly ?string $racine = null)
    {
    }

    /** @return array<string, mixed> */
    public function valeurs(Requete $requete): array
    {
        $parametres = $requete->getQueryParams();
        $session = $requete->getAttribute('ged.session');
        $auteur = is_array($session) ? (string) ($session['utilisateur'] ?? '') : '';
        $csrf = Ecrans::jetonCsrf($requete);
        $selection = max(0, (int) ($parametres['import'] ?? 0));

        $donnees = EcranImports::depuisRacine($this->racine)->donnees(
            $selection,
            $csrf,
            isset($parametres['erreur']) ? (string) $parametres['erreur'] : '',
            isset($parametres['message']) ? (string) $parametres['message'] : '',
            $auteur,
        );
        $bilan = is_array($donnees['bilan'] ?? null) ? $donnees['bilan'] : null;

        $kpi = [
            ['n' => '0', 'l' => 'reçus', 'c' => '#242424', 'bg' => '#f5f5f5', 'testid' => ''],
            ['n' => '0', 'l' => 'classés', 'c' => '#0e700e', 'bg' => '#f1faf1', 'testid' => ''],
            ['n' => '0', 'l' => 'à vérifier', 'c' => '#bc4b09', 'bg' => '#fff9f5', 'testid' => ''],
            ['n' => '0', 'l' => 'doublon', 'c' => '#835b00', 'bg' => '#fffbea', 'testid' => 'bilan-doublons'],
        ];
        $verif = [];
        $ok = [];
        $doublon = null;
        $annee = self::annee((string) ($bilan['contexte'] ?? ''), (string) ($bilan['recu_le'] ?? ''));
        $importId = $bilan === null ? 0 : (int) ($bilan['id'] ?? 0);

        if ($bilan !== null) {
            $kpi[0]['n'] = (string) (int) ($bilan['recus'] ?? 0);
            $kpi[1]['n'] = (string) (int) ($bilan['classes'] ?? 0);
            $kpi[2]['n'] = (string) (int) ($bilan['a_verifier'] ?? 0);
            $kpi[3]['n'] = (string) (int) ($bilan['doublons'] ?? 0);
            $kpi[3]['l'] = (int) ($bilan['doublons'] ?? 0) > 1 ? 'doublons' : 'doublon';

            foreach ((array) ($bilan['lignes'] ?? []) as $ligne) {
                if (!is_array($ligne)) {
                    continue;
                }
                $genre = (string) ($ligne['genre'] ?? '');
                $index = (int) ($ligne['index'] ?? 0);
                $docId = (int) ($ligne['document']['id'] ?? 0);
                if ($genre === 'a_verifier') {
                    $url = '/a-traiter?import=' . $importId;
                    if ($docId > 0) {
                        $url .= '&doc=' . $docId;
                    }
                    $verif[] = [
                        'f' => (string) ($ligne['nom'] ?? 'fichier'),
                        'p' => (string) ($ligne['detail'] ?? 'à vérifier'),
                        'index' => $index,
                        'url' => $url,
                    ];
                } elseif ($genre === 'classe') {
                    $ok[] = [
                        'f' => (string) ($ligne['nom'] ?? 'fichier'),
                        'o' => (string) ($ligne['dossier_lisible'] ?? '—'),
                        'index' => $index,
                        'url' => $docId > 0 ? '/documents/' . $docId : '/a-traiter?import=' . $importId,
                    ];
                } elseif ($genre === 'doublon' && $doublon === null) {
                    $doublon = [
                        'index' => $index,
                        'nom' => (string) ($ligne['nom'] ?? 'fichier'),
                        'original_titre' => $docId > 0
                            ? (string) (($ligne['document']['titre'] ?? '') !== '' ? $ligne['document']['titre'] : 'la pièce déjà classée')
                            : 'une pièce déjà connue',
                        'original_url' => $docId > 0 ? '/documents/' . $docId : '/imports?import=' . $importId,
                        'date' => self::dateCourte((string) ($bilan['recu_le'] ?? '')),
                        'tenu' => (bool) ($ligne['tenu'] ?? false),
                        'action_url' => '/imports/' . $importId . '/doublon',
                    ];
                }
            }
        }

        $recents = [];
        foreach ((array) ($donnees['recents'] ?? []) as $recent) {
            if (!is_array($recent)) {
                continue;
            }
            $id = (int) ($recent['id'] ?? 0);
            $recents[] = [
                'id' => $id,
                'libelle' => trim((string) ($recent['recu_le'] ?? '') . ' · ' . (string) ($recent['contexte'] ?? 'Dépôt')
                    . ' · ' . (int) ($recent['recus'] ?? 0) . ' reçus'),
                'url' => '/imports?import=' . $id,
                'sel' => $id === $importId,
            ];
        }

        $contexte = (string) ($bilan['contexte'] ?? '');
        $resume = $bilan === null
            ? 'Aucun import à afficher · déposez des documents pour ouvrir un bilan.'
            : 'Glissé dans « ' . ($contexte !== '' ? $contexte : $annee) . ' » · '
                . (string) ($bilan['recu_le'] ?? '') . ' · ' . (int) ($bilan['recus'] ?? 0)
                . ' fichier' . ((int) ($bilan['recus'] ?? 0) > 1 ? 's' : '');

        return [
            'fond' => self::fond($bilan, $annee),
            'kpi' => $kpi,
            'verif' => $verif,
            'ok' => $ok,
            'annee' => $annee,
            'resume' => $resume,
            'import_id' => $importId,
            'csrf' => $csrf,
            'verif_nombre' => count($verif),
            'ok_nombre' => count($ok),
            'doublon_nombre' => $doublon === null ? 0 : 1,
            'verifier_url' => $importId > 0 ? '/a-traiter?import=' . $importId : '/a-traiter',
            'fermer_url' => '/imports',
            'bilan_url' => $importId > 0 ? '/imports?import=' . $importId : '/imports',
            'doublon' => $doublon,
            'message' => (string) ($donnees['message'] ?? ''),
            'erreur' => (string) ($donnees['erreur'] ?? ''),
            'recents' => $recents,
        ];
    }

    /**
     * Dossiers visibles derrière le panneau : premiers segments réels des dossiers du bilan.
     *
     * @param array<string, mixed>|null $bilan
     * @return list<string>
     */
    private static function fond(?array $bilan, string $annee): array
    {
        $fond = [];
        foreach ((array) ($bilan['lignes'] ?? []) as $ligne) {
            if (!is_array($ligne)) {
                continue;
            }
            $dossier = trim(str_replace('\\', '/', (string) ($ligne['dossier'] ?? '')), '/');
            if ($dossier === '') {
                continue;
            }
            $premier = explode('/', $dossier)[0];
            if ($premier !== '' && !in_array($premier, $fond, true)) {
                $fond[] = $premier;
            }
        }

        return $fond !== [] ? $fond : [$annee];
    }

    private static function annee(string $contexte, string $recuLe): string
    {
        if (preg_match('#\b(20\d{2})\b#', $contexte, $m) === 1) {
            return $m[1];
        }
        if (preg_match('#\b(20\d{2})\b#', $recuLe, $m) === 1) {
            return $m[1];
        }

        return date('Y');
    }

    private static function dateCourte(string $lisible): string
    {
        if (preg_match('#(\d{2})\.(\d{2})\.(20\d{2})#', $lisible, $m) === 1) {
            return $m[1] . '.' . $m[2] . '.';
        }
        try {
            return (new \DateTimeImmutable($lisible))->format('d.m.');
        } catch (Throwable) {
            return '—';
        }
    }
}
