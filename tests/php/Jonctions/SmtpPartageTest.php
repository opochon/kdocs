<?php

declare(strict_types=1);

namespace Ged\Tests\Jonctions;

use Ged\Config;
use Ged\Jonctions\Mailer;
use Ged\Jonctions\TransportSmtp;
use PHPMailer\PHPMailer\PHPMailer;
use PHPUnit\Framework\TestCase;
use ZBateson\MailMimeParser\Message;

/**
 * Oracle du lot v5-smtp-partage (transport SMTP et lien public).
 *
 * Aucun envoi réel : on vérifie la configuration du transport (délai borné), l'assainissement
 * d'une erreur SMTP (jamais le mot de passe dans le journal), la validation de l'adresse
 * publique et la construction du message SMTP (lot L0.1). Le comportement du partage lui-même
 * est couvert par `tests/php/EspacePartage/PartageCourrielTest.php` avec un transport simulé.
 */
final class SmtpPartageTest extends TestCase
{
    /** @var array<string, string|false> */
    private array $envAvant = [];

    protected function setUp(): void
    {
        foreach (['GED_MAIL_TRANSPORT', 'GED_SMTP_HOTE', 'GED_SMTP_PORT', 'GED_SMTP_DELAI',
            'GED_SMTP_UTILISATEUR', 'GED_SMTP_MOT_DE_PASSE', 'GED_SMTP_CHIFFREMENT',
            'GED_MAIL_EXPEDITEUR', 'GED_MAIL_EXPEDITEUR_NOM', 'APP_URL_PUBLIQUE'] as $cle) {
            $this->envAvant[$cle] = getenv($cle);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->envAvant as $cle => $valeur) {
            $valeur === false ? putenv($cle) : putenv($cle . '=' . $valeur);
        }
    }

    public function testLeDelaiSmtpVautTrenteSecondesParDefautEtSeConfigure(): void
    {
        self::assertSame(30, (new TransportSmtp('smtp.exemple.test', 587, '', '', 'tls', 'ged@exemple.test', 'GED'))->delai());
        self::assertSame(7, (new TransportSmtp('smtp.exemple.test', 587, '', '', 'tls', 'ged@exemple.test', 'GED', 7))->delai());
        // Une valeur absurde ne peut pas redevenir « 300 s » (le défaut de PHPMailer) : plancher à 1 s.
        self::assertSame(1, (new TransportSmtp('smtp.exemple.test', 587, '', '', 'tls', 'ged@exemple.test', 'GED', 0))->delai());
    }

    public function testLaConfigurationGedSmtpDelaiEstLueParLeMailer(): void
    {
        putenv('GED_MAIL_TRANSPORT=smtp');
        putenv('GED_SMTP_HOTE=127.0.0.1');
        putenv('GED_SMTP_PORT=2525');
        putenv('GED_SMTP_DELAI=4');
        putenv('GED_MAIL_EXPEDITEUR=partage@exemple.test');
        putenv('GED_MAIL_EXPEDITEUR_NOM=GED de test');

        $transport = Mailer::depuisConfig(new Config(dirname(__DIR__, 3)))->transport();
        self::assertInstanceOf(TransportSmtp::class, $transport);
        self::assertSame(4, $transport->delai());
    }

    public function testUneErreurSmtpNeLaisseJamaisFuiteLeMotDePasseEtNommeLeDelai(): void
    {
        $erreur = TransportSmtp::assainir("SMTP Error: Could not authenticate.\nMot de passe refusé : topsecret", 'topsecret');

        self::assertStringNotContainsString('topsecret', $erreur);
        self::assertStringContainsString('***', $erreur);
        self::assertStringNotContainsString("\n", $erreur, 'un message de journal reste sur une seule ligne');
    }

    /**
     * LOT L0.1 (PHPMailer 6 → 7) : en mode SMTP le message est toujours construit et lisible.
     *
     * On monte le transport comme en production puis on demande sa préparation (privée : c'est
     * `envoyer()` qui ouvre la connexion, elle seule). Aucun serveur SMTP n'est contacté : le MIME
     * est relu avec le lecteur de la GED, exactement comme le `.eml` du mode « fichier ».
     */
    public function testLeModeSmtpPrepareUnMessageCompletSansDialogueReseau(): void
    {
        $transport = new TransportSmtp('smtp.exemple.test', 587, 'utilisateur@exemple.test', 'secret-smtp', 'tls',
            'expediteur@exemple.test', 'GED de test', 4);

        $mail = $this->preparer($transport, 'destinataire@exemple.test', 'Objet accents — test',
            "Corps texte accentué.\n",
            [['nom' => 'pièce-été.json', 'type' => 'application/json', 'contenu' => '{"nom":"pièce","n":1}']],
            [Mailer::ENTETE_APPAIRAGE => 'v1'], '<p>Corps HTML accentué.</p>');

        // Réglages SMTP : ce sont eux que la version 7 ne doit pas avoir cassés.
        self::assertSame('smtp', $mail->Mailer);
        self::assertSame('smtp.exemple.test', $mail->Host);
        self::assertSame(587, $mail->Port);
        self::assertSame(4, $mail->Timeout, 'le délai borné de la GED reste celui de PHPMailer');
        self::assertTrue($mail->SMTPAuth);
        self::assertSame('utilisateur@exemple.test', $mail->Username);
        self::assertSame('secret-smtp', $mail->Password);
        self::assertSame(PHPMailer::ENCRYPTION_STARTTLS, $mail->SMTPSecure);
        self::assertSame('UTF-8', $mail->CharSet);
        self::assertSame(PHPMailer::ENCODING_BASE64, $mail->Encoding);

        // Message : construction MIME sans réseau, puis relecture par le lecteur de la GED.
        self::assertTrue($mail->preSend(), 'le message doit se construire sans se connecter');
        $message = Message::from($mail->getSentMIMEMessage(), false);
        self::assertSame('Objet accents — test', (string) $message->getSubject());
        self::assertSame('destinataire@exemple.test', $message->getHeaderValue('to'));
        self::assertSame('expediteur@exemple.test', $message->getHeaderValue('from'));
        self::assertSame('v1', $message->getHeaderValue(Mailer::ENTETE_APPAIRAGE));
        self::assertSame('GEDv2', $message->getHeaderValue('x-mailer'));
        self::assertStringContainsString('Corps texte accentué.', (string) $message->getTextContent());
        self::assertStringContainsString('Corps HTML accentué.', (string) $message->getHtmlContent());
        $pieces = $message->getAllAttachmentParts();
        self::assertCount(1, $pieces);
        self::assertSame('pièce-été.json', $pieces[0]->getFilename(), 'le nom accentué survit à l’encodage MIME');
        self::assertSame('{"nom":"pièce","n":1}', (string) $pieces[0]->getContent(), 'les octets de la pièce sont intacts');
    }

