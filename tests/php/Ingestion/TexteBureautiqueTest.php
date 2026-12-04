<?php

declare(strict_types=1);

namespace Ged\Tests\Ingestion;

use Ged\Ingestion\TexteBureautique;
use PHPUnit\Framework\TestCase;

/**
 * Lecture du texte des fichiers bureautiques SANS dépendance lourde (ZipArchive + DOM).
 *
 * Le lot v5-texte-office est né d'un constat réel : deux .docx déposés restaient sans texte, donc sans
 * classement, sans recherche et sans aperçu. Ces oracles construisent de petits conteneurs OOXML / ODF
 * synthétiques et vérifient le texte rendu, y compris l'ordre des diapositives et les pièges connus :
 * chaînes partagées d'Excel, tabulations/sauts de ligne Word, entité externe jamais résolue.
 */
final class TexteBureautiqueTest extends TestCase
{
    private string $dossier;

    protected function setUp(): void
    {
        $this->dossier = sys_get_temp_dir() . '/gedv2-office-' . bin2hex(random_bytes(4));
        mkdir($this->dossier, 0777, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dossier . '/*') ?: [] as $fichier) {
            @unlink($fichier);
        }
        @rmdir($this->dossier);
    }

    public function testLitLeTexteDUnDocxAvecTabsEtSautsDeLigne(): void
    {
        $fichier = $this->dossier . '/contrat.docx';
        OfficeFictif::docx($fichier,
            '<w:p><w:r><w:t>CONTRAT FICTIF DE MAINTENANCE</w:t></w:r></w:p>'
            . '<w:p><w:r><w:t>Article 1</w:t><w:tab/><w:t>Objet du contrat</w:t></w:r></w:p>'
            . '<w:p><w:r><w:t>Ligne 1</w:t><w:br/><w:t>Ligne 2</w:t></w:r></w:p>'
        );

        $texte = (new TexteBureautique())->extraire($fichier);

        self::assertNotNull($texte, 'un .docx valide doit être lu');
        self::assertStringContainsString('CONTRAT FICTIF DE MAINTENANCE', $texte);
        self::assertStringContainsString("Article 1\tObjet du contrat", $texte);
        self::assertStringContainsString("Ligne 1\nLigne 2", $texte);
    }

    public function testLitLeTexteDUnXlsxAvecChainesPartageesEtCellulesInline(): void
    {
        $fichier = $this->dossier . '/charges.xlsx';
        OfficeFictif::xlsx(
            $fichier,
            '<si><t>Montant</t></si><si><r><t>Décompte</t></r><r><t xml:space="preserve"> fictif</t></r></si>',
            '<row r="1"><c r="A1" t="s"><v>0</v></c><c r="B1" t="inlineStr"><is><t>Libellé inline</t></is></c></row>'
            . '<row r="2"><c r="A2" t="s"><v>1</v></c><c r="B2"><v>1234.50</v></c><c r="C2" t="str"><v>Total</v></c></row>'
        );

        $texte = (new TexteBureautique())->extraire($fichier);

        self::assertNotNull($texte);
        self::assertStringContainsString("Montant\tLibellé inline", $texte);
        self::assertStringContainsString("Décompte fictif\t1234.50\tTotal", $texte);
    }

    public function testLitLesDiapositivesDansLOrdreDeLaPresentation(): void
    {
        $fichier = $this->dossier . '/expose.pptx';
        OfficeFictif::pptx($fichier, [
            'slide1.xml' => '<p:sp><p:txBody><a:p><a:r><a:t>Premiere diapositive</a:t></a:r></a:p></p:txBody></p:sp>',
            'slide2.xml' => '<p:sp><p:txBody><a:p><a:r><a:t>Deuxieme diapositive</a:t></a:r></a:p></p:txBody></p:sp>',
        ], ['slide2.xml', 'slide1.xml']);

        $texte = (new TexteBureautique())->extraire($fichier);

        self::assertNotNull($texte);
        self::assertLessThan(strpos($texte, 'Premiere diapositive'), strpos($texte, 'Deuxieme diapositive'),
            'l’ordre de sldIdLst fait foi, pas le nom des parties');
    }

    public function testLitLeTexteDUnOdtViaContentXml(): void
    {
        $fichier = $this->dossier . '/avenant.odt';
        OfficeFictif::odt($fichier,
            '<text:h text:outline-level="1">Avenant fictif</text:h>'
            . '<text:p>Police RC<text:span> avenant 1</text:span><text:tab/>signé</text:p>'
            . '<text:p>Première ligne<text:line-break/>deuxième ligne</text:p>'
        );

        $texte = (new TexteBureautique())->extraire($fichier);

        self::assertNotNull($texte);
        self::assertStringContainsString('Avenant fictif', $texte);
        self::assertStringContainsString("Police RC avenant 1\tsigné", $texte);
        self::assertStringContainsString("Première ligne\ndeuxième ligne", $texte);
    }

    public function testLitLeTexteDUnOdsViaContentXml(): void
    {
        $fichier = $this->dossier . '/charges.ods';
        OfficeFictif::ods($fichier,
            '<table:table-row><table:table-cell><text:p>Décompte</text:p></table:table-cell>'
            . '<table:table-cell><text:p>Montant fictif</text:p></table:table-cell></table:table-row>'
            . '<table:table-row><table:table-cell><text:p>Total</text:p></table:table-cell>'
            . '<table:table-cell><text:p>1 234.50</text:p></table:table-cell></table:table-row>'
        );

        $texte = (new TexteBureautique())->extraire($fichier);

        self::assertNotNull($texte);
        self::assertStringContainsString("Décompte\tMontant fictif", $texte);
        self::assertStringContainsString("Total\t1 234.50", $texte);
    }

    public function testUneEntiteExterneNEstJamaisResolue(): void
    {
        $secret = $this->dossier . '/secret.txt';
        file_put_contents($secret, 'SECRET-A-NE-PAS-LIRE');
        $url = 'file:///' . ltrim(str_replace('\\', '/', $secret), '/');

        $fichier = $this->dossier . '/piege.docx';
        OfficeFictif::docx(
            $fichier,
            '<w:p><w:r><w:t>Texte sûr</w:t><w:t>&xxe;</w:t></w:r></w:p>',
            '<!DOCTYPE w:document [<!ENTITY xxe SYSTEM "' . $url . '">]>'
        );

        $texte = (new TexteBureautique())->extraire($fichier);

        self::assertStringContainsString('Texte sûr', (string) $texte);
        self::assertStringNotContainsString('SECRET-A-NE-PAS-LIRE', (string) $texte,
            'une entité externe ne doit jamais être résolue');
    }

    public function testUnFichierIllisibleOuInconnuRendNull(): void
    {
        $casse = $this->dossier . '/casse.docx';
        file_put_contents($casse, 'ce n’est pas une archive zip');
        $inconnu = $this->dossier . '/note.txt';
        file_put_contents($inconnu, 'du texte brut');

        $lecteur = new TexteBureautique();

        self::assertNull($lecteur->extraire($casse), 'une archive illisible ne lève pas, elle rend null');
        self::assertNull($lecteur->extraire($inconnu), 'un format hors périmètre rend null');
        self::assertNull($lecteur->extraire($this->dossier . '/absent.docx'));
    }
}
