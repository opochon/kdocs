<?php

declare(strict_types=1);

namespace Ged\Tests\DepotFileserver;

use Ged\DepotFileserver\Arborescence;
use PHPUnit\Framework\TestCase;

/**
 * ORACLE (LOT L0.3) : masquer le dossier de versions ne doit pas coûter un processus par document.
 *
 * La veille masque le dossier `.<fichier>` pour qu'il disparaisse de l'Explorateur. L'implémentation
 * d'origine lançait `attrib +H` à chaque fichier : 175 ms mesurés par appel sur ce poste (création de
 * processus + antivirus), soit six minutes pour un fonds de 2 000 fichiers et une heure pour les
 * 20 000 fichiers du critère d'indexation. Les demandes sont maintenant GROUPÉES : un `attrib` par
 * paquet dimensionné à la ligne de commande Windows, soldé en fin de relevé.
 *
 * Le test protège les deux bouts : le coût (une file de 120 dossiers ne doit pas valoir 120 processus)
 * et l'effet (une fois soldée, le dossier porte bien l'attribut caché, sous Windows).
 */
final class ArborescenceCacheTest extends TestCase
{
    private string $racine;

    protected function setUp(): void
    {
        $this->racine = SupportDepot::dossier('arborescence-cache');
    }

    protected function tearDown(): void
    {
        SupportDepot::supprimer($this->racine);
    }

    /**
     * 120 dossiers sous Windows : 21 secondes avec un processus par dossier, quelques dixièmes de
     * seconde groupés. La borne reste très large pour ne pas dépendre de la charge de la machine ;
     * elle ne peut être franchie que si l'appel système repart par fichier.
     */
    public function testCacherNeLancePasUnProcessusParDocument(): void
    {
        $chemins = [];
        for ($i = 0; $i < 120; $i++) {
            $chemins[] = $this->racine . '/.document-' . $i;
        }
        foreach ($chemins as $chemin) {
            mkdir($chemin, 0775, true);
        }

        $debut = microtime(true);
        foreach ($chemins as $chemin) {
            Arborescence::cacher($chemin);
        }
        $duree = microtime(true) - $debut;

        self::assertLessThan(5.0, $duree, 'les dossiers à masquer sont mis en file, pas attribués un par un');
        Arborescence::flushCaches();
    }

    /** Une fois la file soldée, l'Explorateur Windows ne montre plus le dossier de versions. */
    public function testUnDossierMisEnFileEstReellementMasqueSousWindows(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            self::markTestSkipped('attribut caché : notion Windows seulement');
        }
        $dossier = $this->racine . '/.facture.txt';
        mkdir($dossier, 0775, true);
        file_put_contents($dossier . '/v001_abcdef12.txt', 'contenu synthétique');

        Arborescence::cacher($dossier);
        Arborescence::flushCaches();

        exec('attrib ' . escapeshellarg($dossier) . ' 2>NUL', $sortie, $code);
        self::assertSame(0, $code);
        self::assertMatchesRegularExpression(
            '/^\s*[A-Z]*H/',
            strtoupper((string) ($sortie[0] ?? '')),
            'le dossier porte l’attribut H (caché)',
        );
        self::assertSame(
            'contenu synthétique',
            (string) file_get_contents($dossier . '/v001_abcdef12.txt'),
            'masquer le dossier ne touche pas aux versions',
        );
    }
}
