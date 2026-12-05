<?php

declare(strict_types=1);

namespace Ged\Tests\Ui;

use Ged\Ui\Vue;
use PHPUnit\Framework\TestCase;

/**
 * Oracle d'écran du lot v5-partage-courriel.
 *
 * Le dialogue « Partager » est un composant commun (Fiche, Documents, Recherche) : destinataires
 * (saisie + autocomplétion), droit, expiration par défaut à 7 jours, message. L'onglet « Par moi »
 * montre le destinataire, le droit, l'expiration et le statut du courriel, avec Renvoyer / Révoquer.
 *
 * Les parcours s'appuient sur les `name` et `data-testid` posés ici : aucun libellé n'est deviné.
 */
final class PartageCourrielEcranTest extends TestCase
{
    private string $racine;
    private string|false $urlPubliqueAvant;

    protected function setUp(): void
    {
        $this->racine = dirname(__DIR__, 3);
        $this->urlPubliqueAvant = getenv('APP_URL_PUBLIQUE');
    }

    protected function tearDown(): void
    {
        $this->urlPubliqueAvant === false
            ? putenv('APP_URL_PUBLIQUE')
            : putenv('APP_URL_PUBLIQUE=' . $this->urlPubliqueAvant);
    }

    public function testLeDialoguePartagerAnnonceUnLienPublicIndisponibleAvantLEnvoi(): void
    {
        putenv('APP_URL_PUBLIQUE');
        $html = (new Vue($this->racine . '/templates'))->html('partiels/dialogue-partager.twig', [
            'csrf' => 'jeton-csrf',
        ]);

        self::assertStringContainsString('data-testid="partage-lien-public-indisponible"', $html);
        self::assertStringContainsString('APP_URL_PUBLIQUE', $html, 'l’écran nomme le paramètre à corriger');
        self::assertStringContainsString('destinataire externe', $html);
    }

    public function testLeDialoguePartagerNeSignaleRienQuandLAdressePubliqueEstUtilisable(): void
    {
        putenv('APP_URL_PUBLIQUE=https://ged.exemple.test');
        $html = (new Vue($this->racine . '/templates'))->html('partiels/dialogue-partager.twig', [
            'csrf' => 'jeton-csrf',
        ]);

        self::assertStringNotContainsString('data-testid="partage-lien-public-indisponible"', $html);
    }

    public function testLeDialoguePartagerPorteDestinatairesDroitExpirationEtMessage(): void
    {
        putenv('APP_URL_PUBLIQUE=https://ged.exemple.test');
        $html = (new Vue($this->racine . '/templates'))->html('partiels/dialogue-partager.twig', [
            'csrf' => 'jeton-csrf',
        ]);

        self::assertStringContainsString('data-testid="dialogue-partager"', $html);
        self::assertStringContainsString('class="modal fade"', $html, 'dialogue Bootstrap du cadre commun');
        self::assertStringContainsString('name="destinataires"', $html);
        self::assertStringContainsString('data-testid="partage-destinataires"', $html);
        self::assertStringContainsString('list="partage-adresses"', $html, 'autocomplétion sur les adresses connues');
        self::assertStringContainsString('datalist id="partage-adresses"', $html);
        self::assertStringContainsString('name="droit"', $html);
        foreach (['lecture' => 'Lecture', 'commentaire' => 'Commentaire', 'modification' => 'Modification'] as $valeur => $libelle) {
            self::assertMatchesRegularExpression('/<option value="' . $valeur . '"[^>]*>' . $libelle . '<\/option>/', $html);
        }
        self::assertStringContainsString('name="expiration"', $html);
        self::assertStringContainsString('data-testid="partage-expiration-dialogue"', $html);
        self::assertStringContainsString('value="' . date('Y-m-d', strtotime('+7 days')) . '"', $html, 'expiration par défaut à 7 jours');
        self::assertStringContainsString('name="message"', $html);
        self::assertStringContainsString('data-testid="partage-message"', $html);
        self::assertStringContainsString('name="document"', $html);
        self::assertStringContainsString('name="csrf" value="jeton-csrf"', $html);
        self::assertStringContainsString('data-testid="partage-dialogue-envoyer"', $html);
        self::assertStringContainsString('/partages-courriels', $html);
    }

