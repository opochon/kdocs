<?php

declare(strict_types=1);

namespace Ged\Tests\Apprentissage;

use Ged\Classement\ApprentissageRegles\DepotRegles;
use Ged\Classement\ApprentissageRegles\RegleApprise;
use Ged\Classement\ApprentissageRegles\Service;
use Ged\Classement\ClasseurGed;
use Ged\Classement\ClientIaNul;
use Ged\Classement\Correspondances;
use Ged\Socle\DepotFichiers;
use Ged\Ui\ATraiter;
use PHPUnit\Framework\TestCase;

/**
 * Oracle du parcours d'apprentissage : analyse → règles proposées → Valider / Modifier / Refuser.
 * Une règle validée devient une correspondance réelle appliquée aux pièces « À traiter » (sans
 * déplacement) et aux nouvelles pièces ; une règle refusée ou modifiée reste toujours tracée.
 */
final class ServiceApprentissageTest extends TestCase
{
    use SupportApprentissage;

    protected function setUp(): void
    {
        $this->setUpApprentissage();
    }

    public function testUneAnalyseStockeDesReglesProposeesEtNeSupprimeJamaisLesDecisions(): void
    {
        $this->corpusWaelti();
        $service = new Service($this->config, $this->pdo);

        $premiere = $service->analyser('', 'testeur');
        $regles = (new DepotRegles($this->config))->regles();
        self::assertCount(3, $regles);
        self::assertFileExists($this->storageTest . '/.ged/apprentissage.json');
        foreach ($regles as $regle) {
            self::assertSame('proposee', $regle['etat']);
        }

        $delta = $this->trouver($regles, ['emetteur' => 'Delta'], 'Fournisseurs/Delta/{année}');
        $contrat = $this->trouver($regles, ['type' => 'Contrat', 'emetteur' => 'Hornbach'], '09');
        $facture = $this->trouver($regles, ['type' => 'Facture', 'emetteur' => 'Hornbach'], 'Fournisseurs/Hornbach/{année}');
        self::assertNotNull($delta);
        self::assertNotNull($contrat);
        self::assertNotNull($facture);

        $service->valider((string) $delta['id'], 'testeur');
        $service->refuser((string) $contrat['id'], 'testeur');
        $service->modifier((string) $facture['id'], [
            'nom' => 'Factures Hornbach modifiées',
            'condition_type' => 'Facture',
            'condition_emetteur' => 'Hornbach',
            'action_dossier' => 'Fournisseurs/Hornbach/Docs/{année}',
        ], 'testeur');

        $seconde = $service->analyser('', 'testeur');
        $apres = (new DepotRegles($this->config))->regles();
        self::assertCount(3, $apres, 'une nouvelle analyse ne crée aucun doublon et ne supprime rien');

        $deltaApres = $this->parId($apres, (string) $delta['id']);
        self::assertNotNull($deltaApres);
        self::assertSame('validee', $deltaApres['etat'], 'la validation humaine survit à la ré-analyse');
        self::assertNotEmpty($deltaApres['correspondances_ids']);

        $contratApres = $this->parId($apres, (string) $contrat['id']);
        self::assertNotNull($contratApres);
        self::assertSame('refusee', $contratApres['etat'], 'le refus humain survit à la ré-analyse');

        $factureApres = $this->parId($apres, (string) $facture['id']);
        self::assertNotNull($factureApres);
        self::assertSame('proposee', $factureApres['etat']);
        self::assertTrue($factureApres['modifiee']);
        self::assertSame('Factures Hornbach modifiées', $factureApres['nom']);
        self::assertSame('Fournisseurs/Hornbach/Docs/{année}', RegleApprise::actionDossier($factureApres));
        self::assertNotEmpty($seconde['regles']);
    }

