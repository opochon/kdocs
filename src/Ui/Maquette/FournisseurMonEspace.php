<?php

declare(strict_types=1);

namespace Ged\Ui\Maquette;

use DateTimeImmutable;
use DateTimeZone;
use Ged\Config;
use Ged\EspacePartage\EspacePerso;
use Ged\Socle\Vues;
use Psr\Http\Message\ServerRequestInterface as Requete;
use RuntimeException;

/** Contrat MonEspace, lu dans les registres existants et filtré par EspacePerso. */
final class FournisseurMonEspace implements Fournisseur
{
    public function __construct(private readonly ?string $racine = null)
    {
    }

    /** @return array<string, mixed> */
    public function valeurs(Requete $requete): array
    {
        $session = $requete->getAttribute('ged.session');
        $session = is_array($session) ? $session : [];
        $utilisateur = trim((string) ($session['utilisateur'] ?? ''));
        if ($utilisateur === '') {
            throw new RuntimeException('Mon espace : session utilisateur absente');
        }
        $compte = is_int($session['compte'] ?? null) ? $session['compte'] : null;
        $config = new Config($this->racine ?? dirname(__DIR__, 3));
        $espace = new EspacePerso($config);
        $vues = new Vues($config);

        return [
            'favoris' => array_map(static fn (array $f): array => [
                'nom' => $f['titre'], 'lieu' => 'Document', 'quand' => self::date($f['ajoute_le']),
                'ico' => 'M4 1.5h8l4 4v13H4z', 'fond' => '#fff', 'trait' => '#8a8886',
            ], $espace->favoris($utilisateur, $compte)),
            'vues' => array_map(static fn (array $v): array => [
                'nom' => (string) $v['nom'], 'regle' => self::regle((array) $v['filtres'], $vues->criteresRecherche($v)),
                'n' => '—', // Aucun décompte ACL fourni par Vues : ne pas compter le fonds global.
            ], $vues->lister()),
            'recents' => array_map(static fn (array $r): array => [
                'nom' => $r['titre'], 'quand' => self::date($r['quand']), 'coul' => '#0f6cbd',
            ], $espace->recents($utilisateur, $compte)),
        ];
    }

    /** @param array<string, mixed> $filtres
     *  @param array<string, mixed> $recherche
     */
    private static function regle(array $filtres, array $recherche): string
    {
        $parties = [];
        foreach (['type' => 'Type', 'emetteur' => 'Émetteur', 'de' => 'Depuis', 'a' => 'Jusqu’au'] as $cle => $libelle) {
            if (is_string($filtres[$cle] ?? null) && $filtres[$cle] !== '') {
                $parties[] = $libelle . ' = ' . (in_array($cle, ['de', 'a'], true) ? self::date($filtres[$cle]) : $filtres[$cle]);
            }
        }
        foreach ((array) ($filtres['etiquettes'] ?? []) as $etiquette) {
            $parties[] = 'Étiquette = ' . (string) $etiquette;
        }
        if (is_array($filtres['champ'] ?? null)) {
            $champ = $filtres['champ'];
            $parties[] = (string) $champ['cle'] . ' ' . (string) $champ['op'] . ' ' . (string) $champ['valeur'];
        }
        foreach (['q' => 'Recherche', 'montant_min' => 'Montant minimum', 'montant_max' => 'Montant maximum'] as $cle => $libelle) {
            if (is_scalar($recherche[$cle] ?? null) && (string) $recherche[$cle] !== '') {
                $parties[] = $libelle . ' = ' . (string) $recherche[$cle];
            }
        }
        return $parties === [] ? 'Tous les documents' : implode(' · ', $parties);
    }

    private static function date(string $date): string
    {
        return $date === '' ? '—' : (new DateTimeImmutable($date, new DateTimeZone('Europe/Zurich')))
            ->setTimezone(new DateTimeZone('Europe/Zurich'))->format(strlen($date) <= 10 ? 'd.m.Y' : 'd.m.Y H:i');
    }
}
