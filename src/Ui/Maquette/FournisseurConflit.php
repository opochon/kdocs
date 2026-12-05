<?php

declare(strict_types=1);

namespace Ged\Ui\Maquette;

use DateTimeImmutable;
use DateTimeZone;
use Ged\Config;
use Ged\Fiche\Extraction;
use Ged\Socle\DepotFichiers;
use Ged\Ui\Ecrans;
use Psr\Http\Message\ServerRequestInterface as Requete;
use Throwable;

/**
 * Fournisseur de l'écran CONFLIT : rend EXACTEMENT les clés de `renderVals()`
 * de la maquette (`templates/maquette/donnees/Conflit.js`), calculées depuis le
 * conflit réel de versions (`Ged\Fiche\Extraction`, lecture du dossier) et de la
 * fiche du document (`Ged\Socle\DepotFichiers`).
 *
 * Les textes figés de la maquette (auteurs, heures, articles modifiés, issues)
 * deviennent des valeurs : chaque changement vient de `Docx::changements`, les
 * quatre issues portent leur route réelle, et le CSRF est celui de la session.
 */
final class FournisseurConflit implements Fournisseur
{
    /** @var list<string> Couleurs d'avatar de la maquette. */
    private const COULEURS = ['#8764b8', '#038387', '#0f6cbd', '#ca5010', '#c4314b'];

    public function __construct(private readonly ?string $racine = null)
    {
    }

