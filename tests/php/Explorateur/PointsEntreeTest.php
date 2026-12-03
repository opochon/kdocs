<?php

declare(strict_types=1);

namespace Ged\Tests\Explorateur;

use Ged\Explorateur\Arbre;
use Ged\Explorateur\ErreurExplorateur;
use Ged\Explorateur\Fiche;
use Ged\Explorateur\Liste;
use Ged\Securite\DroitsRoutes;
use PHPUnit\Framework\TestCase;

/**
 * Oracle des points d'entrée JSON de l'explorateur : arbre chargé à la demande, liste paginée et triée
 * côté serveur, facettes avec comptes, recherche, fiche `.meta.json`, droits de dossier DANS la requête,
 * et erreurs nommées. Chaque test vise un comportement observable, jamais une méthode interne.
 */
final class PointsEntreeTest extends TestCase
{
    use SupportExplorateur;

    protected function setUp(): void
    {
        $this->setUpExplorateur();
    }

    protected function tearDown(): void
    {
        $this->tearDownExplorateur();
    }

    public function testArbreChargeLesEnfantsDUnNoeudSeulement(): void
    {
        $this->semerCorpusDeBase();
        $prefixe = $this->prefixe();

        $racine = $this->getJson('/explorateur/arbre');
        self::assertSame('', $racine['dossier']);
        $enfants = array_column($racine['enfants'], 'nom');
        self::assertContains($prefixe, $enfants, 'le préfixe du test est un enfant de la racine');

        $noeud = $this->getJson('/explorateur/arbre?dossier=' . rawurlencode($prefixe . '/2026'));
        self::assertSame($prefixe . '/2026', $noeud['dossier']);
        $noms = array_column($noeud['enfants'], 'nom');
        self::assertSame(['Contrat', 'Facture'], $noms, 'seuls les enfants DIRECTS du nœud sont rendus');
        $comptes = array_column($noeud['enfants'], 'compte', 'nom');
        self::assertSame(1, $comptes['Contrat']);
        self::assertSame(3, $comptes['Facture'], 'un dossier compte tout son sous-arbre');
        self::assertNotContains('Archive', $noms, 'un petit-enfant ne remonte pas au niveau du parent');
    }

    public function testCategoriesSontCompteesParLIndex(): void
    {
        $this->semerCorpusDeBase();

        $categories = $this->getJson('/explorateur/categories?dossier=' . rawurlencode($this->prefixe()));
        $comptes = array_column($categories['categories'], 'compte', 'valeur');
        self::assertSame(3, $comptes['Facture']);
        self::assertSame(1, $comptes['Contrat']);
        self::assertSame(1, $comptes['Recu']);
    }

    public function testListePagineeEtTrieeParLeServeur(): void
    {
        $this->semerCorpusDeBase();
        $dossier = rawurlencode($this->prefixe() . '/2026/Facture');

        $page1 = $this->getJson('/explorateur/liste?dossier=' . $dossier . '&taille=2&page=1&tri=date_asc');
        self::assertSame(3, $page1['total']);
        self::assertSame(2, $page1['taille']);
        self::assertSame(2, $page1['pages']);
        self::assertSame(2, count($page1['documents']));
        self::assertSame('2025-03-02', $page1['documents'][0]['date']);
        self::assertSame('2026-01-10', $page1['documents'][1]['date']);

        $page2 = $this->getJson('/explorateur/liste?dossier=' . $dossier . '&taille=2&page=2&tri=date_asc');
        self::assertCount(1, $page2['documents']);
        self::assertSame('2026-02-01', $page2['documents'][0]['date']);

        $borne = $this->getJson('/explorateur/liste?taille=10000&page=0');
        self::assertSame(200, $borne['taille'], 'la taille de page est bornée par le serveur');
        self::assertSame(1, $borne['page'], 'la page est bornée à 1');
    }

    public function testFacettesAvecComptes(): void
    {
        $this->semerCorpusDeBase();

        $donnees = $this->getJson('/explorateur/liste?dossier=' . rawurlencode($this->prefixe()) . '&taille=2');
        $facettes = $donnees['facettes'];
        self::assertSame(3, $this->compteFacette($facettes['type'], 'Facture'));
        self::assertSame(1, $this->compteFacette($facettes['type'], 'Contrat'));
        self::assertSame(3, $this->compteFacette($facettes['emetteur'], 'Atelier A'));
        self::assertSame(3, $this->compteFacette($facettes['annee'], 2026));
        self::assertSame(2, $this->compteFacette($facettes['annee'], 2025));
        self::assertSame(4, $this->compteFacette($facettes['statut'], 'valide'));
        self::assertSame(3, $this->compteFacette($facettes['etiquettes'], 'comptable'));
        self::assertSame(2, $this->compteFacette($facettes['etiquettes'], 'urgent'));
    }

