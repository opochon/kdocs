<?php

declare(strict_types=1);

namespace Ged\Tests\Classement;

use Ged\Classement\Correspondance;
use Ged\Classement\Correspondances;
use Ged\Classement\Corrections;
use PHPUnit\Framework\TestCase;

/**
 * Corriger l'émetteur ET le dossier d'une pièce doit produire une règle générale pour ce
 * fournisseur (sans motif propre au numéro de facture corrigé), sinon la pièce suivante du même
 * fournisseur retombe sur l'ancienne règle apprise. Le nom lu peut différer par les accents.
 */
final class CorrectionEmetteurSuivanteTest extends TestCase
{
    use SupportClassement;

    protected function setUp(): void
    {
        $this->setUpClassement();
        $dossier = rtrim($this->config->chemin('STORAGE_ROOT', 'storage/documents'), '/') . '/.ged';
        if (!is_dir($dossier)) {
            mkdir($dossier, 0775, true);
        }
        @unlink($dossier . '/correspondances.json');
        \Ged\Socle\Registre::oublier();
    }

    public function testLaCorrectionEmetteurEtDossierSAppliqueALaPieceSuivante(): void
    {
        $correspondances = new Correspondances($this->config);
        $correspondances->ajouter([
            'champ' => 'dossier',
            'algorithme' => Correspondance::LITTERAL,
            'motif' => '',
            'valeur' => '01 Fournisseurs/Brico Depot',
            'emetteur' => 'Brico Depot SA',
            'actif' => true,
        ], 'admin');

        $regles = (new Corrections($this->config))->retenir(
            "Brico Depot SA\nFacture N° W-S23\nTotal TTC CHF 620.00\n",
            'Brico Dépôt SA',
            ['type' => 'Facture', 'dossier' => '01 Fournisseurs/Brico Depot', 'etiquettes' => []],
            ['type' => 'Facture', 'dossier' => '01 Fournisseurs/Brico Dépôt', 'etiquettes' => []],
            null,
            'catherine@waeltisa.lan',
            'Brico Depot SA',
        );

        $generale = array_values(array_filter($regles, static fn (array $r): bool =>
            $r['champ'] === 'dossier' && $r['motif'] === '' && $r['valeur'] === '01 Fournisseurs/Brico Dépôt'));
        self::assertNotEmpty($generale, 'une règle dossier générale pour l’émetteur corrigé est créée');

        $proposition = $this->classeur()->proposer(
            "Brico Depot SA\nFacture N° W-S24\nTotal TTC CHF 1180.00\n",
            [],
            'piece-suivante.pdf',
        );
        self::assertSame('01 Fournisseurs/Brico Dépôt', $proposition['dossier'] ?? null,
            'la pièce suivante, avec un autre numéro et sans accents, suit le dossier corrigé');
    }
}