    /** @return array<string, mixed> */
    public function valeurs(Requete $requete): array
    {
        $racine = $this->racine ?? dirname(__DIR__, 3);
        $config = new Config($racine);
        [$id, $jeton] = self::cible($requete);
        $parametres = $requete->getQueryParams();
        $demandeEnvoyee = (string) ($parametres['demande'] ?? '') === '1';

        $conflit = null;
        if ($id > 0 && $jeton !== '') {
            try {
                $conflit = (new Extraction($config))->conflit($id, $jeton);
            } catch (Throwable $e) {
                error_log(sprintf('[GEDv2 maquette Conflit] conflit %s du document %d illisible : %s', $jeton, $id, $e->getMessage()));
            }
        }

        $fiche = null;
        try {
            $fiche = (new DepotFichiers($config))->fiche($id);
        } catch (Throwable) {
            // Le fil d'Ariane est un confort : son absence ne rend pas l'écran muet.
        }
        $chemin = (string) ($fiche['chemin_relatif'] ?? '');
        $titre = (string) (($conflit['titre'] ?? '') !== '' ? $conflit['titre'] : ($fiche['titre'] ?? ''));
        [$fil, $baseVersion] = self::fil($chemin, $titre);

        if (!is_array($conflit)) {
            return self::valeursVides($id, $jeton, $fil, $titre, Ecrans::jetonCsrf($requete));
        }

        $autre = is_array($conflit['autre'] ?? null) ? $conflit['autre'] : [];
        $mien = is_array($conflit['mien'] ?? null) ? $conflit['mien'] : [];
        $base = is_array($conflit['base'] ?? null) ? $conflit['base'] : [];
        $autreVersion = (int) ($autre['n'] ?? 0);
        $baseVersion = (int) ($base['n'] ?? $baseVersion);
        $auteurAutre = (string) ($autre['auteur'] ?? 'l’autre compte');
        $auteurMien = (string) ($mien['auteur'] ?? 'vous');
        $ouvert = (bool) ($conflit['ouvert'] ?? false);
        $decision = (string) ($conflit['decision'] ?? '');
        $etat = (string) ($conflit['etat'] ?? '');

        $extractionHeure = self::heure((string) ($conflit['extraction_depuis'] ?? ''));
        $autreHeure = self::heure((string) ($autre['quand'] ?? ''));
        $mienHeure = self::heure((string) ($mien['quand'] ?? ''));

        $changesAutre = self::changements(is_array($autre['changements'] ?? null) ? $autre['changements'] : []);
        $changesMien = self::changements(is_array($mien['changements'] ?? null) ? $mien['changements'] : []);

        $detail = 'Vous avez extrait le document à ' . ($extractionHeure !== '' ? $extractionHeure : '—')
            . '. ' . $auteurAutre . ' a déposé la v' . $autreVersion . ' à ' . ($autreHeure !== '' ? $autreHeure : '—')
            . '. Vous réintégrez à ' . ($mienHeure !== '' ? $mienHeure : '—')
            . ' : votre copie est conservée, rien n’est écrasé. Choisissez comment continuer.';

        $etatTexte = match (true) {
            $etat === 'en_attente' => 'Demande envoyée à ' . $auteurAutre . ' ; votre copie est conservée.',
            $decision === 'deposer' => 'Votre copie a été déposée en v' . (int) ($conflit['version_finale'] ?? 0)
                . ' ; la version de l’autre reste dans l’historique.',
            $decision === 'garder' => 'La version de l’autre reste courante ; votre copie est conservée dans l’historique.',
            default => 'Conflit tranché.',
        };
        $succes = (string) ($parametres['conflit'] ?? '');
        $succes = match ($succes) {
            'deposer' => 'Votre copie a été déposée en v' . (int) ($conflit['version_finale'] ?? 0) . '.',
            'garder' => 'La version de l’autre reste courante ; votre copie est conservée.',
            'demander' => 'Demande envoyée ; votre copie reste dans l’historique.',
            default => '',
        };

        return [
            'fil' => $fil,
            'bandeau' => [
                'titre' => $auteurAutre . ' a enregistré une version pendant que vous travailliez',
                'detail' => $detail,
            ],
            'autre' => [
                'auteur' => $auteurAutre,
                'initiales' => Contexte::initiales($auteurAutre),
                'couleur' => self::COULEURS[0],
                'version' => $autreVersion,
                'quand' => self::quand((string) ($autre['quand'] ?? '')),
                'commentaire' => (string) ($autre['commentaire'] ?? ''),
                'changements' => $changesAutre,
                'texte' => (string) ($autre['texte'] ?? ''),
                'texte_seul' => $changesAutre === [] && (string) ($autre['texte'] ?? '') !== '',
                'compte' => self::compte($changesAutre, $baseVersion),
            ],
            'mien' => [
                'auteur' => $auteurMien,
                'initiales' => Contexte::initiales($auteurMien),
                'couleur' => self::COULEURS[1],
                'version' => 0,
                'quand' => self::quand((string) ($mien['quand'] ?? '')),
                'commentaire' => (string) ($mien['commentaire'] ?? ''),
                'changements' => $changesMien,
                'texte' => (string) ($mien['texte'] ?? ''),
                'texte_seul' => $changesMien === [] && (string) ($mien['texte'] ?? '') !== '',
                'compte' => self::compte($changesMien, $baseVersion),
            ],
            'base_version' => $baseVersion,
            'actions' => [
                'ouvert' => $ouvert,
                'csrf' => Ecrans::jetonCsrf($requete),
                'fusionner_url' => '/documents/' . $id . '/conflit/' . $jeton . '/comparaison',
                'poster_url' => '/documents/' . $id . '/conflit/' . $jeton,
                'deposer_libelle' => 'Déposer ma copie comme v' . max(1, $autreVersion + 1),
                'garder_libelle' => 'Garder la v' . $autreVersion . ' de ' . $auteurAutre . ', archiver ma copie',
                'demander_libelle' => 'Demander à ' . $auteurAutre,
            ],
            'etat' => [
                'visible' => !$ouvert || $demandeEnvoyee,
                'texte' => $etatTexte,
                'retour_url' => '/documents/' . $id,
            ],
            'note' => 'Quel que soit le choix, les trois textes (v' . $baseVersion . ', v' . $autreVersion
                . ' de ' . $auteurAutre . ', votre copie) restent dans l’historique des versions.',
            'telechargements' => [
                'mine_url' => '/documents/' . $id . '/conflit/' . $jeton . '/copie?cote=mine',
                'autre_url' => $autre !== [] ? '/documents/' . $id . '/conflit/' . $jeton . '/copie?cote=autre' : '',
                'base_url' => $base !== [] ? '/documents/' . $id . '/conflit/' . $jeton . '/copie?cote=base' : '',
            ],
            'demande_envoyee' => $demandeEnvoyee,
            'succes' => $succes,
        ];
    }

    /**
     * L'écran est identifié par le chemin de la route (`/documents/{id}/conflit/{jeton}`)
     * ou par l'attribut posé par le module avant la bascule. Le jeton peut être absent
     * de l'URL quand la route a choisi le dernier conflit : l'attribut fait foi.
     *
     * @return array{0:int, 1:string}
     */
    private static function cible(Requete $requete): array
    {
        $attribut = $requete->getAttribute('ged.conflit');
        if (is_array($attribut)) {
            return [(int) ($attribut['document'] ?? 0), (string) ($attribut['jeton'] ?? '')];
        }
        if (preg_match('#^/documents/([0-9]+)/conflit/([a-f0-9]+)#', $requete->getUri()->getPath(), $trouve) === 1) {
            return [(int) $trouve[1], (string) $trouve[2]];
        }

        return [0, ''];
    }

