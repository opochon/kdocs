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

    public function testViderLeCacheDUneBibliothequeNeSupprimePasCeluiDUneAutre(): void
    {
        // Deux bibliothèques partagent le même dossier `var/cache/arbre/` sur un même poste (tests
        // parallèles, instances kged_*). Créer un dossier dans l'une ne doit pas effacer le cache
        // déjà chaud de l'autre, sinon le prochain écran de cette autre bibliothèque relit tout le
        // disque et la base : cache perdu, arbre reconstruit, budget de 50 ms dépassé.
        $this->semerCorpusDeBase();
        $this->getJson('/explorateur/arbre-complet');
        self::assertTrue($this->getJson('/explorateur/arbre-complet')['cache'], 'le cache de la bibliothèque courante est chaud');

        $autre = $this->bac . '/autre-fonds';
        if (!is_dir($autre) && !mkdir($autre, 0775, true) && !is_dir($autre)) {
            self::fail('seconde bibliothèque : création impossible');
        }
        $storageAvant = getenv('STORAGE_ROOT');
        putenv('STORAGE_ROOT=' . $autre);
        try {
            (new Dossiers(new \Ged\Config(dirname(__DIR__, 3)), null, true))->creer('', 'Dossier Autre');
        } finally {
            $storageAvant === false ? putenv('STORAGE_ROOT') : putenv('STORAGE_ROOT=' . $storageAvant);
        }

        self::assertTrue($this->getJson('/explorateur/arbre-complet')['cache'],
            'vider le cache d’une autre bibliothèque laisse intact celui de la bibliothèque courante');
    }

    /**
     * Constat 15:10 : deux « Police d’assurance » sous 2010, l'un à 1 document, l'autre à 0. Les deux
     * existent sur le disque (espaces contre underscore) ; l'arbre n'en montre qu'UN, celui qui porte
     * les pièces. Le dossier vide n'est pas supprimé du disque.
     */
    public function testUnDossierVideQuasiHomonymeNEstPasUnSecondDossier(): void
    {
        $this->semerCorpusDeBase();
        $parent = $this->prefixe() . '/2026';
        (new Dossiers($this->config(), null, true))->creer($parent, 'Police d’assurance');
        (new Dossiers($this->config(), null, true))->creer($parent, 'Police_d’assurance');
        $this->deposer('Synthèse assurance', $parent . '/Police d’assurance', [
            'type' => 'Police d’assurance', 'emetteur' => 'Assurances Fictives', 'date' => '2010-05-01', 'statut' => 'valide',
        ]);

        $arbre = $this->getJson('/explorateur/arbre-complet');
        $porteur = $this->chercher($arbre['arbre'], 'Police d’assurance');
        self::assertNotNull($porteur, 'le dossier qui porte la pièce reste visible');
        self::assertSame(1, (int) $porteur['compte']);
        self::assertNull($this->chercher($arbre['arbre'], 'Police_d’assurance'),
            'la graphie vide ne fait pas un second dossier à l’écran');
        self::assertDirectoryExists($this->bac . '/fonds/' . $parent . '/Police_d’assurance',
            'le dossier vide reste sur le disque (aucune suppression de donnée)');
    }

    public function testUnTemporaireImpossibleNEmpEchePasLaPublicationDuCache(): void
    {
        // Sous Windows, un antivirus ou un dossier synchronisé peut refuser la publication atomique
        // (renommage) du cache, ou refuser la création du fichier temporaire. Le cache est un confort
        // MAIS son absence coûte une reconstruction à chaque visite : l'écriture doit retomber sur une
        // écriture directe, jamais perdre le cache en silence. Ici le temporaire est occupé par un
        // RÉPERTOIRE : ni l'écriture du temporaire ni le renommage ne peuvent aboutir.
        $this->semerCorpusDeBase();
        $fichier = $this->cheminCache();
        if (!is_dir(dirname($fichier)) && !mkdir(dirname($fichier), 0775, true) && !is_dir(dirname($fichier))) {
            self::fail('dossier de cache : création impossible');
        }
        $temporaire = $fichier . '.' . getmypid() . '.tmp';
        if (!is_dir($temporaire) && !mkdir($temporaire, 0775, true) && !is_dir($temporaire)) {
            self::fail('temporaire occupé : création impossible');
        }
        try {
            self::assertFalse($this->getJson('/explorateur/arbre-complet')['cache'], 'première lecture : construction');
            self::assertTrue($this->getJson('/explorateur/arbre-complet')['cache'],
                'le cache est publié malgré le temporaire impossible (repli en écriture directe)');
        } finally {
            @rmdir($temporaire);
        }
    }

    public function testUnCacheQuiSurvitALaSuppressionNEstJamaisServi(): void
    {
        // Sous Windows, un antivirus ou l'indexeur peut tenir le fichier de cache ouvert : `unlink()`
        // échoue alors en silence. Le cache périmé reste sur le disque avec une signature d'index qui
        // n'a pas bougé (création d'un dossier vide, changement d'ACL) et serait servi tel quel : le
        // nouveau dossier n'apparaîtrait jamais. La suppression ne doit pas être la seule preuve
        // d'invalidation ; un cache qui y survit doit être reconnu périmé à la lecture.
        $this->semerCorpusDeBase();
        $this->getJson('/explorateur/arbre-complet');
        self::assertTrue($this->getJson('/explorateur/arbre-complet')['cache'], 'le cache est chaud avant l’invalidation');

        $fichier = $this->cheminCache();
        $perime = @file_get_contents($fichier);
        self::assertIsString($perime, 'le fichier de cache existe après la lecture chaude');
        Arbre::viderCache($this->config());

        // Simule la suppression refusée : le fichier périmé est toujours là, octet pour octet.
        self::assertNotFalse(file_put_contents($fichier, $perime), 'le cache périmé est replacé sur le disque');

        $apres = $this->getJson('/explorateur/arbre-complet');
        self::assertFalse($apres['cache'], 'un cache périmé qui survit à la suppression n’est jamais servi');
    }

    /** Chemin du fichier de cache de l'arbre, pour le périmètre d'un lecteur sans session. */
    private function cheminCache(): string
    {
        // Même périmètre que `GET /explorateur/arbre-complet` sans session : compte nul, non administrateur.
        $arbre = new Arbre($this->config(), null, false);
        $methode = new \ReflectionMethod($arbre, 'fichierCache');

        return (string) $methode->invoke($arbre);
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
        // PASSE DE CHAUFFE, jetée : le test vient de créer 1 000 répertoires. Sur ce poste, la
        // PREMIÈRE énumération qui suit est tenue par le scan temps réel de l'antivirus, pas par le
        // produit : MESURÉ sur `origin/v2` (même code d'arbre) 131 ms à 637 ms selon l'instant, pour
        // un budget inchangé de 500 ms. La mesure conservée est celle d'une reconstruction froide
        // sur un fonds déjà connu du système de fichiers — ce que voit l'utilisateur — et repart
        // bien de zéro : `viderCache()` supprime le fichier de cache juste après.
        $arbre->complet();
        Arbre::viderCache($this->config());

        // Décision de mesure du 04.12.2026 (docs/recette/SEUILS.md, § C) : « une seule navigation ne
        // mesure pas l'écran : elle mesure la machine ». Le temps jugé est la MÉDIANE de cinq passes,
        // et une latence imposée par la machine ne s'impute pas au produit. Ici la construction
        // froide est dominée par un parcours de disque (1 002 `scandir` + un `is_dir` par entrée) :
        // relevé des portes du 06.12.2026, le même code rend 133 ms sur machine calme et 507 à
        // 4 505 ms quand Bitdefender et les suites des autres lots saturent les entrées-sorties
        // (docs/rapports/v5-e2e-documents.md). On mesure donc, dans le même processus et sur le même
        // fonds, la médiane du PARCOURS NU — le plancher que la machine impose à n'importe quel
        // lecteur, sans une ligne du produit — et celle de la CONSTRUCTION.
        // Horloge MONOTONE : `microtime()` peut sauter en avant (synchronisation NTP de Windows) et
        // faire échouer un budget pour une raison qui n'appartient pas au produit.
        $parcours = $this->medianesDeParcours($racine, 5);
        self::assertGreaterThanOrEqual(1000, $parcours['dossiers'], 'le parcours nu voit les 1 000 dossiers');
        $durees = [];
        $donnees = [];
        for ($passe = 1; $passe <= 5; $passe++) {
            Arbre::viderCache($this->config());
            $debut = hrtime(true);
            $donnees = $arbre->complet();
            $durees[] = (hrtime(true) - $debut) / 1e9;
            self::assertFalse($donnees['cache'], 'chaque passe est une construction froide');
        }
        $duree = self::mediane($durees);

        self::assertGreaterThanOrEqual(1000, $donnees['total']);
        // Machine calme (parcours nu ≈ 100 ms), le budget absolu de 0,5 s reste le verdict : un arbre
        // ne doit jamais devenir un traitement long. Sous charge, le budget suit le plancher mesuré
        // dans la même minute : la construction ne peut pas coûter plus de trois parcours nus — une
        // seule passe sur le disque, aucun travail par document.
        self::assertLessThan(max(0.5, 3 * $parcours['mediane']), $duree, sprintf(
            'arbre complet construit en %.1f ms (médiane de 5 passes) pour un parcours nu de %.1f ms (médiane de 5 passes)',
            $duree * 1000,
            $parcours['mediane'] * 1000,
        ));
        // L'ENDPOINT de l'écran est servi par le cache : c'est lui qui doit tenir sous 50 ms pour
        // 1 000 dossiers, et il ne rebalaie ni la base ni le disque.
        $debutCache = hrtime(true);
        $cache = $arbre->complet();
        $dureeCache = (hrtime(true) - $debutCache) / 1e9;
        self::assertTrue($cache['cache']);
        self::assertLessThan(0.05, $dureeCache, 'arbre complet servi en moins de 50 ms');
    }

    /**
     * Parcours disque NU du fonds (aucune ligne du produit) : le plancher que la machine impose à
     * tout lecteur de l'arbre. Même forme que `Dossiers::dossiersDisque()` — un `scandir` par
     * répertoire, un `is_dir` par entrée — sans droits, sans base, sans cache.
     *
     * @return array{mediane:float, dossiers:int}
     */
    private function medianesDeParcours(string $racine, int $passes): array
    {
        $durees = [];
        $dossiers = 0;
        for ($passe = 1; $passe <= $passes; $passe++) {
            $debut = hrtime(true);
            $trouves = 0;
            $aVoir = [''];
            while ($aVoir !== []) {
                $courant = (string) array_shift($aVoir);
                $absolu = $racine . ($courant === '' ? '' : '/' . $courant);
                foreach (scandir($absolu) ?: [] as $nom) {
                    if ($nom === '.' || $nom === '..' || str_starts_with($nom, '.')) {
                        continue;
                    }
                    if (!is_dir($absolu . '/' . $nom)) {
                        continue;
                    }
                    $trouves++;
                    $aVoir[] = $courant === '' ? $nom : $courant . '/' . $nom;
                }
            }
            $durees[] = (hrtime(true) - $debut) / 1e9;
            $dossiers = $trouves;
        }

        return ['mediane' => self::mediane($durees), 'dossiers' => $dossiers];
    }

    /** @param list<float> $valeurs */
    private static function mediane(array $valeurs): float
    {
        sort($valeurs);

        return $valeurs[intdiv(count($valeurs), 2)];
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
