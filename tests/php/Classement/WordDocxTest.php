<?php

declare(strict_types=1);

namespace Ged\Tests\Classement;

use Ged\Classement\Reclassement;
use Ged\Classement\Regles;
use Ged\Ingestion\TexteBureautique;
use Ged\Socle\Emetteurs;
use Ged\Tests\Ingestion\OfficeFictif;
use PHPUnit\Framework\TestCase;

/**
 * Qualité du classement — fichiers Word (.docx).
 *
 * Un .docx porte souvent son émetteur dans l'en-tête et sa date dans le pied de page ; ses en-têtes
 * et pieds sont donc lus avec le corps, comme le ferait un PDF. Le titre vient du contenu, jamais
 * d'un nom de fichier technique ; sans émetteur, la pièce reste « À contrôler ».
 */
final class WordDocxTest extends TestCase
{
    use SupportClassement;

    private string $dossier = '';

    protected function setUp(): void
    {
        $this->setUpClassement();
        $this->dossier = sys_get_temp_dir() . '/gedv2-docx-' . bin2hex(random_bytes(4));
        mkdir($this->dossier, 0775, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dossier . '/*') ?: [] as $fichier) {
            @unlink($fichier);
        }
        @rmdir($this->dossier);
        $this->tearDownClassement();
    }

    public function testEntetesEtPiedsWordDonnentEmetteurEtDateCommeUnPdf(): void
    {
        (new Emetteurs($this->config))->ajouter('Atelier Fictif SA');
        $fichier = $this->dossier . '/Facture_F-2026-77.docx';
        $this->docxFictif(
            $fichier,
            ['FACTURE N° F-2026-77', 'Total TTC CHF 108.10'],
            ['Atelier Fictif SA', 'Rue du Magasin 1'],
            ['Date : 05.01.2026'],
        );

        $texte = (new TexteBureautique())->extraire($fichier);
        self::assertNotNull($texte);
        self::assertLessThan(strpos($texte, 'FACTURE'), strpos($texte, 'Atelier Fictif SA'),
            'l’en-tête Word est lu avant le corps');
        self::assertGreaterThan(strpos($texte, 'Total TTC'), strpos($texte, 'Date : 05.01.2026'),
            'le pied de page Word est lu après le corps');

        $proposition = $this->classeur()->proposer($texte, [], basename($fichier));

        self::assertSame('Atelier Fictif SA', $proposition['emetteur']);
        self::assertSame('2026-01-05', $proposition['date'], 'la date du pied de page est lue dans le contenu');
        self::assertSame('Facture', $proposition['type']);
        self::assertSame('FACTURE F-2026-77', $proposition['titre'], 'le titre vient du contenu Word');
        self::assertNotSame('Facture_F-2026-77', $proposition['titre']);
    }

    public function testDocxSansEmetteurGardeSonTitreDeContenuEtResteAControler(): void
    {
        $fichier = $this->dossier . '/Determinations_MAT_2025_242_ANNOTE_sources_8.docx';
        $this->docxFictif(
            $fichier,
            ['Déterminations MAT 2025-242 annotées', 'Le présent document résume les déterminations de la séance.'],
            [],
            ['5 janvier 2026'],
        );

        $texte = (new TexteBureautique())->extraire($fichier);
        self::assertNotNull($texte);

        $proposition = $this->classeur()->proposer($texte, [], basename($fichier));

        self::assertSame('Déterminations MAT 2025-242 annotées', $proposition['titre'],
            'le titre du contenu remplace le nom de fichier brut');
        self::assertStringNotContainsString('Determinations_MAT', (string) $proposition['titre']);
        self::assertNull($proposition['emetteur'], 'aucun émetteur n’est inventé depuis le nom du fichier');
        self::assertFalse($proposition['valide'], 'sans émetteur, la pièce n’est jamais validée seule');
        self::assertSame('2026-01-05', $proposition['date'], 'la date du pied de page reste lue');
    }

    public function testUnNomDeFichierBrutEstRemplaceParLeTitreDeContenuAuReclassement(): void
    {
        $brut = 'Determinations_MAT_2025_242_ANNOTE_sources_8';
        self::assertFalse(Regles::titreExistantUtilisable($brut, $brut . '.docx'),
            'un nom technique n’est pas un titre lisible');
        self::assertSame('Déterminations MAT 2025-242 annotées',
            Reclassement::titreRetenu($brut, 'Déterminations MAT 2025-242 annotées', $brut . '.docx'));

        $lisible = 'Confirmation de commande et CGV Magasin';
        self::assertTrue(Regles::titreExistantUtilisable($lisible, $lisible . '.pdf'));
        self::assertSame($lisible, Reclassement::titreRetenu($lisible, 'Autre titre', $lisible . '.pdf'),
            'un titre lisible déjà posé n’est pas remplacé');
    }

    /**
     * @param list<string> $corps
     * @param list<string> $entetes
     * @param list<string> $pieds
     */
    private function docxFictif(string $fichier, array $corps, array $entetes, array $pieds): void
    {
        $ns = 'xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"';
        $nsR = 'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"';
        $typeBase = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships/';
        $relations = '';
        $references = '';
        $entrees = [
            '[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
                . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
                . '<Default Extension="xml" ContentType="application/xml"/></Types>',
            '_rels/.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                . '<Relationship Id="rIdDoc" Type="' . $typeBase . 'officeDocument" Target="word/document.xml"/>'
                . '</Relationships>',
        ];
        if ($entetes !== []) {
            $relations .= '<Relationship Id="rIdEntete" Type="' . $typeBase . 'header" Target="header1.xml"/>';
            $references .= '<w:headerReference w:type="default" r:id="rIdEntete"/>';
            $entrees['word/header1.xml'] = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                . '<w:hdr ' . $ns . '>' . self::paragraphes($entetes) . '</w:hdr>';
        }
        if ($pieds !== []) {
            $relations .= '<Relationship Id="rIdPied" Type="' . $typeBase . 'footer" Target="footer1.xml"/>';
            $references .= '<w:footerReference w:type="default" r:id="rIdPied"/>';
            $entrees['word/footer1.xml'] = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                . '<w:ftr ' . $ns . '>' . self::paragraphes($pieds) . '</w:ftr>';
        }
        if ($relations !== '') {
            $entrees['word/_rels/document.xml.rels'] = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                . $relations . '</Relationships>';
        }
        $entrees['word/document.xml'] = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<w:document ' . $ns . ' ' . $nsR . '><w:body>' . self::paragraphes($corps)
            . ($references !== '' ? '<w:sectPr>' . $references . '</w:sectPr>' : '')
            . '</w:body></w:document>';
        OfficeFictif::zip($fichier, $entrees);
    }

    /** @param list<string> $lignes */
    private static function paragraphes(array $lignes): string
    {
        $xml = '';
        foreach ($lignes as $ligne) {
            $xml .= '<w:p><w:r><w:t xml:space="preserve">'
                . htmlspecialchars($ligne, ENT_XML1 | ENT_QUOTES, 'UTF-8')
                . '</w:t></w:r></w:p>';
        }

        return $xml;
    }
}
