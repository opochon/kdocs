<?php

declare(strict_types=1);

namespace Ged\Tests\Classement;

use Ged\Classement\Habitudes;
use PHPUnit\Framework\TestCase;

/**
 * HE-052 — le correspondant appris. Un émetteur VALIDÉ par un humain est retenu (champ « emetteur »)
 * et reconnu dans les pièces suivantes, AVANT les règles et avant l'IA : c'est la mémoire du fonds,
 * le « correspondent » de Paperless.
 *
 * La pièce piège porte deux noms : un en-tête que la règle lit, et le vrai correspondant en pied de
 * page. Sans apprentissage, la règle répond l'en-tête ; avec l'apprentissage, c'est le nom validé
 * qui gagne — et c'est lui qui range la pièce. Aucune donnée réelle : les noms sont fictifs.
 */
final class CorrespondantApprisTest extends TestCase
{
    use SupportClassement;

    private const EMETTEUR = 'Bricolux Modèle Sàrl';

    private const TEXTE = "Autre Société Exemple SA\nRue du Piège 1\n2000 Villefictive\n\n"
        . "FACTURE N° 2026-77\nDate : 05.01.2026\nTotal TTC 700.38 CHF\n\n"
        . "Bricolux Modèle Sàrl\nChemin de l'Essai 12\n2300 La Chaux-de-Fonds\n";

    protected function setUp(): void
    {
        $this->setUpClassement();
    }

    public function testSansApprentissageLaRegleLitLEnTete(): void
    {
        $r = $this->classeur()->proposer(self::TEXTE, [], 'facture.pdf');

        self::assertSame('Autre Société Exemple SA', $r['emetteur']);
        self::assertSame('regle', $r['justifications']['emetteur']['source'] ?? null);
    }

    public function testUnEmetteurValidePasseAvantLaRegle(): void
    {
        // Exactement l'appel que fait la validation humaine (src/Ui/ATraiter.php).
        (new Habitudes($this->pdo))->retenirChoix(self::EMETTEUR, Habitudes::CHAMP_EMETTEUR, self::EMETTEUR, 'doc-1');

        $r = $this->classeur()->proposer(self::TEXTE, [], 'facture.pdf');

        self::assertSame(self::EMETTEUR, $r['emetteur'], 'le correspondant appris passe avant la règle');
        self::assertSame('habitude', $r['justifications']['emetteur']['source'] ?? null,
            'la valeur vient de l\'apprentissage, pas d\'une règle');
    }

    /**
     * Constat 6 : après une CORRECTION, l'ancienne lecture doit être reconnue et ramenée au nom
     * corrigé. C'est le couple clé = ancienne lecture / valeur = nom corrigé que la validation écrit.
     */
    public function testUneCorrectionApprendLAncienneLectureEtSonNomCorrige(): void
    {
        $h = new Habitudes($this->pdo);
        $h->retenirChoix('Ancienne Lecture Fictive SA', Habitudes::CHAMP_EMETTEUR, 'Rivage Assurances SA', 'doc-1');

        $r = $this->classeur()->proposer(
            "Autre Société Exemple SA\nRue du Piège 1\n\nFACTURE N° 2026-78\nDate : 05.01.2026\n\nAncienne Lecture Fictive SA\nRue du Rivage 2\n",
            [],
            'facture.pdf',
        );

        self::assertSame('Rivage Assurances SA', $r['emetteur'],
            'la prochaine pièce lue avec l’ancien nom est classée sous le nom corrigé');
    }

    /** Le nom retenu est celui de l'humain : les variantes lues ne créent pas un second dossier. */
    public function testLeNomRetenuEstCeluiDeLHumain(): void
    {
        $h = new Habitudes($this->pdo);
        $h->retenirChoix('Bricolux Modele SARL', Habitudes::CHAMP_EMETTEUR, 'Bricolux Modele SARL', 'doc-1');

        $r = $this->classeur()->proposer(self::TEXTE, [], 'facture.pdf');

        self::assertSame('Bricolux Modele SARL', $r['emetteur']);
    }

    /** HE-062 : la forme juridique et les espaces ne créent pas un second correspondant. */
    public function testLaFormeJuridiqueNeCreePasUnDoublon(): void
    {
        $h = new Habitudes($this->pdo);
        $h->retenirChoix('Bricolux Modèle', Habitudes::CHAMP_EMETTEUR, 'Bricolux Modèle', 'doc-2');

        $r = $this->classeur()->proposer(
            "FACTURE N° 9\nDate : 05.01.2026\n\nBricolux Modèle Sàrl\n2300 La Chaux-de-Fonds\n",
            [],
            'facture.pdf',
        );

        self::assertSame('Bricolux Modèle', $r['emetteur']);
    }

    /** HE-062 : « BRICO DEPOT SAS » rejoint le correspondant validé « Brico Dépôt ». */
    public function testUnNomSansEspaceRejointLeCorrespondantValide(): void
    {
        $h = new Habitudes($this->pdo);
        $h->retenirChoix('Brico Dépôt', Habitudes::CHAMP_EMETTEUR, 'Brico Dépôt', 'doc-3');

        $r = $this->classeur()->proposer(
            "CONFIRMATION DE COMMANDE\nDate : 05.01.2026\n\nBRICO DEPOT SAS\nRue du Magasin 1\n",
            [],
            'confirmation.pdf',
        );

        self::assertSame('Brico Dépôt', $r['emetteur']);
    }
}
