<?php

declare(strict_types=1);

namespace Ged\Tests\Classement;

use Ged\Classement\PropositionDocument;
use PHPUnit\Framework\TestCase;

/**
 * Oracle de la SOURCE UNIQUE de proposition (lot v4-coherence).
 *
 * Le `.meta.json` fait foi ; les colonnes de l'index n'en sont qu'une copie reconstructible. Une seule
 * méthode rend la proposition et tous les écrans la lisent : aucun écran ne recompose un type, une date
 * ou un dossier à partir d'une autre source.
 */
final class PropositionDocumentTest extends TestCase
{
    /** @return array<string, mixed> */
    private function ligne(array $meta, array $colonnes = []): array
    {
        return $colonnes + [
            'id' => 7,
            'chemin_relatif' => '2026/Facture/Ancien_Dossier/confirmation.pdf',
            'nom' => 'confirmation.pdf',
            'titre' => 'Copie index périmée',
            'type' => 'Facture',
            'emetteur' => null,
            'date_document' => null,
            'meta' => json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ];
    }

    public function testLesMetadonneesFontFoiSurLaColonneDIndex(): void
    {
        $proposition = PropositionDocument::depuisLigne($this->ligne([
            'titre' => 'Confirmation de commande 4471',
            'type' => 'Décision',
            'emetteur' => 'Bricolage Fictif SA',
            'date' => '2026-03-04',
            'raison' => 'proposition IA corroborée par le texte',
            'classement' => ['source' => 'ia', 'confiance' => 0.91, 'preuve' => 'objet « confirmation de commande »'],
        ]));

        self::assertSame('Décision', $proposition['type'], 'le type du .meta.json gagne sur la colonne');
        self::assertSame('Bricolage Fictif SA', $proposition['emetteur']);
        self::assertSame('2026-03-04', $proposition['date']);
        self::assertSame('Confirmation de commande 4471', $proposition['titre']);
        self::assertSame('2026/Décision/Bricolage_Fictif_SA', $proposition['dossier']);
        self::assertSame(0.91, $proposition['score']);
        self::assertSame(91, $proposition['confiance']);
        self::assertSame('ia', $proposition['source']);
        self::assertSame('objet « confirmation de commande »', $proposition['preuve']);
        self::assertSame('proposition IA corroborée par le texte', $proposition['raison']);
        self::assertSame([], $proposition['manques'], 'une proposition complète ne manque de rien');
    }

    public function testUneMetadonneeAbsenteRetombeSurLaColonnePuisSeNommeManquante(): void
    {
        $proposition = PropositionDocument::depuisLigne($this->ligne([
            'titre' => 'Document sans date',
        ], ['emetteur' => 'Fournisseur Fictif SA']));

        self::assertSame('Facture', $proposition['type'], 'colonne de repli quand le dossier ne dit rien');
        self::assertSame('Fournisseur Fictif SA', $proposition['emetteur']);
        self::assertSame('', $proposition['date']);
        self::assertSame('aucune proposition automatique', $proposition['raison'],
            'sans proposition, la raison le dit — jamais une raison inventée');
        self::assertNull($proposition['score']);
        self::assertNull($proposition['confiance']);
        self::assertSame(['date'], $proposition['manques'], 'la date manquante est nommée');
        self::assertSame('Sans_date/Facture/Fournisseur_Fictif_SA', $proposition['dossier']);
    }

    public function testEmetteurVideEtDateVideSontDeuxManquesNommes(): void
    {
        $proposition = PropositionDocument::depuisLigne($this->ligne(['titre' => 'Pièce incomplète']));

        self::assertSame(['date', 'emetteur'], $proposition['manques']);
        self::assertSame('Sans_date/Facture/Emetteur_a_identifier', $proposition['dossier']);
    }

    public function testUnTitreTechniqueNeRemplaceJamaisUnTitreLisible(): void
    {
        $proposition = PropositionDocument::depuisLigne($this->ligne([], ['titre' => '2026.10.01']));

        self::assertSame('confirmation.pdf', $proposition['titre'],
            'un titre purement technique laisse le nom du fichier comme dernier recours lisible');
    }
}
