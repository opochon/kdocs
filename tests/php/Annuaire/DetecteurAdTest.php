<?php

declare(strict_types=1);

namespace Ged\Tests\Annuaire;

use Ged\Annuaire\DetecteurAd;
use Ged\Annuaire\ResolveurDns;
use PHPUnit\Framework\TestCase;

/**
 * Détection Active Directory : DNS SRV (faux résolveur), essai LDAPS 636 puis StartTLS 389 et
 * lecture du rootDSE par un serveur LDAP simulé. Les échecs sont nommés et le secret n'en sort pas.
 */
final class DetecteurAdTest extends TestCase
{
    private function client(): ClientLdapFactice
    {
        $client = new ClientLdapFactice([]);
        $client->rootDse = [
            'defaultnamingcontext' => ['DC=EXEMPLE,DC=LAN'],
            'dnshostname' => ['dc1.exemple.lan'],
            'supportedldapversion' => ['3'],
        ];

        return $client;
    }

    public function testLaDetectionLitLeSrvPuisLeRootDseEnLdaps(): void
    {
        $resolveur = new ResolveurDnsFactice(['dc1.exemple.lan']);
        $client = $this->client();

        $resultat = (new DetecteurAd($resolveur, $client))->detecter('exemple.lan');

        self::assertTrue($resultat['ok']);
        self::assertSame('ldaps', $resultat['tls']);
        self::assertSame(636, $resultat['port']);
        self::assertSame('ldaps://dc1.exemple.lan:636', $resultat['serveur']);
        self::assertSame('DC=EXEMPLE,DC=LAN', $resultat['base_dn']);
        self::assertSame('dc1.exemple.lan', $resultat['dns_hostname']);
        self::assertSame(['3'], $resultat['versions']);
        self::assertSame(['dc1.exemple.lan'], $resultat['controleurs']);
        self::assertSame(['_ldap._tcp.dc._msdcs.exemple.lan'], $resolveur->demandes);
        self::assertSame('ldaps://dc1.exemple.lan:636', $client->tentatives[0]['uri']);
    }

    public function testStartTlsSur389EstEssayéAprèsLdapsEnÉchec(): void
    {
        $resolveur = new ResolveurDnsFactice(['dc1.exemple.lan']);
        $client = $this->client();
        $client->echecsUri = ['ldaps://dc1.exemple.lan:636'];

        $resultat = (new DetecteurAd($resolveur, $client))->detecter('exemple.lan');

        self::assertTrue($resultat['ok']);
        self::assertSame('starttls', $resultat['tls']);
        self::assertSame(389, $resultat['port']);
        self::assertSame('ldap://dc1.exemple.lan:389', $resultat['serveur']);
        self::assertSame(['ldaps://dc1.exemple.lan:636', 'ldap://dc1.exemple.lan:389'], array_column($client->tentatives, 'uri'));
    }

    public function testUnEchecDnsEstNomme(): void
    {
        $resolveur = new ResolveurDnsFactice([]);

        $resultat = (new DetecteurAd($resolveur, $this->client()))->detecter('exemple.lan');

        self::assertFalse($resultat['ok']);
        self::assertSame('dns', $resultat['cause']);
        self::assertStringContainsString('DNS', $resultat['message']);
        self::assertStringContainsString('_ldap._tcp.dc._msdcs.exemple.lan', $resultat['message']);
    }

    public function testUnEchecDePortEstNomme(): void
    {
        $client = $this->client();
        $client->injoignable = true;

        $resultat = (new DetecteurAd(new ResolveurDnsFactice(['dc1.exemple.lan']), $client))->detecter('exemple.lan');

        self::assertFalse($resultat['ok']);
        self::assertSame('port', $resultat['cause']);
        self::assertStringContainsString('Port', $resultat['message']);
        self::assertStringContainsString('636', $resultat['message']);
        self::assertStringContainsString('389', $resultat['message']);
    }

    public function testUnCertificatRefuseEstNomme(): void
    {
        $client = $this->client();
        $client->echecsUri = ['ldaps://dc1.exemple.lan:636', 'ldap://dc1.exemple.lan:389'];
        $client->diagnostic = 'certificat TLS refusé';

        $resultat = (new DetecteurAd(new ResolveurDnsFactice(['dc1.exemple.lan']), $client))->detecter('exemple.lan');

        self::assertFalse($resultat['ok']);
        self::assertSame('certificat', $resultat['cause']);
        self::assertStringContainsString('Certificat', $resultat['message']);
    }

    public function testLeDomainePeutVenirDeResolvConf(): void
    {
        $resolv = sys_get_temp_dir() . '/resolv-' . bin2hex(random_bytes(4)) . '.conf';
        file_put_contents($resolv, "nameserver 127.0.0.53\nsearch lan corp.exemple.lan\n");
        try {
            $resolveur = new ResolveurDnsFactice([]);
            $detecteur = new DetecteurAd(
                $resolveur,
                $this->client(),
                new \Ged\Annuaire\DetecteurDomaine('/introuvable/krb5.conf', '/introuvable/smb.conf', '', '', 'Linux'),
                $resolv,
            );
            $resultat = $detecteur->detecter(null);
            self::assertSame('corp.exemple.lan', $resultat['domaine']);
            self::assertSame(['_ldap._tcp.dc._msdcs.corp.exemple.lan'], $resolveur->demandes);
        } finally {
            @unlink($resolv);
        }
    }

    public function testLeSecretDuCompteDeServiceNeSortJamaisDeLaDetection(): void
    {
        $resolveur = new ResolveurDnsFactice(['dc1.exemple.lan']);
        $client = $this->client();
        $secret = 'Secret-Detection-2026!';

        $resultat = (new DetecteurAd($resolveur, $client))->detecter('exemple.lan', 'svc-ged@GEDTEST.LAN', $secret);

        self::assertTrue($resultat['ok']);
        self::assertStringNotContainsString($secret, (string) json_encode($resultat, JSON_UNESCAPED_UNICODE));
    }
}

/** Faux résolveur DNS : aucune requête réseau, réponses fixées par le test. */
final class ResolveurDnsFactice implements ResolveurDns
{
    /** @var list<string> */
    public array $demandes = [];

    /** @param list<string> $cibles */
    public function __construct(private readonly array $cibles)
    {
    }

    public function srv(string $nom): array
    {
        $this->demandes[] = $nom;
        $resultat = [];
        foreach ($this->cibles as $index => $cible) {
            $resultat[] = ['cible' => $cible, 'port' => 389, 'priorite' => $index, 'poids' => 0];
        }

        return $resultat;
    }
}
