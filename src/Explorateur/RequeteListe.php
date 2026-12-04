<?php

declare(strict_types=1);

namespace Ged\Explorateur;

/**
 * Une demande de liste validée par le serveur. Toute valeur douteuse est neutralisée ici : la taille de
 * page est bornée, la page aussi, le tri appartient à une liste blanche et les filtres sont des chaînes
 * bornées. Aucune valeur de cet objet n'entre dans le SQL hors paramètre lié.
 *
 * Depuis le lot « une seule bibliothèque », la demande porte aussi la VUE ENREGISTRÉE (`vue`) et les
 * filtres de la bibliothèque historique (période `de`/`a`, étiquettes multiples, champ personnalisé) :
 * Documents est la seule bibliothèque et doit rendre les mêmes documents qu'une vue enregistrée.
 */
final readonly class RequeteListe
{
    public const TAILLE_MAX = 200;
    public const TAILLE_DEFAUT = 50;

    private const TRIS = [
        'date_desc', 'date_asc', 'titre_asc', 'titre_desc', 'taille_asc', 'taille_desc',
        'emetteur_asc', 'emetteur_desc', 'type_asc', 'type_desc', 'statut_asc', 'statut_desc',
        'id_desc', 'pertinence',
    ];

    /**
     * @param list<string> $etiquettes
     * @param array{cle:string, op:string, valeur:mixed}|null $champ
     */
    public function __construct(
        public string $dossier,
        public string $q,
        public ?string $type,
        public ?string $emetteur,
        public ?int $annee,
        public ?string $statut,
        public ?string $etiquette,
        public string $tri,
        public int $page,
        public int $taille,
        public bool $facettes = true,
        public bool $direct = false,
        public ?int $vue = null,
        public ?string $de = null,
        public ?string $a = null,
        public array $etiquettes = [],
        public ?array $champ = null,
        public bool $triExplicite = false,
    ) {
    }

    /** @param array<string, mixed> $parametres query string de `/explorateur/liste` */
    public static function depuis(array $parametres): self
    {
        $q = trim((string) ($parametres['q'] ?? ''));
        $triDemande = trim((string) ($parametres['tri'] ?? ''));
        if ($triDemande === '') {
            $triDemande = $q === '' ? 'date_desc' : 'pertinence';
        }
        if (!in_array($triDemande, self::TRIS, true)) {
            throw new ErreurExplorateur(400, 'paramètre « tri »', 'tri inconnu');
        }
        // `limite` est l'alias de la taille de page (vocabulaire de la bibliothèque) ; `taille` reste
        // accepté pour les appelants existants. Le plafond serveur s'applique aux deux.
        $taille = (int) ($parametres['limite'] ?? $parametres['taille'] ?? self::TAILLE_DEFAUT);
        $page = (int) ($parametres['page'] ?? 1);
        $annee = trim((string) ($parametres['annee'] ?? ''));

        return new self(
            Chemin::normaliser($parametres['dossier'] ?? ''),
            mb_substr($q, 0, 200),
            self::texte($parametres['type'] ?? null),
            self::texte($parametres['emetteur'] ?? null),
            preg_match('/^(19|20|21)[0-9]{2}$/', $annee) === 1 ? (int) $annee : null,
            self::texte($parametres['statut'] ?? null),
            self::texte($parametres['etiquette'] ?? null),
            $triDemande,
            max(1, min(1_000_000, $page)),
            max(1, min(self::TAILLE_MAX, $taille)),
            (string) ($parametres['facettes'] ?? '1') !== '0',
            (string) ($parametres['direct'] ?? '0') === '1',
            self::entier($parametres['vue'] ?? null),
            self::date($parametres['de'] ?? null, 'de'),
            self::date($parametres['a'] ?? null, 'a'),
            self::etiquettes($parametres),
            self::champ($parametres),
            trim((string) ($parametres['tri'] ?? '')) !== '',
        );
    }

    /**
     * La même demande, enrichie par les filtres d'une vue enregistrée. Les filtres explicitement
     * demandés gardent la priorité ; une vue ne remplace jamais une saisie de l'utilisateur.
     *
     * @param array<string, mixed> $vue vue relue de `Ged\Socle\Vues::lire()`
     */
    public function avecVue(array $vue): self
    {
        $filtres = is_array($vue['filtres'] ?? null) ? $vue['filtres'] : [];
        $reglages = is_array($vue['reglages'] ?? null) ? $vue['reglages'] : [];
        $recherche = is_array($vue['recherche'] ?? null) ? $vue['recherche'] : [];

        $etiquettes = $this->etiquettes;
        if ($etiquettes === [] && is_array($filtres['etiquettes'] ?? null)) {
            $etiquettes = array_values(array_filter(
                array_map('strval', $filtres['etiquettes']),
                static fn (string $e): bool => $e !== '',
            ));
        }
        $champ = $this->champ;
        if ($champ === null && is_array($filtres['champ'] ?? null)
            && isset($filtres['champ']['cle'], $filtres['champ']['op'])) {
            $champ = ['cle' => (string) $filtres['champ']['cle'], 'op' => (string) $filtres['champ']['op'],
                'valeur' => $filtres['champ']['valeur'] ?? ''];
        }
        $tri = $this->tri;
        if (!$this->triExplicite && isset($reglages['tri']) && is_string($reglages['tri']) && $reglages['tri'] !== '') {
            $tri = self::triDepuisVue($reglages['tri'], (bool) ($reglages['tri_inverse'] ?? false));
        }
        $q = $this->q;
        if ($q === '' && isset($recherche['q']) && trim((string) $recherche['q']) !== '') {
            $q = mb_substr(trim((string) $recherche['q']), 0, 200);
        }

        return new self(
            $this->dossier,
            $q,
            $this->type ?? (isset($filtres['type']) && is_string($filtres['type']) ? $filtres['type'] : null),
            $this->emetteur ?? (isset($filtres['emetteur']) && is_string($filtres['emetteur']) ? $filtres['emetteur'] : null),
            $this->annee,
            $this->statut,
            $this->etiquette,
            $tri,
            $this->page,
            $this->taille,
            $this->facettes,
            $this->direct,
            (int) ($vue['id'] ?? 0) > 0 ? (int) $vue['id'] : $this->vue,
            $this->de ?? (isset($filtres['de']) && is_string($filtres['de']) ? $filtres['de'] : null),
            $this->a ?? (isset($filtres['a']) && is_string($filtres['a']) ? $filtres['a'] : null),
            $etiquettes,
            $champ,
            $this->triExplicite,
        );
    }

    /** Traduit un tri de vue (modèle Paperless) dans le vocabulaire de la liste Documents. */
    private static function triDepuisVue(string $tri, bool $inverse): string
    {
        $traduit = match ($tri) {
            'created' => 'date_asc',
            'title' => 'titre_asc',
            'correspondent' => 'emetteur_asc',
            'document_type' => 'type_asc',
            'page_count' => 'taille_desc',
            'asn', 'storage_path' => 'id_desc',
            default => 'date_desc',
        };
        if (!$inverse) {
            return $traduit;
        }

        return match ($traduit) {
            'date_desc' => 'date_asc',
            'date_asc' => 'date_desc',
            'titre_asc' => 'titre_desc',
            'taille_desc' => 'taille_asc',
            'emetteur_asc' => 'emetteur_desc',
            'type_asc' => 'type_desc',
            // `id_desc` (ASN / emplacement) n'a pas de sens inverse utile : il reste stable.
            default => $traduit,
        };
    }

    /**
     * Étiquettes demandées. `etiquette` (singulier historique) et `etiquettes[]` (bibliothèque) sont
     * acceptés ; une valeur vide est ignorée, les doublons sont retirés.
     *
     * @param array<string, mixed> $parametres
     * @return list<string>
     */
    private static function etiquettes(array $parametres): array
    {
        $brutes = $parametres['etiquettes'] ?? $parametres['etiquette'] ?? [];
        if (!is_array($brutes)) {
            $brutes = [$brutes];
        }
        $etiquettes = [];
        foreach ($brutes as $etiquette) {
            $etiquette = trim((string) $etiquette);
            if ($etiquette !== '' && !in_array($etiquette, $etiquettes, true)) {
                $etiquettes[] = mb_substr($etiquette, 0, 190);
            }
        }

        return $etiquettes;
    }

    /**
     * Filtre de champ personnalisé (`champ_cle`, `champ_op`, `champ_valeur`), même forme que le filtre
     * compilé d'une vue. Une clé impossible rend `null` : le filtre est ignoré, jamais une clause
     * fabriquée à partir d'une entrée libre.
     *
     * @param array<string, mixed> $parametres
     * @return array{cle:string, op:string, valeur:mixed}|null
     */
    private static function champ(array $parametres): ?array
    {
        $cle = trim((string) ($parametres['champ_cle'] ?? ''));
        $op = trim((string) ($parametres['champ_op'] ?? ''));
        $valeur = $parametres['champ_valeur'] ?? '';
        if ($cle === '' || preg_match('/^[A-Za-z0-9_-]+$/', $cle) !== 1) {
            return null;
        }

        return ['cle' => $cle, 'op' => $op === '' ? 'contient' : mb_substr($op, 0, 32),
            'valeur' => is_scalar($valeur) ? mb_substr(trim((string) $valeur), 0, 190) : ''];
    }

    private static function entier(mixed $valeur): ?int
    {
        $valeur = trim((string) $valeur);

        return ctype_digit($valeur) && (int) $valeur > 0 ? (int) $valeur : null;
    }

    private static function date(mixed $valeur, string $borne): ?string
    {
        $valeur = trim((string) $valeur);
        if ($valeur === '') {
            return null;
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $valeur) !== 1) {
            throw new ErreurExplorateur(400, 'filtre période',
                "la date « $valeur » (borne $borne) n’est pas au format AAAA-MM-JJ");
        }

        return $valeur;
    }

    private static function texte(mixed $valeur): ?string
    {
        $valeur = trim((string) $valeur);

        return $valeur === '' ? null : mb_substr($valeur, 0, 190);
    }
}