    public function testLeModeSmtpSuitLeChiffrementEtLIdentiteConfigures(): void
    {
        // « ssl » = SMTPS ; sans utilisateur, pas d'authentification (serveur relais interne).
        $ssl = $this->preparer(new TransportSmtp('smtp.exemple.test', 465, '', '', 'ssl', 'ged@exemple.test', 'GED'), 'a@exemple.test', 'Objet', 'Corps');
        self::assertSame(PHPMailer::ENCRYPTION_SMTPS, $ssl->SMTPSecure);
        self::assertFalse($ssl->SMTPAuth);
        self::assertSame(30, $ssl->Timeout);

        // Chiffrement vide ou inconnu : PHPMailer garde son défaut (rien d'imposé), la GED n'invente rien.
        $sans = $this->preparer(new TransportSmtp('smtp.exemple.test', 25, '', '', '', 'ged@exemple.test', 'GED'), 'a@exemple.test', 'Objet', 'Corps');
        self::assertSame('', $sans->SMTPSecure, 'aucun chiffrement imposé quand GED_SMTP_CHIFFREMENT est vide');
    }

    public function testUnServeurSmtpNonConfigureEstRefuseAvantTouteConstruction(): void
    {
        $transport = new TransportSmtp('  ', 587, '', '', 'tls', 'ged@exemple.test', 'GED');

        try {
            $this->preparer($transport, 'destinataire@exemple.test', 'Objet', 'Corps');
            self::fail('un transport sans hôte ne prépare aucun message');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('GED_SMTP_HOTE', $e->getMessage(), 'l’écran sait quoi corriger');
        }
    }

    public function testLAdressePubliqueRefuseLesHotesNonJoignables(): void
    {
        foreach ([
            '', 'http://localhost:8870', 'http://localhost', 'http://127.0.0.1:8870',
            'http://k-ged.local', 'https://ged.localhost', 'http://[::1]:8870',
            'ftp://ged.exemple.ch', 'ged.exemple.ch', 'http:///sans-hote',
        ] as $adresse) {
            self::assertFalse(Mailer::urlPubliqueValide($adresse), 'adresse refusée : ' . $adresse);
        }

        foreach (['https://ged.exemple.ch', 'http://ged.exemple.ch:8080', 'https://ged.exemple.ch/'] as $adresse) {
            self::assertTrue(Mailer::urlPubliqueValide($adresse), 'adresse acceptée : ' . $adresse);
        }
    }

    public function testLAdressePubliqueVientUniquementDeAppUrlPublique(): void
    {
        $config = new Config(dirname(__DIR__, 3));

        putenv('APP_URL_PUBLIQUE');
        self::assertNull(Mailer::urlPubliqueDepuisConfig($config), 'absente : le partage externe est refusé');

        putenv('APP_URL_PUBLIQUE=http://localhost:8870');
        self::assertNull(Mailer::urlPubliqueDepuisConfig($config));

        putenv('APP_URL_PUBLIQUE=https://ged.exemple.ch/');
        self::assertSame('https://ged.exemple.ch', Mailer::urlPubliqueDepuisConfig($config));
    }

    /**
     * Message préparé par le transport SMTP, sans envoi : `envoyer()` seul ouvre la connexion.
     *
     * La méthode est privée côté produit (le transport n'expose pas sa mécanique) : on l'atteint par
     * réflexion, comme `ArbreCompletTest` le fait pour son cache. Le même usage existe déjà pour
     * `delai()`, qui n'a d'intérêt qu'en vérification.
     *
     * @param list<array{nom:string, type:string, contenu:string}> $pieces
     * @param array<string, string> $entetes
     */
    private function preparer(
        TransportSmtp $transport,
        string $destinataire,
        string $objet,
        string $texte,
        array $pieces = [],
        array $entetes = [],
        ?string $html = null,
    ): PHPMailer {
        $mail = (new \ReflectionMethod($transport, 'preparer'))
            ->invoke($transport, $destinataire, $objet, $texte, $pieces, $entetes, $html);
        self::assertInstanceOf(PHPMailer::class, $mail);

        return $mail;
    }
}