    public function testRecherchePleinTexteEtFiltre(): void
    {
        $corpus = $this->semerCorpusDeBase();

        $trouve = $this->getJson('/explorateur/liste?q=maintenance');
        self::assertSame(2, $trouve['total']);
        $ids = array_column($trouve['documents'], 'id');
        self::assertContains($corpus['facture1'], $ids);
        self::assertContains($corpus['contrat1'], $ids);

        $filtre = $this->getJson('/explorateur/liste?q=maintenance&type=Contrat');
        self::assertSame(1, $filtre['total']);
        self::assertSame($corpus['contrat1'], $filtre['documents'][0]['id']);

        $vide = $this->getJson('/explorateur/liste?q=zzzintrouvable');
        self::assertSame(0, $vide['total']);
        self::assertSame([], $vide['documents']);
    }

    public function testFicheResumeLitLeMetaJsonEtDonneLesLiens(): void
    {
        $corpus = $this->semerCorpusDeBase();

        $fiche = $this->getJson('/explorateur/document/' . $corpus['facture1']);
        self::assertSame('Facture F-001', $fiche['titre']);
        self::assertSame('Facture', $fiche['type']);
        self::assertSame('Atelier A', $fiche['emetteur']);
        self::assertSame('F-001', $fiche['champs']['reference'], 'les champs viennent du .meta.json voisin');
        self::assertSame('/documents/' . $corpus['facture1'] . '/miniature', $fiche['rendu']['miniature']);
        self::assertSame('/documents/' . $corpus['facture1'] . '/fichier', $fiche['rendu']['url'],
            'un format rendu par le navigateur reçoit les octets originaux');
        self::assertSame('/documents/' . $corpus['facture1'] . '/apercu', $fiche['rendu']['apercu']);
        self::assertSame('texte', $fiche['rendu']['moteur']);
    }

    public function testLesDroitsDeDossierSontDansLaRequete(): void
    {
        $corpus = $this->semerCorpusDeBase();
        $compte = $this->compteAvecRefusContrat();
        $prefixe = $this->prefixe();

        $liste = (new Liste($this->config(), $compte['compte'], false))->donnees(['dossier' => $prefixe]);
        $ids = array_column($liste['documents'], 'id');
        self::assertNotContains($corpus['contrat1'], $ids, 'un refus explicite de lecture retire le document');
        self::assertContains($corpus['facture1'], $ids);
        self::assertSame(4, $liste['total'], 'le total partage le même périmètre que la liste');
        self::assertSame(0, $this->compteFacette($liste['facettes']['type'], 'Contrat'));

        $arbre = (new Arbre($this->config(), $compte['compte'], false))->enfants($prefixe . '/2026');
        self::assertNotContains('Contrat', array_column($arbre['enfants'], 'nom'), 'l’arbre ne montre pas un dossier refusé');

        $this->expectException(ErreurExplorateur::class);
        (new Fiche($this->config(), $compte['compte'], false))->donnees($corpus['contrat1']);
    }

    public function testErreursNommeesEtPermissionsDeclarees(): void
    {
        self::assertSame('documents:lire', DroitsRoutes::permissionPour('GET', '/explorateur'));
        self::assertSame('documents:lire', DroitsRoutes::permissionPour('GET', '/explorateur/arbre'));
        self::assertSame('documents:lire', DroitsRoutes::permissionPour('GET', '/explorateur/liste'));
        self::assertSame('documents:lire', DroitsRoutes::permissionPour('GET', '/explorateur/categories'));
        self::assertSame('documents:lire', DroitsRoutes::permissionPour('GET', '/explorateur/document/204'));

        [$code, $corps] = $this->get('/explorateur/arbre?dossier=' . rawurlencode('../secret'));
        self::assertSame(400, $code, $corps);
        $erreur = json_decode($corps, true);
        self::assertIsArray($erreur);
        self::assertArrayHasKey('etape', $erreur);
        self::assertArrayHasKey('cause', $erreur);
        self::assertArrayHasKey('reference', $erreur);

        [$code, $corps] = $this->get('/explorateur/document/999999');
        self::assertSame(404, $code, $corps);
        $erreur = json_decode($corps, true);
        self::assertIsArray($erreur);
        self::assertSame('document introuvable', $erreur['cause']);
    }

    /**
     * @param list<array{valeur:string|int, compte:int}> $facette
     */
    private function compteFacette(array $facette, string|int $valeur): int
    {
        foreach ($facette as $entree) {
            if ((string) $entree['valeur'] === (string) $valeur) {
                return (int) $entree['compte'];
            }
        }

        return 0;
    }
}
