<?php

declare(strict_types=1);

namespace Ged\Tests\Casse;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Atelier de casse, cas 8 : la désinstallation retire le code et le service, JAMAIS les données.
 * Le vrai `tools/installer/desinstaller.sh` est joué sur un faux système de fichiers (chemins réécrits vers un
 * dossier jetable, commandes système remplacées par des témoins) : le fonds, ses versions, les sauvegardes,
 * les instantanés et la configuration doivent être identiques octet pour octet, et aucune commande de base
 * de données ne doit être lancée.
 */
#[Group('casse')]
final class DesinstallationCasseTest extends TestCase
{
    /**
     * Fichiers posés par l'INSTALLATEUR (lanceur privilégié, règle sudoers, tâche cron de la mise à jour) :
     * ce sont des fichiers du produit, que le désinstallateur retire. Chemins exacts, aucun joker ;
     * aucune donnée ni base n'y figure.
     */
    private const FICHIERS_DU_PRODUIT = [
        '/usr/local/sbin/kged-maj',
        '/etc/sudoers.d/kged-maj',
        '/etc/cron.d/kged-maj',
    ];

    private string $bac;

    protected function setUp(): void
    {
        $this->bac = sys_get_temp_dir() . '/gedv2-desinstall-' . bin2hex(random_bytes(4));
        mkdir($this->bac, 0775, true);
    }

    protected function tearDown(): void
    {
        $this->supprimer($this->bac);
    }

    public function testLaDesinstallationRetireLeCodeEtLaisseLesDonneesIntactes(): void
    {
        $t = $this->bac;
        $this->poser("$t/srv/kged/fonds/2026/facture/Facture.pdf", 'FACTURE');
        $this->poser("$t/srv/kged/fonds/2026/facture/Facture.pdf.meta.json", '{"titre":"Facture"}');
        $this->poser("$t/srv/kged/fonds/2026/facture/.versions/Facture.pdf/v001_abcdef12.pdf", 'FACTURE V1');
        $this->poser("$t/srv/kged/fonds/.corbeille/ancien.pdf", 'EN CORBEILLE');
        $this->poser("$t/srv/kged/sauvegardes/kged-2026-12-14.sql.gz", 'DUMP');
        $this->poser("$t/srv/kged/instantanes/2026-12-14/etat.json", '{}');
        $this->poser("$t/srv/kged/securite/journal.ndjson", '{"action":"x"}');
        $this->poser("$t/srv/kged/depot-surveille/entrant.pdf", 'ENTRANT');
        $this->poser("$t/etc/kged/instance.env", "DB_NAME=gedv2_test\nSTORAGE_ROOT=$t/srv/kged/fonds\n");
        $this->poser("$t/etc/ssl/kged/cert.pem", 'CERT');
        // Le code : versions, lien courant, environnement Python… dont un lien qui pointe VERS les données.
        $this->poser("$t/opt/kged/1.0.0/tools/tache.php", '<?php');
        $this->poser("$t/opt/kged/venv/bin/python", 'py');
        $this->poser("$t/opt/kged/composer.phar", 'phar');
        symlink("$t/opt/kged/1.0.0", "$t/opt/kged/courant");
        symlink("$t/srv/kged/fonds", "$t/opt/kged/lien-vers-le-fonds");
        $donnees = [$t . '/srv/kged', $t . '/etc/kged', $t . '/etc/ssl/kged'];
        $avant = array_map(fn (string $d): array => $this->empreintes($d), $donnees);

        $sortie = $this->jouer();

        self::assertSame(0, $sortie['code'], 'la désinstallation réussit : ' . $sortie['texte']);
        self::assertDirectoryDoesNotExist("$t/opt/kged", 'le code est retiré');
        foreach ($donnees as $i => $dossier) {
            self::assertSame($avant[$i], $this->empreintes($dossier), "$dossier : fichiers, versions, sauvegardes intacts, octet pour octet");
        }
        self::assertFileExists("$t/srv/kged/sauvegardes/kged-2026-12-14.sql.gz");
        self::assertFileExists("$t/srv/kged/fonds/2026/facture/.versions/Facture.pdf/v001_abcdef12.pdf");
        self::assertStringContainsString('CONSERVÉS INTACTS', $sortie['texte'], 'le message dit ce qui est gardé');
        self::assertStringContainsString("$t/srv/kged", $sortie['texte']);
        // Aucune commande de base de données, aucune suppression sous les données.
        $appels = (string) @file_get_contents("$t/appels.log");
        self::assertStringNotContainsString('mysql', $appels);
        self::assertStringNotContainsString('mariadb', $appels);
        foreach (explode("\n", $appels) as $appel) {
            if (str_starts_with($appel, 'rm ')) {
                self::assertStringNotContainsString("$t/srv", $appel, "suppression sous les données : $appel");
                self::assertStringNotContainsString("$t/etc/kged", $appel, "suppression de la configuration : $appel");
                $produit = implode('|', array_map(static fn (string $f): string => preg_quote($t . $f, '#'), self::FICHIERS_DU_PRODUIT));
                self::assertMatchesRegularExpression('#^rm -(f|rf) (-- )?((' . $produit . ')$|' . preg_quote($t, '#') . '/opt/kged|/tmp/|' . preg_quote($t, '#') . '/etc/apache2|' . preg_quote($t, '#') . '/etc/php)#', $appel, "suppression hors périmètre du code : $appel");
            }
        }

        // Rejouée sur un système déjà désinstallé : idempotente, données toujours intactes.
        $second = $this->jouer();
        self::assertSame(0, $second['code'], $second['texte']);
        self::assertSame($avant[0], $this->empreintes($donnees[0]));
    }

