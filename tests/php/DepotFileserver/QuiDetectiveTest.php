<?php

declare(strict_types=1);

namespace Ged\Tests\DepotFileserver;

use Ged\Config;
use Ged\DepotFileserver\QuiDetective;
use PHPUnit\Framework\TestCase;

/**
 * Identification sans activer l'audit Windows : propriétaire du fichier (création, certain),
 * verrou Office ~$ (modification, probable), session connue unique (probable). Un compte
 * technique ou deux sessions concurrentes ne produisent jamais un nom.
 */
final class QuiDetectiveTest extends TestCase
{
    private string $bac;
    /** @var array<string, string|false> */
    private array $envAvant = [];

    protected function setUp(): void
    {
        $this->bac = SupportDepot::dossier('qui-detective');
    }

    protected function tearDown(): void
    {
        foreach ($this->envAvant as $cle => $avant) {
            $avant === false ? putenv($cle) : putenv($cle . '=' . $avant);
        }
        SupportDepot::supprimer($this->bac);
    }

    public function testLaCreationRetientLeProprietaireDuFichierCommeCertain(): void
    {
        $fichier = $this->bac . '/01 Fournisseurs/Facture.pdf';
        SupportDepot::ecrire($fichier, 'contenu');
        $detective = new QuiDetective(null, static fn (string $absolu): string => 'WAELTISA\Stephane');

        $identite = $detective->pourCreation($fichier);

        self::assertSame('stephane', $identite['qui'] ?? null);
        self::assertSame('certain', $identite['qui_certitude'] ?? null);
        self::assertSame('proprietaire_ntfs', $identite['qui_source'] ?? null);
    }

    public function testUnCompteTechniqueNestJamaisPresenteCommeUnePersonne(): void
    {
        $fichier = $this->bac . '/Facture.pdf';
        SupportDepot::ecrire($fichier, 'contenu');
        $detective = new QuiDetective(null, static fn (string $absolu): string => 'NT AUTHORITY\SYSTEM');

        self::assertSame([], $detective->pourCreation($fichier));
        self::assertSame([], $detective->pourModification($fichier));
    }

    public function testUnVerrouOfficeNommeLEditeurEnProbable(): void
    {
        $fichier = $this->bac . '/Facture.xlsx';
        SupportDepot::ecrire($fichier, 'contenu');
        SupportDepot::ecrire($this->bac . '/~$Facture.xlsx', 'C:\Users\Valerie\AppData\Roaming\Microsoft\Excel\Facture.xlsx');
        $detective = new QuiDetective();

        $identite = $detective->pourModification($fichier);

        self::assertSame('valerie', $identite['qui'] ?? null);
        self::assertSame('probable', $identite['qui_certitude'] ?? null);
        self::assertSame('verrou_office', $identite['qui_source'] ?? null, 'un verrou Office est une présomption, pas une preuve');
    }

    public function testUnVerrouOfficeSansCheminUtiliseLesComptesConnus(): void
    {
        $fichier = $this->bac . '/Classeur.xlsx';
        SupportDepot::ecrire($fichier, 'contenu');
        // Contenu UTF-16LE brut comme l'écrit Office, sans chemin de profil.
        SupportDepot::ecrire($this->bac . '/~$Classeur.xlsx', (string) mb_convert_encoding('david', 'UTF-16LE', 'UTF-8'));
        $detective = new QuiDetective(null, null, ['david', 'catherine']);

        $identite = $detective->pourModification($fichier);

        self::assertSame('david', $identite['qui'] ?? null);
        self::assertSame('probable', $identite['qui_certitude'] ?? null);
        self::assertSame('verrou_office', $identite['qui_source'] ?? null);
    }

    public function testUneSeuleSessionConnueProposeSonCompteEnProbable(): void
    {
        $securite = $this->bac . '/securite';
        SupportDepot::ecrire($securite . '/sessions/session-1.json', (string) json_encode([
            'utilisateur' => 'Catherine@waeltisa.lan',
            'compte' => null,
            'permissions' => ['workflow.transition'],
            'csrf' => 'x',
            'cree_le' => time(),
            'expire_le' => time() + 600,
        ]));
        $this->envAvant['SECURITE_DOSSIER'] = getenv('SECURITE_DOSSIER');
        putenv('SECURITE_DOSSIER=' . $securite);
        $config = new Config(dirname(__DIR__, 3));
        $detective = new QuiDetective($config);

        $identite = $detective->pourSessionUnique();

        self::assertSame('catherine', $identite['qui'] ?? null);
        self::assertSame('probable', $identite['qui_certitude'] ?? null);
        self::assertSame('session_connue', $identite['qui_source'] ?? null);

        SupportDepot::ecrire($securite . '/sessions/session-2.json', (string) json_encode([
            'utilisateur' => 'stephane@waeltisa.lan',
            'expire_le' => time() + 600,
        ]));
        self::assertSame([], (new QuiDetective($config))->pourSessionUnique(),
            'deux sessions concurrentes : aucun nom n’est attribué au hasard');
    }
}
