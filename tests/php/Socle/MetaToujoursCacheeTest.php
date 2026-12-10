<?php

declare(strict_types=1);

namespace Ged\Tests\Socle;

use Ged\Fiche\VersionMeta;
use Ged\Socle\DepotFichiers;
use Ged\Socle\Fichiers;
use PHPUnit\Framework\TestCase;

/**
 * ORACLE DU CORRECTIF pose-sur-place (10.12.2026) : chaque geste qui réécrit des MÉTADONNÉES laisse le
 * `.meta.json` CACHÉ sous Windows, et une réécriture sur un fichier qui porte déjà l'attribut n'échoue
 * jamais — ni en silence, ni par une erreur nommée.
 *
 * Le défaut visé : `rename(temporaire, cible)` réussit sur une cible cachée mais lui fait perdre
 * l'attribut (CreateFileW, doc Microsoft). Un `.meta.json` réécrit hors de `Fichiers::ecrireMeta` —
 * verrou, sidecar de version, relation — redevenait donc visible dans l'Explorateur après le premier
 * geste. Ces trois-là passent maintenant par le chemin unique `Fichiers::ecrireTechnique`.
 *
 * L'écriture directe (`file_put_contents`) sur un fichier caché est, elle, refusée par Windows : c'est
 * pourquoi une modification faite HORS application commence par `Fichiers::decacher()`.
 */
final class MetaToujoursCacheeTest extends TestCase
{
    use SupportCorpus;

    private DepotFichiers $depot;

    protected function setUp(): void
    {
        $this->setUpCorpus();
        $this->depot = new DepotFichiers($this->config);
    }

    protected function tearDown(): void
    {
        Fichiers::flushCaches();
        $this->tearDownCorpus();
    }

    /** Corriger les métadonnées d'une fiche (type, émetteur, date) réécrit son `.meta.json`. */
    public function testCorrigerLesMetadonneesLaisseLeMetaJsonCache(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            self::markTestSkipped('attribut caché : notion Windows seulement');
        }
        [$absolu, $id] = $this->documentRange('facture-metadonnees.pdf', 'Facture corrigée');
        $meta = $absolu . '.meta.json';

        $this->depot->mettreAJour($id, ['emetteur' => 'Atelier Corrigé'], 'oracle');
        Fichiers::flushCaches();

        self::assertTrue(Fichiers::estCache($meta), 'corriger une fiche laisse le .meta.json caché');
        $relu = Fichiers::lireMeta($absolu) ?? [];
        self::assertSame('Atelier Corrigé', $relu['emetteur'] ?? null,
            'la correction est bien écrite dans le .meta.json du disque');
    }

    /** Le sidecar qui décrit une archive (auteur, commentaire) vit dans `.versions/` : il reste caché. */
    public function testLeSidecarDeVersionResteCacheEtSeReecrit(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            self::markTestSkipped('attribut caché : notion Windows seulement');
        }
        [$absolu] = $this->documentRange('contrat-version.pdf', 'Contrat versionné');
        $dossier = Fichiers::dossierVersions($absolu);
        if (!is_dir($dossier)) {
            mkdir($dossier, 0775, true);
        }
        $archive = $dossier . '/v001_0123abcd.pdf';
        file_put_contents($archive, '%PDF-1.4 archive fictive');
        $sidecar = $archive . '.meta.json';

        VersionMeta::ecrire($archive, ['auteur' => 'alice@exemple.test', 'commentaire' => 'première']);
        Fichiers::flushCaches();
        self::assertTrue(Fichiers::estCache($sidecar), 'le sidecar d’une version est un fichier technique : caché');

        // Deuxième geste, sur un sidecar qui porte DÉJÀ l'attribut : il doit passer et rester caché.
        VersionMeta::ecrire($archive, ['auteur' => 'bob@exemple.test', 'commentaire' => 'seconde']);
        Fichiers::flushCaches();

        self::assertSame('bob@exemple.test', VersionMeta::lire($archive)['auteur'] ?? null,
            'la seconde écriture remplace bien la première');
        self::assertTrue(Fichiers::estCache($sidecar), 'réécrire le sidecar ne le rend pas visible');
    }

    /** Un déplacement (renommage) emmène le `.meta.json` : il reste caché à l'arrivée. */
    public function testUnDeplacementEmporteUnMetaJsonToujoursCache(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            self::markTestSkipped('attribut caché : notion Windows seulement');
        }
        [$absolu] = $this->documentRange('piece-a-deplacer.pdf', 'Pièce à déplacer');
        Fichiers::flushCaches();
        self::assertTrue(Fichiers::estCache($absolu . '.meta.json'));

        $arrivee = Fichiers::deplacerAvecAnnexes($absolu, dirname($absolu) . '/autre-dossier/piece-rangee.pdf');
        Fichiers::flushCaches();

        self::assertTrue(Fichiers::estCache($arrivee . '.meta.json'),
            'le .meta.json qui suit son document reste caché');
    }

    /**
     * Une modification HORS application commence par retirer l'attribut : sans ce geste, Windows refuse
     * l'écriture directe et le fichier ne change pas.
     */
    public function testDecacherRendUneEcritureDirectePossible(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            self::markTestSkipped('attribut caché : notion Windows seulement');
        }
        [$absolu] = $this->documentRange('piece-editee.pdf', 'Pièce éditée dehors');
        $meta = $absolu . '.meta.json';
        Fichiers::flushCaches();
        self::assertTrue(Fichiers::estCache($meta));

        self::assertTrue(Fichiers::decacher($meta), 'l’attribut caché est retiré');
        self::assertFalse(Fichiers::estCache($meta));
        self::assertNotFalse(file_put_contents($meta, Fichiers::json(['titre' => 'Édité dehors'], true)),
            'le fichier redevient écrivable par un outil tiers');
        $relu = Fichiers::lireMeta($absolu) ?? [];
        self::assertSame('Édité dehors', $relu['titre'] ?? null);
    }

    /**
     * Dépose un document réel (le vrai dépôt, donc le vrai `.meta.json`) et rend son chemin absolu.
     *
     * @return array{0: string, 1: int}
     */
    private function documentRange(string $nom, string $titre): array
    {
        $id = $this->depot->deposer($this->pieceADeposer($nom, "contenu $titre"), [
            'titre' => $titre, 'type' => 'facture', 'emetteur' => 'Atelier Fictif', 'date' => '2026-05-04',
        ]);
        $relatif = (string) $this->pdo->query('SELECT chemin_relatif FROM documents WHERE id = ' . $id)->fetchColumn();

        return [$this->racine . '/fonds/' . $relatif, $id];
    }
}
