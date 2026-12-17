<?php

declare(strict_types=1);

namespace Ged\Tests\Ui;

use Ged\Tests\Archivage\SupportArchivage;
use Ged\Ui\Maquette\FournisseurRecherche;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Oracle du fournisseur RECHERCHE (lot v5-brancher-fiche) : la seule clé
 * `res` de la maquette est rendue, chaque résultat porte le titre, le type,
 * l'émetteur, la date suisse et le DOSSIER réels, et l'extrait surligné vient
 * des segments du moteur.
 *
 * Base gedv2_test seulement, fonds éphémère, données synthétiques.
 */
final class MaquetteFournisseurRechercheTest extends TestCase
{
    use SupportArchivage;
    use ContratMaquette;

    protected function setUp(): void
    {
        $this->setUpArchivage();
    }

    protected function tearDown(): void
    {
        $this->tearDownArchivage();
    }

    public function testLesResultatsReelsRemplacentLesTextesFigesDeLaMaquette(): void
    {
        $jeton = bin2hex(random_bytes(3));
        $this->deposer('plan-maintenance-' . $jeton . '.txt', [
            'titre' => 'Plan fictif de maintenance ' . $jeton,
            'type' => 'Contrat',
            'emetteur' => 'Atelier Fictif SA',
            'date' => '2026-10-03',
            'texte' => 'Le présent plan de maintenance ' . $jeton . ' couvre le site principal.',
        ], 'Le présent plan de maintenance ' . $jeton . ' couvre le site principal.');

        $fournisseur = new FournisseurRecherche(dirname(__DIR__, 3));
        $valeurs = $fournisseur->valeurs($this->requete($jeton));

        $contrat = $this->clesContrat('Recherche');
        unset($valeurs['_meta']);
        self::assertSame($contrat, array_keys($valeurs));
        self::assertNotEmpty($valeurs['res'], 'le moteur réel rend le document déposé');
        $ligne = null;
        foreach ($valeurs['res'] as $candidate) {
            if (str_contains($candidate['titre'], $jeton)) {
                $ligne = $candidate;
            }
        }
        self::assertIsArray($ligne, 'le document déposé est dans les résultats');
        self::assertArrayHasKey($ligne['titre'], $fournisseur->liens, 'le titre pointe son document réel');
        self::assertGreaterThan(0, $fournisseur->liens[$ligne['titre']]);
        self::assertArrayHasKey($fournisseur->liens[$ligne['titre']], $fournisseur->miniatures, 'la vignette est un fait serveur');
        self::assertSame(
            ['titre', 'titre_segments', 'type', 'emetteur', 'date', 'chemin', 'avant', 'terme', 'apres', 'coul', 'style'],
            array_keys($ligne),
        );
        // Le titre est surligné LÀ OÙ le terme a été trouvé, sans rien inventer : les segments
        // recomposent exactement le titre, et le seul marqué est le terme cherché.
        self::assertSame($ligne['titre'], implode('', array_column($ligne['titre_segments'], 't')));
        $surlignes = array_values(array_filter($ligne['titre_segments'], static fn (array $s): bool => $s['hit']));
        self::assertNotEmpty($surlignes, 'le terme cherché est présent dans le titre');
        self::assertSame($jeton, mb_strtolower($surlignes[0]['t']));
        self::assertStringContainsString('Plan fictif de maintenance ' . $jeton, $ligne['titre']);
        self::assertSame('Contrat', $ligne['type']);
        self::assertStringStartsWith('Atelier Fictif SA', $ligne['emetteur']);
        self::assertMatchesRegularExpression('/^\d{2}\.\d{2}\.\d{4}$/', $ligne['date']);
        self::assertStringStartsWith('Documents ›', $ligne['chemin']);
        self::assertStringNotContainsString('.txt', $ligne['chemin'], 'le sous-titre est le dossier, pas le fichier');
        self::assertSame($jeton, mb_strtolower($ligne['terme']));
        self::assertStringContainsString('plan', mb_strtolower($ligne['avant'] . $ligne['apres']));
        self::assertMatchesRegularExpression('/^#[0-9a-f]{6}$/', $ligne['coul']);
        self::assertStringContainsString('kg-border-b-1px-solid-var-kg-surface-4', $ligne['style']);
    }

    public function testUnTermeSansVoyelleResteSurligneEnEntier(): void
    {
        // Régression : le nettoyage OCR jugeait « 7f3c9d21 » implausible (aucune voyelle)
        // et rognait le terme cherché, alors qu'il vient de l'utilisateur et doit rester entier.
        $jeton = '7f3c9d21';
        $this->deposer('jeton-hex-' . $jeton . '.txt', [
            'titre' => 'Plan fictif de maintenance ' . $jeton,
            'type' => 'Contrat',
            'emetteur' => 'Atelier Fictif SA',
            'date' => '2026-10-03',
            'texte' => 'Le présent plan de maintenance ' . $jeton . ' couvre le site principal.',
        ], 'Le présent plan de maintenance ' . $jeton . ' couvre le site principal.');

        $valeurs = (new FournisseurRecherche(dirname(__DIR__, 3)))->valeurs($this->requete($jeton));
        $ligne = null;
        foreach ($valeurs['res'] as $candidate) {
            if (str_contains($candidate['titre'], $jeton)) {
                $ligne = $candidate;
            }
        }
        self::assertIsArray($ligne, 'le document au jeton sans voyelle est dans les résultats');
        self::assertSame($jeton, mb_strtolower($ligne['terme']), 'le terme cherché reste surligné en entier');
    }

