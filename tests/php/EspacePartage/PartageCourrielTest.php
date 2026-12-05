<?php

declare(strict_types=1);

namespace Ged\Tests\EspacePartage;

use Ged\EspacePartage\PartageCourriel;
use Ged\Jonctions\Mailer;
use Ged\Jonctions\Transport;
use Ged\Securite\DroitsDossiers;
use PHPUnit\Framework\TestCase;
use ZBateson\MailMimeParser\Message;

/**
 * Oracle du lot v5-partage-courriel : partager un document par courriel.
 *
 * - externe : un lien public à jeton part par le transport « fichier » (jamais d'envoi réel) ; le
 *   `.eml` est relu avec le même lecteur que la GED (destinataire, objet, texte + HTML, lien, expiration) ;
 * - interne : la notification part et la ligne « Avec moi » apparaît chez le destinataire ;
 * - échec d'envoi : le partage n'est pas perdu, son statut devient « courriel non parti » et Renvoyer
 *   refait partir un courriel ;
 * - révocation : `revoque_le` est posé, jamais un DELETE ; le lien cesse d'ouvrir.
 *
 * Données synthétiques (`@exemple.test`) uniquement, aucun secret en clair : le jeton n'est lu que
 * dans le courriel que le destinataire reçoit.
 */
final class PartageCourrielTest extends TestCase
{
    use SupportEspace;

    private string $mailsDir;
    private string|false $transportAvant;
    private string|false $mailsAvant;
    private string|false $expediteurAvant;
    private string|false $urlAvant;

    protected function setUp(): void
    {
        $this->setUpEspace();
        $this->mailsDir = $this->racine . '/mails';
        mkdir($this->mailsDir, 0775, true);
        $this->transportAvant = getenv('GED_MAIL_TRANSPORT');
        $this->mailsAvant = getenv('GED_MAIL_DOSSIER');
        $this->expediteurAvant = getenv('GED_MAIL_EXPEDITEUR');
        $this->urlAvant = getenv('APP_URL');
        putenv('GED_MAIL_TRANSPORT=fichier');
        putenv('GED_MAIL_DOSSIER=' . $this->mailsDir);
        putenv('GED_MAIL_EXPEDITEUR=partage@exemple.test');
        putenv('APP_URL=http://ged.exemple.test');
        \Ged\Socle\Registre::oublier();
    }

    protected function tearDown(): void
    {
        $this->transportAvant === false ? putenv('GED_MAIL_TRANSPORT') : putenv('GED_MAIL_TRANSPORT=' . $this->transportAvant);
        $this->mailsAvant === false ? putenv('GED_MAIL_DOSSIER') : putenv('GED_MAIL_DOSSIER=' . $this->mailsAvant);
        $this->expediteurAvant === false ? putenv('GED_MAIL_EXPEDITEUR') : putenv('GED_MAIL_EXPEDITEUR=' . $this->expediteurAvant);
        $this->urlAvant === false ? putenv('APP_URL') : putenv('APP_URL=' . $this->urlAvant);
        $this->tearDownEspace();
    }