    public function testValiderUneRegleCreeUneCorrespondanceReelleEtReproposeSansDeplacer(): void
    {
        $this->corpusWaelti();
        $service = new Service($this->config, $this->pdo);
        $service->analyser('', 'testeur');
        $regle = $this->trouver(
            (new DepotRegles($this->config))->regles(),
            ['type' => 'Facture', 'emetteur' => 'Hornbach'],
            'Fournisseurs/Hornbach/{année}',
        );
        self::assertNotNull($regle);

        $texte = "Hornbach AG\nFACTURE N° H99\nDate : 10.04.2026\nTotal TTC CHF 150.00\n";
        $documentId = $this->deposerAControler([
            'titre' => 'Facture Hornbach à traiter',
            'type' => 'Facture',
            'emetteur' => 'Hornbach',
            'date' => '2026-04-10',
            'statut' => 'a_controler',
            'texte' => $texte,
            'classement' => ['source' => 'regle', 'confiance' => 0.5, 'preuve' => 'suggestion initiale'],
        ], $texte);
        $depot = new DepotFichiers($this->config);
        $avant = $depot->fiche($documentId);
        self::assertNotNull($avant);
        $cheminAvant = (string) $avant['chemin_relatif'];

        $resultat = $service->valider((string) $regle['id'], 'testeur');

        self::assertSame('validee', $resultat['regle']['etat']);
        self::assertSame(1, $resultat['reproposees']);
        $correspondances = (new Correspondances($this->config))->regles();
        $reelle = null;
        foreach ($correspondances as $correspondance) {
            if (($correspondance['champ'] ?? '') === 'dossier'
                && ($correspondance['valeur'] ?? '') === 'Fournisseurs/Hornbach/{année}') {
                $reelle = $correspondance;
            }
        }
        self::assertNotNull($reelle, 'la règle validée devient une correspondance réelle');
        self::assertSame('Facture', $reelle['condition_type']);
        self::assertSame('Hornbach', $reelle['emetteur']);
        self::assertSame('testeur', $reelle['auteur']);
        self::assertTrue($reelle['actif']);

        $apres = $depot->fiche($documentId);
        self::assertNotNull($apres);
        self::assertSame('a_controler', (string) $apres['statut'], 'ré-proposer ne valide et ne range rien');
        self::assertSame($cheminAvant, (string) $apres['chemin_relatif'], 'aucun fichier n’est déplacé');
        $meta = is_string($apres['meta'] ?? null) ? (json_decode((string) $apres['meta'], true) ?: []) : (array) ($apres['meta'] ?? []);
        self::assertSame('Fournisseurs/Hornbach/2026', (string) ($meta['dossier'] ?? ''), '{année} est résolu');
        self::assertSame('correspondance', (string) ($meta['classement']['source'] ?? ''));
        self::assertContains((string) $reelle['id'], array_map('strval', (array) ($meta['classement']['regles'] ?? [])));

        $donnees = (new ATraiter($this->config, $this->pdo))->donnees(['doc' => $documentId], 'jeton');
        $courant = $donnees['courant'];
        self::assertNotEmpty($courant['regles_proposition'], 'la pièce affiche la règle qui a produit sa proposition');
        self::assertStringContainsString('Hornbach', (string) $courant['regle_resume']);
        self::assertStringContainsString('Facture', (string) $courant['regle_resume']);
        self::assertSame((string) $reelle['id'],
            (string) ($courant['suggestions_par_champ']['dossier']['regle_id'] ?? ''));

        $gabarit = (string) file_get_contents(dirname(__DIR__, 3) . '/templates/maquette/pages/ATraiter.twig');
        self::assertStringContainsString('data-testid="regle-proposition"', $gabarit);
        self::assertStringContainsString('data-testid="regle-piece-', $gabarit);

        $classeur = new ClasseurGed($this->config, $this->pdo, new ClientIaNul());
        $nouvelle = $classeur->proposer($texte, [], 'nouvelle-facture.pdf');
        self::assertSame('Fournisseurs/Hornbach/2026', $nouvelle['dossier'],
            'une nouvelle pièce reçoit le dossier de la règle validée');
        self::assertSame('regle', $nouvelle['suggestions'][1]['source'] ?? '');
        self::assertSame((string) $reelle['id'], $nouvelle['suggestions'][1]['regle_id'] ?? '');
    }