    public function testLExtraitRegroupeLesMotsTrouvesSansLesColler(): void
    {
        $jeton = bin2hex(random_bytes(3));
        $this->deposer('contrat-maintenance-' . $jeton . '.txt', [
            'titre' => 'Contrat de maintenance ' . $jeton,
            'type' => 'Contrat',
            'emetteur' => 'Atelier Fictif SA',
            'date' => '2026-10-03',
            'texte' => 'Le présent contrat de maintenance ' . $jeton . ' couvre les postes du site.',
        ], 'Le présent contrat de maintenance ' . $jeton . ' couvre les postes du site.');

        $valeurs = (new FournisseurRecherche(dirname(__DIR__, 3)))->valeurs($this->requete('contrat maintenance ' . $jeton));
        $ligne = null;
        foreach ($valeurs['res'] as $candidate) {
            if (str_contains($candidate['titre'], $jeton)) {
                $ligne = $candidate;
            }
        }
        self::assertIsArray($ligne);
        self::assertStringContainsString('contrat de maintenance', mb_strtolower($ligne['terme']));
        self::assertStringNotContainsString('contratmaintenance', mb_strtolower($ligne['terme']));
    }

    /**
     * Retour du 17.12 : « pelle » dans le texte d'un relevé tabulaire montre l'extrait surligné autour du
     * mot (jamais « Texte du document » sans extrait) ; un document qui ne contient que « appelle »
     * ne sort pas.
     */
    public function testUnMotDuTexteMontreSonExtraitSurligneEtUnSousMotNeSortPas(): void
    {
        $bruit = '01.10 1\'234.50 02.10 560.00 03.10 88.15 04.10 12.00 05.10 9\'000.00 06.10 45.20 ';
        $texteReleve = $bruit . 'Paiement Garage de la Pelle SA ' . $bruit . $bruit;
        $this->deposer('releve-pelle.txt', [
            'titre' => 'Relevé de compte Client Fictif', 'type' => 'Relevé', 'emetteur' => 'Banque Fictive SA',
            'date' => '2026-10-03', 'texte' => $texteReleve,
        ], $texteReleve);
        $this->deposer('courrier-appelle.txt', [
            'titre' => 'Courrier de la banque', 'type' => 'Courrier', 'emetteur' => 'Banque Fictive SA',
            'date' => '2026-10-04', 'texte' => 'Le conseiller vous appelle demain pour confirmer le rendez-vous.',
        ], 'Le conseiller vous appelle demain pour confirmer le rendez-vous.');

        $fournisseur = new FournisseurRecherche(dirname(__DIR__, 3));
        $valeurs = $fournisseur->valeurs($this->requete('pelle'));

        $titres = array_column($valeurs['res'], 'titre');
        self::assertSame(['Relevé de compte Client Fictif'], $titres, '« appelle » ne fait pas sortir le courrier');
        $ligne = $valeurs['res'][0];
        self::assertSame('pelle', mb_strtolower($ligne['terme']), 'le mot trouvé est surligné');
        self::assertStringContainsString('Garage de la', $ligne['avant'], 'l’extrait entoure le mot');
        self::assertStringContainsString('SA', $ligne['apres']);
        $id = $fournisseur->liens[$ligne['titre']];
        self::assertStringContainsString('Texte du document', $fournisseur->raisons[$id]['libelle']);
    }

    public function testUneRechercheSansResultatRendUneListeVideSansEchouer(): void
    {
        $valeurs = (new FournisseurRecherche(dirname(__DIR__, 3)))->valeurs($this->requete('zzzz-introuvable-fictif'));

        self::assertSame(['res', '_meta'], array_keys($valeurs));
        self::assertSame([], $valeurs['res']);
    }

    public function testLeCompteurLeTermeEtLaSourceSemblableViennentDuMoteur(): void
    {
        $jeton = bin2hex(random_bytes(3));
        $source = $this->deposer('source-semblable-' . $jeton . '.txt', [
            'titre' => 'Contrat source ' . $jeton,
            'type' => 'Contrat',
            'texte' => 'maintenance préventive ' . $jeton . ' des postes et serveurs',
        ], 'maintenance préventive ' . $jeton . ' des postes et serveurs');
        $this->deposer('voisin-semblable-' . $jeton . '.txt', [
            'titre' => 'Contrat voisin ' . $jeton,
            'type' => 'Contrat',
            'texte' => 'maintenance préventive ' . $jeton . ' des postes et serveurs',
        ], 'maintenance préventive ' . $jeton . ' des postes et serveurs');

        $fournisseur = new FournisseurRecherche(dirname(__DIR__, 3));
        $fournisseur->valeurs($this->requete('maintenance ' . $jeton));

        self::assertSame('maintenance ' . $jeton, $fournisseur->q, 'le terme réel remplace le texte figé');
        self::assertGreaterThan(0, $fournisseur->total, 'le compteur vient du moteur');
        self::assertMatchesRegularExpression('/^[0-9]+,[0-9]{2}$/', $fournisseur->duree);

        $semblable = new FournisseurRecherche(dirname(__DIR__, 3));
        $semblable->valeurs($this->requete('', ['semblable' => $source]));

        self::assertIsArray($semblable->semblable);
        self::assertSame($source, $semblable->semblable['id']);
        self::assertNotSame('', $semblable->semblable['titre']);
    }

    /** @param array<string, mixed> $parametres */
    private function requete(string $q, array $parametres = []): \Psr\Http\Message\ServerRequestInterface
    {
        return (new ServerRequestFactory())->createServerRequest('GET', '/recherche')
            ->withQueryParams(['q' => $q] + $parametres)
            ->withAttribute('ged.session', [
                'utilisateur' => 'testeur@gedv2.test', 'compte' => null,
                'permissions' => ['*'], 'csrf' => 'jeton-test',
            ]);
    }
}