    public function testUnPartageExterneEcritUnCourrielLisibleAvecUnLienAJetonValide(): void
    {
        $id = $this->deposerPiece('Plan fictif de maintenance');
        $service = $this->service();

        $resultat = $service->partager(
            $id,
            'alice@exemple.test',
            'externe@exemple.test',
            'lecture',
            '2099-01-01',
            'Voici le plan demandé.',
            permissions: ['*'],
        );

        self::assertCount(1, $resultat['partages']);
        self::assertSame('envoye', $resultat['partages'][0]['courriel_statut']);
        self::assertSame([], $resultat['erreurs']);

        $message = Message::from($this->dernierMail(), false);
        self::assertSame('externe@exemple.test', $message->getHeaderValue('to'));
        self::assertStringContainsString('vous partage', (string) $message->getSubject());
        self::assertStringContainsString('Plan fictif de maintenance', (string) $message->getSubject());

        $texte = (string) $message->getTextContent();
        self::assertStringContainsString('/partages/', $texte);
        self::assertStringContainsString('01.01.2099', $texte);
        self::assertStringContainsString('Voici le plan demandé.', $texte);

        $html = (string) $message->getHtmlContent();
        self::assertStringContainsString('/partages/', $html);
        self::assertStringContainsString('Plan fictif de maintenance', $html);

        $jeton = $this->jetonDuMail((string) $message->getTextContent());
        $ouvert = (new \Ged\Socle\Collaboration($this->config))->lienExterneValide($jeton);
        self::assertNotNull($ouvert, 'le lien du courriel doit ouvrir le document');
        self::assertSame($id, $ouvert['document']);

        $ligne = $service->parMoi('alice@exemple.test')[0];
        self::assertSame('externe@exemple.test', $ligne['destinataire']);
        self::assertSame('lecture', $ligne['droit']);
        self::assertSame('envoye', $ligne['courriel_statut']);
        self::assertSame('2099-01-01', substr((string) $ligne['expire_le'], 0, 10));

        // Le jeton n'est jamais conservé en clair : la base ne connaît que son empreinte.
        $empreintes = (string) $this->pdo->query("SELECT GROUP_CONCAT(jeton_empreinte) FROM document_collaboration WHERE type = 'partage'")->fetchColumn();
        self::assertStringNotContainsString($jeton, $empreintes);
    }

    public function testUnPartageInterneNotifieLeDestinataireEtAlimenteAvecMoi(): void
    {
        $id = $this->deposerPiece('Note interne fictive');
        $adresseInterne = 'bob-' . bin2hex(random_bytes(4)) . '@exemple.test';
        $compte = $this->compteAvecAdresse($adresseInterne, $id);

        $service = $this->service();
        $resultat = $service->partager($id, 'alice@exemple.test', $adresseInterne, 'commentaire', '2099-02-01', 'Pour relecture.', permissions: ['*']);

        self::assertSame('envoye', $resultat['partages'][0]['courriel_statut']);
        self::assertTrue($resultat['partages'][0]['interne']);

        $message = Message::from($this->dernierMail(), false);
        self::assertSame($adresseInterne, $message->getHeaderValue('to'));
        self::assertStringContainsString('Note interne fictive', (string) $message->getSubject());
        self::assertStringContainsString('/documents/' . $id, (string) $message->getTextContent());

        $avecMoi = (new \Ged\Socle\Collaboration($this->config))->partagesAvecMoi($compte);
        self::assertSame([$id], array_column($avecMoi, 'document'), 'le document apparaît dans « Avec moi »');
    }

    public function testUnEchecDEnvoiLaisseLePartageEtRenvoyerFaitRepartirLeCourriel(): void
    {
        $id = $this->deposerPiece('Pièce au courriel en échec');
        $enPanne = $this->service(new class implements Transport {
            public function envoyer(string $destinataire, string $objet, string $texte, array $pieces = [], array $entetes = [], ?string $html = null): void
            {
                throw new \RuntimeException('SMTP simulé indisponible');
            }
        });

        $resultat = $enPanne->partager($id, 'alice@exemple.test', 'externe@exemple.test', 'modification', '2099-03-01', '', permissions: ['*']);
        $partage = $resultat['partages'][0];
        self::assertSame('echec', $partage['courriel_statut']);
        self::assertStringContainsString('SMTP simulé indisponible', (string) $partage['courriel_erreur']);

        // Le partage existe malgré l'échec : rien n'est perdu, le statut est visible.
        $lignes = $enPanne->parMoi('alice@exemple.test');
        self::assertCount(1, $lignes);
        self::assertSame('echec', $lignes[0]['courriel_statut']);
        self::assertNotSame('', (string) $lignes[0]['courriel_erreur']);

        // Renvoyer avec le transport réparé remet le statut à « envoyé ».
        $this->service()->renvoyer((int) $lignes[0]['id'], 'alice@exemple.test');
        $lignes = $this->service()->parMoi('alice@exemple.test');
        self::assertSame('envoye', $lignes[0]['courriel_statut']);
        self::assertCount(1, $this->mails(), 'le renvoi a écrit un nouveau courriel de test');
    }

