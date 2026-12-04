<?php

declare(strict_types=1);

namespace Ged\Tests\Explorateur;

use Ged\Explorateur\Arbre;
use Ged\Explorateur\Dossiers;
use PHPUnit\Framework\TestCase;

/**
 * Oracle de l'arbre COMPLET (lot v4-documents-fluent) : une seule réponse contient tous les dossiers,
 * leur compte et leur date ; le cache est invalidé dès que l'index change ; 1 000 dossiers tiennent
 * dans le budget de 50 ms mesuré par l'écran.
 */
final class ArbreCompletTest extends TestCase
{
    use SupportExplorateur;

    protected function setUp(): void
    {
        $this->setUpExplorateur();
    }

    protected function tearDown(): void
    {
        Arbre::viderCache($this->config());
        $this->tearDownExplorateur();
    }

    public function testUneSeuleReponseContientToutLArbreAvecLesComptes(): void
    {
        $this->semerCorpusDeBase();
        $prefixe = $this->prefixe();

        $arbre = $this->getJson('/explorateur/arbre-complet');
        self::assertSame('', $arbre['dossier']);
        self::assertArrayHasKey('arbre', $arbre);
        self::assertArrayHasKey('enfants', $arbre, 'alias de compatibilité');
        self::assertGreaterThanOrEqual(1, $arbre['total']);

        $noeud = $this->chercher($arbre['arbre'], $prefixe);
        self::assertNotNull($noeud, 'la racine du test est dans l’arbre complet');
        self::assertSame(5, $noeud['compte'], 'le compte couvre tout le sous-arbre');
        self::assertSame('2026-06-15', $noeud['date']);

        // Les enfants sont DÉJÀ là : aucun « Chargement… », aucune requête de dépliage.
        $annee = $this->chercher($noeud['enfants'], '2026');
        self::assertNotNull($annee);
        $facture = $this->chercher($annee['enfants'], 'Facture');
        self::assertNotNull($facture);
        self::assertSame(3, $facture['compte']);
        self::assertNotNull($this->chercher($facture['enfants'], 'Atelier A'));
    }

    public function testLeCacheEstInvalideParUnChangementDIndex(): void
    {
        $corpus = $this->semerCorpusDeBase();

        $premier = $this->getJson('/explorateur/arbre-complet');
        self::assertFalse($premier['cache'], 'la première lecture construit l’arbre');
        $deuxieme = $this->getJson('/explorateur/arbre-complet');
        self::assertTrue($deuxieme['cache'], 'la seconde lecture vient du cache');

        // Un dépôt (ou la veille) change `maj_le` : la signature du cache change, l'arbre est reconstruit.
        $this->deposer('Facture F-003', $this->prefixe() . '/2026/Facture/Atelier A', [
            'type' => 'Facture', 'emetteur' => 'Atelier A', 'date' => '2026-07-01', 'statut' => 'valide',
        ]);
        $this->pdo()->exec('UPDATE documents SET maj_le = DATE_ADD(NOW(), INTERVAL 2 SECOND) WHERE id = ' . (int) $corpus['facture1']);

        $apres = $this->getJson('/explorateur/arbre-complet');
        self::assertFalse($apres['cache'], 'le dépôt invalide le cache');
        $noeud = $this->chercher($apres['arbre'], $this->prefixe());
        self::assertNotNull($noeud);
        self::assertSame(6, $noeud['compte'], 'le nouveau document est compté sans nouvelle requête par dossier');
        self::assertSame('2026-07-01', $noeud['date']);
    }

    public function testUnDossierVideCreeSousUnDossierExistantInvalidLeCache(): void
    {
        $this->semerCorpusDeBase();
        $this->getJson('/explorateur/arbre-complet');
        $chaud = $this->getJson('/explorateur/arbre-complet');
        self::assertTrue($chaud['cache'], 'le second appel est servi par le cache');

        // Un répertoire VIDE n'écrit aucune ligne dans `documents` : la signature COUNT/MAX ne bouge
        // pas. La création doit pourtant vider le cache, sinon le dossier n'apparaîtrait jamais.
        $cree = (new Dossiers($this->config(), null, true))->creer($this->prefixe(), 'Dossier Vide');
        $nom = basename($cree['chemin']);

        $apres = $this->getJson('/explorateur/arbre-complet');
        self::assertFalse($apres['cache'], 'la création d’un dossier vide invalide le cache');
        $noeud = $this->chercher($apres['arbre'], $nom);
        self::assertNotNull($noeud, 'le dossier vide apparaît dans l’arbre complet');
        self::assertSame(0, $noeud['compte']);
    }

    public function testMilleDossiersSontServisEnMoinsDeCinquanteMillisecondesUneFoisEnCache(): void
    {
        $p = $this->prefixe();
        $racine = $this->fonds();
        $insertion = $this->pdo()->prepare('INSERT INTO documents (chemin_relatif, nom, titre, type, statut, empreinte, taille, mime, meta)'
            . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
        for ($i = 1; $i <= 1000; $i++) {
            $dossier = $p . '/Volume/Dossier-' . str_pad((string) $i, 4, '0', STR_PAD_LEFT);
            if (!is_dir($racine . '/' . $dossier)) {
                mkdir($racine . '/' . $dossier, 0775, true);
            }
            $insertion->execute([$dossier . '/piece.pdf', 'piece.pdf', 'Pièce ' . $i, 'Facture',
                'valide', hash('sha256', 'piece-' . $i), 12, 'application/pdf', '{}']);
        }
        Arbre::viderCache($this->config());

        $arbre = new Arbre($this->config(), null, true);
        $debut = microtime(true);
        $donnees = $arbre->complet();
        $duree = microtime(true) - $debut;

        self::assertGreaterThanOrEqual(1000, $donnees['total']);
        // La CONSTRUCTION froide parcourt aussi le disque (dossiers vides) : budget large, dépendant
        // du système de fichiers, mais borné pour qu'un arbre ne devienne jamais un traitement long.
        self::assertLessThan(0.5, $duree, sprintf('arbre complet construit en %.1f ms', $duree * 1000));
        // L'ENDPOINT de l'écran est servi par le cache : c'est lui qui doit tenir sous 50 ms pour
        // 1 000 dossiers, et il ne rebalaie ni la base ni le disque.
        $debutCache = microtime(true);
        $cache = $arbre->complet();
        self::assertTrue($cache['cache']);
        self::assertLessThan(0.05, microtime(true) - $debutCache, 'arbre complet servi en moins de 50 ms');
    }

    /**
     * @param list<array<string, mixed>> $branches
     * @return array<string, mixed>|null
     */
    private function chercher(array $branches, string $nom): ?array
    {
        foreach ($branches as $branche) {
            if ((string) ($branche['nom'] ?? '') === $nom) {
                return $branche;
            }
            $trouve = $this->chercher((array) ($branche['enfants'] ?? []), $nom);
            if ($trouve !== null) {
                return $trouve;
            }
        }

        return null;
    }
}
