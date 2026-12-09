<?php

declare(strict_types=1);

namespace Ged\Tests\Ingestion;

use Ged\Ingestion\ControlePdfA;
use PHPUnit\Framework\TestCase;

/**
 * Oracle du contrôle partiel PDF/A : il lit AUSSI les flux compressés.
 *
 * Constat du poste (Ghostscript 10.03, 03-12-2026) : l'OutputIntent n'est plus écrit en clair dans le
 * fichier, mais dans un flux d'objets (`/ObjStm`) compressé en Flate. Un contrôle qui ne lit que les
 * octets bruts déclare alors « output_intent_srgb » absent alors que la copie est correcte : la copie
 * PDF/A est refusée à tort. Corpus 100 % synthétique, aucun outil externe.
 */
final class ControlePdfATest extends TestCase
{
    /** @var list<string> */
    private array $fichiers = [];

    protected function tearDown(): void
    {
        foreach ($this->fichiers as $fichier) {
            @unlink($fichier);
        }
        $this->fichiers = [];
    }

    public function testUnOutputIntentDansUnFluxCompresseEstVu(): void
    {
        $pdf = $this->pdfAvecFluxCompresse(
            "5 0 obj << /Type /Catalog /OutputIntents [6 0 R] >>\n"
            . "6 0 obj << /Type /OutputIntent /S /GTS_PDFA1 /DestOutputProfile 7 0 R >>\n"
            . '7 0 obj << /N 3 >>'
        );

        $controle = ControlePdfA::controler($this->fichier($pdf));

        self::assertTrue($controle['points']['output_intent_srgb'],
            'l’OutputIntent est dans un flux compressé : le contrôle doit l’y lire');
        self::assertTrue($controle['ok'], 'raison : ' . $controle['raison']);
        self::assertSame('partiel', $controle['portee']);
    }

    public function testSansOutputIntentLeControleResteEnEchec(): void
    {
        // Même forme de fichier, mais le flux compressé ne porte aucun OutputIntent : pas de faux vert.
        $pdf = $this->pdfAvecFluxCompresse("5 0 obj << /Type /Catalog /Pages 6 0 R >>\n6 0 obj << /Type /Pages /Count 0 >>");

        $controle = ControlePdfA::controler($this->fichier($pdf));

        self::assertFalse($controle['points']['output_intent_srgb']);
        self::assertFalse($controle['ok']);
        self::assertStringContainsString('output_intent_srgb', $controle['raison']);
    }

    public function testLesPolicesDansUnFluxCompresseSontComptees(): void
    {
        $pdf = $this->pdfAvecFluxCompresse(
            "3 0 obj << /Type /Font /Subtype /Type1 /BaseFont /Helvetica /FontDescriptor 4 0 R >>\n"
            . "4 0 obj << /Type /FontDescriptor /FontName /Helvetica /FontFile 5 0 R >>\n"
            . "6 0 obj << /Type /Catalog /OutputIntents [7 0 R] >>\n"
            . '7 0 obj << /S /GTS_PDFA1 /DestOutputProfile 8 0 R >>'
        );

        $controle = ControlePdfA::controler($this->fichier($pdf));

        self::assertTrue($controle['points']['polices_incorporees'],
            'la police et son fichier embarqué sont dans le flux compressé');
        self::assertTrue($controle['points']['output_intent_srgb']);
        self::assertTrue($controle['ok'], 'raison : ' . $controle['raison']);
    }

    public function testUnFichierSansMarqueurResteRefuse(): void
    {
        $controle = ControlePdfA::controler($this->fichier('%PDF-1.7' . "\n" . 'rien ici' . "\n%%EOF"));

        self::assertFalse($controle['ok']);
        self::assertSame([
            'xmp_pdfa_part2' => false,
            'xmp_conformance_b' => false,
            'output_intent_srgb' => false,
            'sans_chiffrement' => true,
            'polices_incorporees' => true,
        ], $controle['points']);
    }

    /** Écrit le PDF dans un fichier temporaire (le contrôle lit un fichier, comme en production). */
    private function fichier(string $contenu): string
    {
        $fichier = sys_get_temp_dir() . '/gedv2-controle-pdfa-' . bin2hex(random_bytes(6)) . '.pdf';
        file_put_contents($fichier, $contenu);
        $this->fichiers[] = $fichier;

        return $fichier;
    }

    /** Un PDF minimal : XMP en clair, et un flux d'objets Flate qui porte le contenu à contrôler. */
    /**
     * Un même nom de police apparaît plusieurs fois (objet + doublon de sous-ensemble) : compter les
     * /BaseFont bruts refusait une copie que pdffonts déclare embarquée. On compare les NOMS distincts
     * aux fichiers de police.
     */
    public function testUnNomDePoliceRepeteNEstPasUnFauxNegatif(): void
    {
        $contenu = "8 0 obj << /Type /Font /BaseFont /ABCDEF+Arial /FontDescriptor 9 0 R >>\n"
            . "10 0 obj << /Type /Font /BaseFont /ABCDEF+Arial /FontDescriptor 9 0 R >>\n"
            . '9 0 obj << /Type /FontDescriptor /FontFile2 11 0 R >>';

        $controle = ControlePdfA::controler($this->fichier($this->pdfAvecFluxCompresse($contenu)));

        self::assertTrue($controle['points']['polices_incorporees'],
            'un seul nom de police, un seul fichier de police : la copie est conforme');
    }

    /**
     * Un flux peut gonfler à des dizaines de Mo (image) : le contrôle le BORNE avant de décompresser.
     * Constaté sur une pièce réelle (69 Mo en une allocation, mémoire épuisée).
     */
    public function testUnFluxEnormeNEstPasDecompresseAuDelaDeLaBorne(): void
    {
        $contenu = "5 0 obj << /Type /Catalog /OutputIntents [6 0 R] >>\n"
            . str_repeat(' ', 9 * 1024 * 1024)
            . "6 0 obj << /Type /OutputIntent /S /GTS_PDFA1 >>";

        $controle = ControlePdfA::controler($this->fichier($this->pdfAvecFluxCompresse($contenu)));

        self::assertIsArray($controle, 'le contrôle rend un bilan, il ne tombe pas');
        self::assertFalse($controle['points']['output_intent_srgb'],
            'un flux de plus de 8 Mo est ignoré : la borne mémoire tient');
    }

    private function pdfAvecFluxCompresse(string $contenu): string
    {
        $xmp = '<?xpacket begin="" id="W5M0MpCehiHzreSzNTczkc9d"?>'
            . '<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#">'
            . '<rdf:Description xmlns:pdfaid="http://www.aiim.org/pdfa/ns/id/" pdfaid:part="2" pdfaid:conformance="B"/>'
            . '</rdf:RDF></x:xmpmeta><?xpacket end="w"?>';
        $flux = (string) gzcompress($contenu);

        return "%PDF-1.7\n"
            . "1 0 obj\n<< /Type /Catalog /Metadata 2 0 R >>\nendobj\n"
            . "2 0 obj\n<< /Type /Metadata /Subtype /XML /Length " . strlen($xmp) . " >>\nstream\n$xmp\nendstream\nendobj\n"
            . "3 0 obj\n<< /Type /ObjStm /N 1 /First 0 /Filter /FlateDecode /Length " . strlen($flux) . " >>\n"
            . "stream\n$flux\nendstream\nendobj\n"
            . "trailer\n<< /Root 1 0 R >>\nstartxref\n0\n%%EOF\n";
    }
}
