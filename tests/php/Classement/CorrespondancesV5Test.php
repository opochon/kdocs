<?php

declare(strict_types=1);

namespace Ged\Tests\Classement;

use Ged\Classement\ClasseurGed;
use Ged\Classement\ClientIaNul;
use Ged\Classement\Correspondance;
use Ged\Classement\Correspondances;
use Ged\Socle\Registre;
use PHPUnit\Framework\TestCase;

/**
 * Oracles v5 des correspondances explicites configurables dans les métadonnées du fonds : les modes
 * de `matching.py` sont réutilisés (déjà implémentés par `Correspondance`), et le classeur les
 * arbitre avant le modèle appris. Aucune donnée réelle, aucun appel réseau.
 */
final class CorrespondancesV5Test extends TestCase
{
    use SupportClassement;

    protected function setUp(): void
    {
        $this->setUpClassement();
        $dossier = rtrim($this->config->chemin('STORAGE_ROOT', 'storage/documents'), '/') . '/.ged';
        if (!is_dir($dossier)) {
            mkdir($dossier, 0775, true);
        }
        $regles = [
            'regles' => [
                ['champ' => 'type', 'algorithme' => Correspondance::UN, 'motif' => 'carte grise immatriculation', 'valeur' => 'Vehicule'],
                ['champ' => 'emetteur', 'algorithme' => Correspondance::REGEX, 'motif' => '\\bGarage\\s+Fictif\\b', 'valeur' => 'Garage Fictif'],
                ['champ' => 'etiquettes', 'algorithme' => Correspondance::LITTERAL, 'motif' => 'assurance emprunteur', 'valeur' => 'assurance'],
                ['champ' => 'inconnu', 'algorithme' => Correspondance::UN, 'motif' => 'x', 'valeur' => 'ignoree'],
                ['champ' => 'type', 'algorithme' => Correspondance::UN, 'motif' => '', 'valeur' => ''],
            ],
        ];
        file_put_contents($dossier . '/correspondances.json', json_encode($regles, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        Registre::oublier();
    }

    public function testLesReglesValidesSontLuesEtLesInvalidesIgnorees(): void
    {
        $correspondances = new Correspondances($this->config);

        self::assertCount(3, $correspondances->regles(), 'les règles incomplètes ou hors champ sont ignorées');
        self::assertSame('Vehicule', $correspondances->pourChamp('Merci, voici la carte grise du vehicule.', 'type')['valeur'] ?? null);
        self::assertSame('assurance', $correspondances->pourChamp('Votre assurance emprunteur est jointe.', 'etiquettes')['valeur'] ?? null);
    }

    public function testUneCorrespondanceExpliciteTrancheAvantLeClassifieur(): void
    {
        $texte = "Garage Fictif\nRue de l'Exemple 4\n1200 Modeleville\n"
            . "Carte grise et immatriculation du vehicule\nDate : 12.02.2026\n";
        $classeur = new ClasseurGed($this->config, $this->pdo, new ClientIaNul());

        $r = $classeur->proposer($texte, [], 'carte-grise.pdf');

        self::assertSame('Vehicule', $r['type']);
        self::assertSame('Garage Fictif', $r['emetteur']);
        self::assertSame('correspondance', $r['source']);
        self::assertStringContainsString('carte grise immatriculation', (string) $r['preuve']);
        self::assertTrue($r['valide'], 'type explicite + émetteur + date = validation seule');
    }

    public function testSansFichierAucuneRegleNeBloqueLeClassement(): void
    {
        $dossier = rtrim($this->config->chemin('STORAGE_ROOT', 'storage/documents'), '/') . '/.ged';
        @unlink($dossier . '/correspondances.json');
        Registre::oublier();

        self::assertSame([], (new Correspondances($this->config))->regles());
    }
}
