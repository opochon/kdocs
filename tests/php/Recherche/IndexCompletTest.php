<?php

declare(strict_types=1);

namespace Ged\Tests\Recherche;

use Ged\Recherche\IndexPleinTexte;
use Ged\Recherche\Requete;
use Ged\Socle\DepotFichiers;
use PHPUnit\Framework\TestCase;

/**
 * Oracle roc2-1 : aucun document RANGÉ ne manque à l'index. La recette 0.7.0-rc2 ne trouvait qu'un
 * document sur trois pour « castorama » alors que les trois l'avaient dans leur TITRE ; « brico »
 * marchait. Le test dépose trois pièces et cherche SANS lancer le planificateur : chaque document
 * rangé doit déjà être cherchable par son titre, par son ÉMETTEUR et par son texte.
 *
 * Deuxième défaut possible (limite de lot, index jamais alimenté) : la reconstruction complète doit
 * rendre un bilan et réindexer tout le fonds depuis le dossier.
 */
final class IndexCompletTest extends TestCase
{
    use SupportRecherche;

    private string $jeton;

    protected function setUp(): void
    {
        $this->setUpRecherche();
        $this->jeton = bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        $this->tearDownRecherche();
    }

    /** Dépose une pièce synthétique par le contrat du Socle ; rend son identifiant d'index. */
    private function deposer(string $titre, string $emetteur, string $texte, string $type = 'Facture'): int
    {
        $source = sys_get_temp_dir() . '/gedv2-index-complet-' . bin2hex(random_bytes(5)) . '.txt';
        file_put_contents($source, $texte);

        try {
            return (new DepotFichiers($this->config))->deposer($source, [
                'titre' => $titre . ' ' . $this->jeton,
                'type' => $type,
                'emetteur' => $emetteur,
                'date' => '2026-10-01',
                'texte' => $texte,
                'statut' => 'valide',
            ]);
        } finally {
            @unlink($source);
        }
    }

    public function testTroisDocumentsAvecCastoramaDansLeTitreSontTrouvesSansPasserParLePlanificateur(): void
    {
        $titres = [
            $this->deposer('Castorama facture 001', 'Castorama SA', 'achat de bricolage'),
            $this->deposer('Castorama facture 002', 'Fournisseur Fictif', 'achat de matériel'),
            $this->deposer('Castorama facture 003', 'Fournisseur Fictif', 'achat de peinture'),
        ];
        self::assertCount(3, $titres);

        $resultat = $this->moteur()->rechercher(new Requete('castorama'));

        self::assertNull($resultat->erreur?->cause);
        self::assertSame(3, $resultat->total, 'les trois documents du fonds sont dans l’index');
        $obtenus = array_values(array_unique(array_map(static fn ($t): string => $t->titre, $resultat->trouvailles)));
        sort($obtenus);
        $attendus = [
            'Castorama facture 001 ' . $this->jeton,
            'Castorama facture 002 ' . $this->jeton,
            'Castorama facture 003 ' . $this->jeton,
        ];
        sort($attendus);
        self::assertSame($attendus, $obtenus);
    }

    public function testUnEmetteurAbsentDuTitreEtDuTexteEstCherchable(): void
    {
        $this->deposer('Note diverse', 'Quincaillerie Fictive SA', 'aucun mot du nom dans le corps');

        $resultat = $this->moteur()->rechercher(new Requete('quincaillerie'));

        self::assertNull($resultat->erreur?->cause);
        self::assertSame(1, $resultat->total, 'l’émetteur fait partie du périmètre indexé');
        self::assertSame('Note diverse ' . $this->jeton, $resultat->trouvailles[0]->titre);
    }

    public function testLaReconstructionCompleteRendUnBilanEtReindexeToutLeFonds(): void
    {
        $this->deposer('Castorama un', 'Castorama SA', 'brico un');
        $this->deposer('Castorama deux', 'Castorama SA', 'brico deux');
        $this->deposer('Castorama trois', 'Castorama SA', 'brico trois');

        // Panne simulée : l'index a perdu toutes ses lignes, le fonds reste intact.
        $this->pdo->exec('DELETE FROM recherche_textes');
        $bilan = IndexPleinTexte::depuis($this->config, $this->pdo)->reconstruire();

        self::assertSame(3, $bilan['documents'], 'le bilan dit combien de documents ont été relus');
        self::assertSame(3, $bilan['indexes'], 'le bilan dit combien de lignes sont actives après coup');
        self::assertSame(0, $bilan['absents']);
        self::assertSame(0, $bilan['erreurs']);

        $resultat = $this->moteur()->rechercher(new Requete('castorama'));
        self::assertSame(3, $resultat->total, 'le fonds reconstruit est entièrement cherchable');
    }

    /**
     * Réconciliation avec le FONDS : une pièce dont le fichier a disparu ne doit plus être proposée,
     * même quand la synchronisation est BORNÉE (`$limite`). Défaut du 09.12 : `/recherche` affichait
     * une pièce absente du disque et sa miniature répondait 404.
     */
    public function testUnPassageBorneMarqueAbsenteLaPieceDontLeFichierADisparu(): void
    {
        $id = $this->deposer('Piece disparue ' . $this->jeton, 'Émetteur Fictif', 'texte disparu', 'Courrier');
        $index = IndexPleinTexte::depuis($this->config, $this->pdo);
        $index->synchroniser();   // index complet : la pièce est cherchable

        $chemin = (string) $this->pdo->query('SELECT chemin_relatif FROM documents WHERE id = ' . $id)->fetchColumn();
        self::assertNotSame('', $chemin);
        @unlink($this->config->chemin('STORAGE_ROOT', 'tests/corpus/apercu/documents') . '/' . $chemin);

        // Passage BORNÉ : l'indexation peut s'arrêter, la réconciliation doit avoir lieu quand même.
        $index->synchroniser(1);

        $absent = (int) $this->pdo->query('SELECT COUNT(*) FROM recherche_textes WHERE absent_le IS NOT NULL')->fetchColumn();
        self::assertGreaterThanOrEqual(1, $absent, 'la ligne de la pièce disparue est marquée absente');

        $resultat = $this->moteur()->rechercher(new Requete('disparue ' . $this->jeton));
        self::assertSame(0, $resultat->total, 'une pièce absente du disque n’est plus cherchable');
    }
}
