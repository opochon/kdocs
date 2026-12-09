<?php

declare(strict_types=1);

namespace Ged\Tests\Classement;

use Ged\Classement\Regles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Oracle de la garde d'ÉMETTEUR sur la QUALITÉ DE PERSONNE (retour du test réel du 09.12.2026).
 *
 * Sur une décision MPUC de l'instance, « associé de la société Karbonic Sàrl » avait été retenu
 * comme émetteur : la mention de « société » faisait croire à une institution, et la phrase restait
 * sous le seuil de six mots. Une qualité de personne suivie d'un rattachement n'est jamais une
 * raison sociale — un nom d'entreprise ne se lit pas « Associé de… ».
 *
 * Cas fictifs : aucun nom réel de client.
 */
final class EmetteurPhraseTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function qualitesDePersonne(): array
    {
        return [
            'associe de la societe' => ['associé de la société Karbonic Sàrl'],
            'gerant de la fiduciaire' => ['Gérant de la fiduciaire Modèle'],
            'administratrice de' => ['Administratrice de la société Exemple SA'],
            'representant pour' => ['Représentant pour la société Exemple SA'],
            'avocat de l etude' => ['Avocat de l’étude Modèle'],
            'president du conseil' => ['Président du conseil d’administration de Exemple SA'],
            'mandataire chez' => ['Mandataire chez Exemple SA'],
            'avec article' => ['L’associé de la société Exemple Sàrl'],
        ];
    }

    #[DataProvider('qualitesDePersonne')]
    public function testUneQualiteDePersonneNEstJamaisUnEmetteur(string $propose): void
    {
        self::assertFalse(Regles::emetteurCredible($propose), $propose);
    }

    /** @return array<string, array{string}> */
    public static function raisonsSociales(): array
    {
        return [
            'forme juridique seule' => ['Karbonic Sàrl'],
            'forme avec ville' => ['Brico Dépôt Romandie SA'],
            'etude notariale' => ['Étude notariale Rochat & Fils'],
            'banque' => ['Banque Cantonale Neuchâteloise'],
            'administration' => ['Service des automobiles et de la navigation'],
            // Un nom d'entreprise qui CONTIENT une qualité de personne, sans rattachement au début.
            'qualite en milieu de nom' => ['Notaires Associés de la Côte'],
        ];
    }

    #[DataProvider('raisonsSociales')]
    public function testUneRaisonSocialeResteCredible(string $propose): void
    {
        self::assertTrue(Regles::emetteurCredible($propose), $propose);
    }
}