    public function testLOngletParMoiMontreDestinataireDroitExpirationStatutEtActions(): void
    {
        $html = (new Vue($this->racine . '/templates'))->html('ecrans/partages-avec-moi.twig', [
            'ecran' => 'partages', 'onglet' => 'par-moi',
            'compteurs' => ['avec-moi' => 0, 'par-moi' => 1, 'liens-publics' => 0],
            'partageurs' => [], 'filtre_partageur' => '', 'erreur' => null, 'csrf' => 'jeton',
            'lignes' => [[
                'id' => 13, 'partage' => 87, 'document' => 1094, 'titre' => 'Comptes annuels 2025',
                'chemin' => 'Partages/Demo/Comptes_annuels.pdf', 'sous_titre' => 'Documents › Partages › Demo',
                'est_dossier' => false, 'auteur' => 'alice@exemple.test', 'affiche' => 'externe@exemple.test',
                'initiales' => 'EX', 'destinataire' => 'externe@exemple.test',
                'cree_le' => '2026-12-02 09:15:00', 'droit' => 'Commentaire', 'expire' => '31.12.2026', 'expire_proche' => false,
                'courriel_statut' => 'echec', 'courriel_erreur' => 'SMTP indisponible (test)',
            ]],
        ]);

        self::assertStringContainsString('Destinataire', $html, 'la colonne change de sens dans « Par moi »');
        self::assertStringContainsString('externe@exemple.test', $html);
        self::assertStringContainsString('Commentaire', $html);
        self::assertStringContainsString('31.12.2026', $html);
        self::assertStringContainsString('data-testid="partage-13-courriel"', $html);
        self::assertStringContainsString('Courriel non parti', $html);
        self::assertStringContainsString('SMTP indisponible (test)', $html, 'la cause est visible, pas un échec muet');
        self::assertStringContainsString('action="/partages-courriels/13/renvoyer"', $html);
        self::assertStringContainsString('data-testid="partage-13-renvoyer"', $html);
        self::assertStringContainsString('action="/partages-courriels/13/revoquer"', $html);
        self::assertStringContainsString('data-testid="partage-13-revoquer"', $html);
        self::assertStringContainsString('name="csrf" value="jeton"', $html);
    }

    public function testLOngletParMoiMontreUnCourrielEnvoyeSansCauseDAttente(): void
    {
        $html = (new Vue($this->racine . '/templates'))->html('ecrans/partages-avec-moi.twig', [
            'ecran' => 'partages', 'onglet' => 'par-moi',
            'compteurs' => ['avec-moi' => 0, 'par-moi' => 1, 'liens-publics' => 0],
            'partageurs' => [], 'filtre_partageur' => '', 'erreur' => null, 'csrf' => 'jeton',
            'lignes' => [[
                'id' => 14, 'partage' => 88, 'document' => 1095, 'titre' => 'Contrat fictif',
                'chemin' => 'Partages/Demo/Contrat.pdf', 'sous_titre' => 'Documents › Partages › Demo',
                'est_dossier' => false, 'auteur' => 'alice@exemple.test', 'affiche' => 'externe@exemple.test',
                'initiales' => 'EX', 'destinataire' => 'externe@exemple.test',
                'cree_le' => '2026-12-02 09:15:00', 'droit' => 'Lecture', 'expire' => 'dans 7 jours', 'expire_proche' => false,
                'courriel_statut' => 'envoye', 'courriel_erreur' => null,
            ]],
        ]);

        self::assertStringContainsString('Courriel envoyé', $html);
        self::assertStringNotContainsString('Courriel non parti', $html);
        self::assertStringContainsString('data-testid="partage-14-renvoyer"', $html);
    }

    public function testLOngletParMoiMontreUnCourrielEnFileDAttente(): void
    {
        $html = (new Vue($this->racine . '/templates'))->html('ecrans/partages-avec-moi.twig', [
            'ecran' => 'partages', 'onglet' => 'par-moi',
            'compteurs' => ['avec-moi' => 0, 'par-moi' => 1, 'liens-publics' => 0],
            'partageurs' => [], 'filtre_partageur' => '', 'erreur' => null, 'csrf' => 'jeton',
            'lignes' => [[
                'id' => 15, 'partage' => 0, 'document' => 1096, 'titre' => 'Pièce en file',
                'chemin' => 'Partages/Demo/Piece.pdf', 'sous_titre' => 'Documents › Partages › Demo',
                'est_dossier' => false, 'auteur' => 'alice@exemple.test', 'affiche' => 'externe@exemple.test',
                'initiales' => 'EX', 'destinataire' => 'externe@exemple.test',
                'cree_le' => '2026-12-05 09:15:00', 'droit' => 'Lecture', 'expire' => 'dans 7 jours', 'expire_proche' => false,
                'courriel_statut' => 'en_attente', 'courriel_erreur' => null, 'courriel_essais' => 0,
            ]],
        ]);

        self::assertStringContainsString('Courriel en file d’envoi', $html);
        self::assertStringContainsString('data-testid="partage-15-courriel"', $html);
        self::assertStringContainsString('data-testid="partage-15-renvoyer"', $html, 'un envoi en attente peut être relancé');
    }
}
