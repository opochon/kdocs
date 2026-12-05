<?php

declare(strict_types=1);

namespace Ged\Tests\Jonctions;

use Ged\Config;
use Ged\Jonctions\Mailer;
use Ged\Jonctions\TransportSmtp;
use PHPUnit\Framework\TestCase;

/**
 * Oracle du lot v5-smtp-partage (transport SMTP et lien public).
 *
 * Aucun envoi réel : on vérifie la configuration du transport (délai borné), l'assainissement
 * d'une erreur SMTP (jamais le mot de passe dans le journal) et la validation de l'adresse
 * publique. Le comportement du partage lui-même est couvert par
 * `tests/php/EspacePartage/PartageCourrielTest.php` avec un transport simulé.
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
}