    /** Garde statique : le script ne contient aucun geste destructeur visant les données ou la base. */
    public function testLeScriptNeCiblePasLesDonneesNiLaBase(): void
    {
        $script = (string) file_get_contents(dirname(__DIR__, 3) . '/tools/installer/desinstaller.sh');
        foreach (explode("\n", $script) as $ligne) {
            if (preg_match('/^\s*#/', $ligne) === 1 || trim($ligne) === '') {
                continue;
            }
            if (preg_match('/\b(rm|rmdir|unlink|shred|find\b.*-delete|truncate)\b/', $ligne) === 1) {
                self::assertDoesNotMatchRegularExpression('/\$DATA|\$ENVFILE|\$ETC\b|\/srv\/|\/etc\/kged|\/etc\/ssl/', $ligne, "suppression visant des données : $ligne");
                $produit = implode('|', array_map(static fn (string $f): string => preg_quote($f, '/'), self::FICHIERS_DU_PRODUIT));
                self::assertMatchesRegularExpression('/\$OPT|(^|\s)(' . $produit . ')\s*$|\$APACHE_CONF|\$POOL_FPM|\/sites-enabled\/kged\.conf|\$tmp|\$LOG/', $ligne, "suppression hors périmètre connu : $ligne");
            }
            self::assertDoesNotMatchRegularExpression('/^\s*(runuser\s.*)?(mysql|mariadb|mysqladmin|mysqldump)\b|DROP\s+(DATABASE|TABLE)|TRUNCATE\s/i', $ligne, "le script touche la base : $ligne");
        }
    }

    /** @return array{code:int, texte:string} */
    private function jouer(): array
    {
        $t = $this->bac;
        $shim = "$t/shim";
        if (!is_dir($shim)) {
            mkdir($shim, 0775, true);
            // Témoins : chaque commande système notée, aucune exécutée (surtout pas le vrai Apache ou systemd de l'hôte).
            foreach (['systemctl', 'service', 'apache2ctl', 'a2dissite', 'runuser', 'crontab', 'mysql', 'mariadb', 'rm'] as $commande) {
                $corps = $commande === 'rm'
                    ? "#!/bin/sh\necho \"rm \$*\" >> " . escapeshellarg("$t/appels.log") . "\nexec /usr/bin/rm \"\$@\"\n"
                    : "#!/bin/sh\necho \"$commande \$*\" >> " . escapeshellarg("$t/appels.log") . "\nexit 0\n";
                file_put_contents("$shim/$commande", $corps);
                chmod("$shim/$commande", 0755);
            }
            file_put_contents("$shim/id", "#!/bin/sh\n[ \"\$1\" = \"-u\" ] && echo 0 && exit 0\nexec /usr/bin/id \"\$@\"\n");
            chmod("$shim/id", 0755);
        }
        $original = (string) file_get_contents(dirname(__DIR__, 3) . '/tools/installer/desinstaller.sh');
        $reecrit = strtr($original, [
            '/var/log/' => "$t/var/log/", '/opt/kged' => "$t/opt/kged", '/etc/' => "$t/etc/",
            '/srv/kged' => "$t/srv/kged", '/usr/local/sbin/kged-maj' => "$t/usr/local/sbin/kged-maj", '/usr/bin/php8.4' => "$t/absent/php8.4",
        ]);
        if (!is_dir("$t/var/log")) {
            mkdir("$t/var/log", 0775, true);
        }
        file_put_contents("$t/desinstaller.sh", $reecrit);
        $proc = proc_open(['/bin/bash', "$t/desinstaller.sh", '--confirmer'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tubes,
            null, ['PATH' => "$shim:/usr/bin:/bin"]);
        $texte = stream_get_contents($tubes[1]) . stream_get_contents($tubes[2]);

        return ['code' => proc_close($proc), 'texte' => $texte];
    }

    private function poser(string $chemin, string $contenu): void
    {
        if (!is_dir(dirname($chemin))) {
            mkdir(dirname($chemin), 0775, true);
        }
        file_put_contents($chemin, $contenu);
    }

    /** @return array<string, string> */
    private function empreintes(string $dossier): array
    {
        $r = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dossier, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if ($f->isFile()) {
                $r[substr($f->getPathname(), strlen($dossier) + 1)] = hash_file('sha256', $f->getPathname());
            }
        }
        ksort($r);

        return $r;
    }

    private function supprimer(string $chemin): void
    {
        if (is_link($chemin) || is_file($chemin)) {
            unlink($chemin);
            return;
        }
        if (!is_dir($chemin)) {
            return;
        }
        foreach (scandir($chemin) ?: [] as $nom) {
            if ($nom !== '.' && $nom !== '..') {
                $this->supprimer($chemin . '/' . $nom);
            }
        }
        rmdir($chemin);
    }
}