    public function testModifierUneRegleValideeMetAJourLaCorrespondanceSansDoublonPuisRefuserLaDesactive(): void
    {
        $this->corpusWaelti();
        $service = new Service($this->config, $this->pdo);
        $service->analyser('', 'testeur');
        $regle = $this->trouver(
            (new DepotRegles($this->config))->regles(),
            ['emetteur' => 'Delta'],
            'Fournisseurs/Delta/{année}',
        );
        self::assertNotNull($regle);
        $validee = $service->valider((string) $regle['id'], 'testeur');
        $idCorrespondance = (string) (($validee['regle']['correspondances_ids'] ?? [])[0] ?? '');
        self::assertNotSame('', $idCorrespondance);

        $modifiee = $service->modifier((string) $regle['id'], [
            'nom' => 'Factures Delta archivées',
            'condition_type' => '',
            'condition_emetteur' => 'Delta',
            'action_dossier' => 'Fournisseurs/Delta/Archive/{année}',
        ], 'testeur');
        self::assertSame('validee', $modifiee['regle']['etat']);

        $correspondances = new Correspondances($this->config);
        $actives = array_values(array_filter($correspondances->regles(), static fn (array $r): bool =>
            $r['actif'] && $r['champ'] === 'dossier' && $r['valeur'] === 'Fournisseurs/Delta/Archive/{année}'));
        self::assertCount(1, $actives, 'modifier une règle validée ne duplique pas la correspondance');
        self::assertSame($idCorrespondance, $actives[0]['id'], 'l’identifiant de la correspondance reste stable');
        self::assertSame('Delta', $actives[0]['emetteur']);

        $refusee = $service->refuser((string) $regle['id'], 'testeur');
        self::assertSame('refusee', $refusee['etat']);
        $relue = $correspondances->trouver($idCorrespondance);
        self::assertNotNull($relue);
        self::assertFalse($relue['actif'], 'refuser désactive la correspondance sans la supprimer');
        self::assertNotSame('', (string) $relue['desactive_le']);

        $revalidee = $service->valider((string) $regle['id'], 'testeur');
        self::assertSame('validee', $revalidee['regle']['etat']);
        $reactivee = $correspondances->trouver($idCorrespondance);
        self::assertNotNull($reactivee);
        self::assertTrue($reactivee['actif'], 'une règle refusée peut être revalidée plus tard');
        self::assertSame('Fournisseurs/Delta/Archive/{année}', $reactivee['valeur']);
    }

    public function testRefuserUneRegleProposeeNeCreeAucuneCorrespondance(): void
    {
        $this->corpusWaelti();
        $service = new Service($this->config, $this->pdo);
        $service->analyser('', 'testeur');
        $regle = $this->trouver(
            (new DepotRegles($this->config))->regles(),
            ['type' => 'Contrat', 'emetteur' => 'Hornbach'],
            '09',
        );
        self::assertNotNull($regle);

        $refusee = $service->refuser((string) $regle['id'], 'testeur');

        self::assertSame('refusee', $refusee['etat']);
        self::assertNotSame('', $refusee['refusee_le']);
        self::assertSame([], (new Correspondances($this->config))->regles());
        self::assertNotNull((new DepotRegles($this->config))->trouver((string) $regle['id']),
            'la règle refusée reste dans le registre');
    }

    public function testModifierRefuseUnDossierDangereuxOuSansCondition(): void
    {
        $this->corpusWaelti();
        $service = new Service($this->config, $this->pdo);
        $service->analyser('', 'testeur');
        $regle = $this->trouver(
            (new DepotRegles($this->config))->regles(),
            ['emetteur' => 'Delta'],
            'Fournisseurs/Delta/{année}',
        );
        self::assertNotNull($regle);

        try {
            $service->modifier((string) $regle['id'], ['action_dossier' => '../evasion/{année}'], 'testeur');
            self::fail('un dossier avec « .. » doit être refusé');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('dossier invalide', $e->getMessage());
        }

        try {
            $service->modifier((string) $regle['id'], [
                'condition_type' => '', 'condition_emetteur' => '',
            ], 'testeur');
            self::fail('une règle sans condition doit être refusée');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('au moins une condition', $e->getMessage());
        }
    }

    /**
     * @param list<array<string, mixed>> $regles
     * @param array<string, string> $conditions
     * @return array<string, mixed>|null
     */
    private function trouver(array $regles, array $conditions, string $dossier): ?array
    {
        foreach ($regles as $regle) {
            if (RegleApprise::actionDossier($regle) !== $dossier) {
                continue;
            }
            $trouve = true;
            foreach ($conditions as $champ => $valeur) {
                if (RegleApprise::condition($regle, $champ) !== $valeur) {
                    $trouve = false;
                    break;
                }
            }
            if ($trouve) {
                return $regle;
            }
        }

        return null;
    }

    /**
     * @param list<array<string, mixed>> $regles
     * @return array<string, mixed>|null
     */
    private function parId(array $regles, string $id): ?array
    {
        foreach ($regles as $regle) {
            if ((string) $regle['id'] === $id) {
                return $regle;
            }
        }

        return null;
    }

    /** @param array<string, mixed> $meta */
    private function deposerAControler(array $meta, string $texte): int
    {
        $source = sys_get_temp_dir() . '/gedv2-appr-src-' . bin2hex(random_bytes(4)) . '.txt';
        file_put_contents($source, $texte);
        $id = (new DepotFichiers($this->config))->deposer($source, $meta);
        @unlink($source);

        return $id;
    }
}
