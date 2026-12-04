<?php

declare(strict_types=1);

namespace Ged\Explorateur;

/**
 * Une demande de liste validée par le serveur. Toute valeur douteuse est neutralisée ici : la taille de
 * page est bornée, la page aussi, le tri appartient à une liste blanche et les filtres sont des chaînes
 * bornées. Aucune valeur de ce objet n'entre dans le SQL hors paramètre lié.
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
        );
    }

    private static function texte(mixed $valeur): ?string
    {
        $valeur = trim((string) $valeur);

        return $valeur === '' ? null : mb_substr($valeur, 0, 190);
    }
}