    public function testRevoquerDateLePartageEtFermeLeLienSansDelete(): void
    {
        $id = $this->deposerPiece('Pièce révoquée par courriel');
        $service = $this->service();
        $resultat = $service->partager($id, 'alice@exemple.test', 'externe@exemple.test', 'lecture', '2099-04-01', '', permissions: ['*']);
        $ligne = $resultat['partages'][0];
        $jeton = $this->jetonDuMail((string) Message::from($this->dernierMail(), false)->getTextContent());

        $service->revoquer((int) $ligne['id'], 'alice@exemple.test');

        $revoque = $this->pdo->prepare('SELECT revoque_le FROM document_collaboration WHERE id = ?');
        $revoque->execute([(int) $ligne['partage']]);
        self::assertNotNull($revoque->fetchColumn(), 'la révocation est une date, pas une suppression');
        self::assertNull((new \Ged\Socle\Collaboration($this->config))->lienExterneValide($jeton));
    }

    public function testLAutocompletionProposeLesComptesEtLesAdressesDejaUtilisees(): void
    {
        $id = $this->deposerPiece('Pièce de la liste d’adresses');
        $adresseInterne = 'carole-' . bin2hex(random_bytes(4)) . '@exemple.test';
        $this->compteAvecAdresse($adresseInterne, $id);
        $this->service()->partager($id, 'alice@exemple.test', 'deja-utilisee@exemple.test', 'lecture', '2099-05-01', '', permissions: ['*']);

        $adresses = $this->service()->adressesConnues();
        self::assertContains($adresseInterne, $adresses, 'les comptes existants sont proposés');
        self::assertContains('deja-utilisee@exemple.test', $adresses, 'les adresses déjà employées sont proposées');
        self::assertSame(array_values(array_unique($adresses)), $adresses, 'la liste est dédoublonnée');
    }

    private function service(?Transport $transport = null): PartageCourriel
    {
        $mailer = $transport === null
            ? Mailer::depuisConfig($this->config)
            : new Mailer($transport, 'http://ged.exemple.test', 'GED de test');

        return new PartageCourriel($this->config, $mailer);
    }

    /** Crée un compte dont l'identifiant EST l'adresse, et lui donne le droit de lire le document. */
    private function compteAvecAdresse(string $adresse, int $document): int
    {
        $this->pdo->prepare('INSERT INTO comptes (identifiant, empreinte, role) VALUES (?, ?, ?)')
            ->execute([$adresse, 'x', 'lecteur']);
        $compte = (int) $this->pdo->lastInsertId();
        $droits = new DroitsDossiers($this->pdo);
        $groupe = $droits->creerGroupe('partage-' . bin2hex(random_bytes(3)), 'lecteur');
        $droits->ajouterCompteAuGroupe($compte, $groupe);
        $dossier = $droits->dossierPourDocument($document);
        self::assertNotNull($dossier);
        $droits->poserRegle($dossier, $groupe, 'lire', true);

        return $compte;
    }

    /** @return list<array{fichier:string, contenu:string}> */
    private function mails(): array
    {
        $fichiers = glob($this->mailsDir . '/*.eml') ?: [];
        sort($fichiers);

        return array_map(static fn (string $f): array => ['fichier' => $f, 'contenu' => (string) file_get_contents($f)], $fichiers);
    }

    private function dernierMail(): string
    {
        $mails = $this->mails();
        self::assertNotEmpty($mails, 'aucun courriel écrit par le transport fichier de test');

        return $mails[array_key_last($mails)]['contenu'];
    }

    private function jetonDuMail(string $texte): string
    {
        self::assertSame(1, preg_match('#/partages/([A-Za-z0-9_-]{40,128})#', $texte, $trouve), 'lien de partage attendu');

        return $trouve[1];
    }
}