    /**
     * Fil d'Ariane réel : dossiers du chemin relatif, puis titre du document.
     *
     * @return array{0:list<array{label:string, href:string, lien:bool, actif:bool}>, 1:int}
     */
    private static function fil(string $chemin, string $titre): array
    {
        $morceaux = array_values(array_filter(explode('/', str_replace('\\', '/', $chemin)), static fn (string $p): bool => $p !== ''));
        if ($morceaux !== []) {
            array_pop($morceaux);   // le fichier n'est pas un dossier
        }
        $fil = [];
        $prefixe = '';
        foreach ($morceaux as $morceau) {
            $prefixe = $prefixe === '' ? $morceau : $prefixe . '/' . $morceau;
            $fil[] = ['label' => $morceau, 'href' => '/documents?dossier=' . rawurlencode($prefixe), 'lien' => true, 'actif' => false];
        }
        $fil[] = ['label' => $titre !== '' ? $titre : 'Document', 'href' => '#', 'lien' => false, 'actif' => true];

        return [$fil, 0];
    }

    /**
     * @param list<array<string, mixed>> $changements
     * @return list<array{titre:string, mots:list<array{texte:string, del:bool, ins:bool, egal:bool}>}>
     */
    private static function changements(array $changements): array
    {
        $lignes = [];
        foreach ($changements as $changement) {
            $mots = [];
            foreach ((array) ($changement['mots'] ?? []) as $mot) {
                $op = (string) ($mot['op'] ?? '=');
                $mots[] = [
                    'texte' => (string) ($mot['texte'] ?? ''),
                    'del' => $op === 'del',
                    'ins' => $op === 'ins',
                    'egal' => $op !== 'del' && $op !== 'ins',
                ];
            }
            $lignes[] = ['titre' => (string) ($changement['titre'] ?? ''), 'mots' => $mots];
        }

        return $lignes;
    }

    /** @param list<array<string, mixed>> $changements */
    private static function compte(array $changements, int $base): string
    {
        $n = count($changements);

        return $n . ' changement' . ($n > 1 ? 's' : '') . ' par rapport à la v' . $base;
    }

    private static function heure(string $valeur): string
    {
        if ($valeur === '') {
            return '';
        }
        try {
            return (new DateTimeImmutable($valeur))->setTimezone(new DateTimeZone('Europe/Zurich'))->format('H:i');
        } catch (Throwable) {
            return substr($valeur, 11, 5);
        }
    }

    private static function quand(string $valeur): string
    {
        if ($valeur === '') {
            return '—';
        }
        try {
            $date = new DateTimeImmutable($valeur);
            $jour = $date->format('d.m.Y');
            $heure = $date->setTimezone(new DateTimeZone('Europe/Zurich'))->format('H:i');
            $aujourdhui = (new DateTimeImmutable('now', new DateTimeZone('Europe/Zurich')))->format('d.m.Y');

            return ($jour === $aujourdhui ? 'aujourd’hui ' : $jour . ' ') . $heure;
        } catch (Throwable) {
            return $valeur;
        }
    }

    /**
     * Écran rendable même quand le conflit a disparu : zéro valeur inventée.
     *
     * @param list<array{label:string, href:string, lien:bool, actif:bool}> $fil
     * @return array<string, mixed>
     */
    private static function valeursVides(int $id, string $jeton, array $fil, string $titre, string $csrf): array
    {
        $vide = [
            'auteur' => '—', 'initiales' => '?', 'couleur' => self::COULEURS[0], 'version' => 0,
            'quand' => '—', 'commentaire' => '', 'changements' => [], 'texte' => '',
            'texte_seul' => false, 'compte' => '0 changement',
        ];

        return [
            'fil' => $fil,
            'bandeau' => ['titre' => 'Conflit introuvable', 'detail' => 'Ce conflit n’existe plus dans le dossier.'],
            'autre' => $vide,
            'mien' => $vide,
            'base_version' => 0,
            'actions' => [
                'ouvert' => false, 'csrf' => $csrf,
                'fusionner_url' => '', 'poster_url' => '/documents/' . $id . '/conflit/' . $jeton,
                'deposer_libelle' => 'Déposer ma copie', 'garder_libelle' => 'Garder la version courante',
                'demander_libelle' => 'Demander à l’auteur',
            ],
            'etat' => ['visible' => true, 'texte' => 'Conflit introuvable.', 'retour_url' => '/documents/' . $id],
            'note' => 'Le dossier fait foi : aucun texte n’est inventé.',
            'telechargements' => ['mine_url' => '', 'autre_url' => '', 'base_url' => ''],
            'demande_envoyee' => false,
            'succes' => '',
        ];
    }
}
