<?php

declare(strict_types=1);

namespace Ged\Tests\Classement;

use Ged\Base;
use Ged\Classement\ClasseurGed;
use Ged\Classement\ClientIa;
use Ged\Classement\ClientIaNul;
use Ged\Classement\Habitudes;
use Ged\Classement\Schema;
use Ged\Config;
use Ged\Socle\Nomenclature;
use Ged\Socle\Registre;
use PDO;
use RuntimeException;

/**
 * Socle commun des oracles du secteur Classement : base gedv2_test remise à neuf, table d'apprentissage
 * vide, fonds de test ISOLÉ (STORAGE_ROOT temporaire) dont la nomenclature porte les types que le
 * classement sait lire. Aucune donnée réelle, aucun appel réseau (le client IA est toujours injecté).
 */
trait SupportClassement
{
    /** Types du corpus de non-régression : la nomenclature du fonds de test les déclare tous. */
    private const TYPES_CORPUS = ['Facture', 'Note de crédit', 'Contrat', 'Correspondance', 'Reçu', 'Document RH',
        'Autre', 'Décompte', 'Relevé', 'Attestation', 'Police d’assurance', 'Avis d’impôt', 'Décision', 'Courrier',
        'Vehicule'];

    private PDO $pdo;
    private Config $config;
    private string $storageTest = '';
    private ?string $storageAvant = null;

    protected function setUpClassement(): void
    {
        $avant = getenv('STORAGE_ROOT');
        $this->storageAvant = $avant === false ? null : (string) $avant;
        $this->storageTest = sys_get_temp_dir() . '/gedv2-cls-' . bin2hex(random_bytes(4));
        mkdir($this->storageTest, 0775, true);
        putenv('STORAGE_ROOT=' . $this->storageTest);
        Registre::oublier();

        $this->config = new Config(dirname(__DIR__, 3));
        self::assertSame('gedv2_test', $this->config->get('DB_NAME'), 'les tests ne touchent que gedv2_test');
        Base::assurerBase($this->config);
        $this->pdo = Base::pdo($this->config);
        // Base de TEST uniquement : on repart d'une mémoire vide pour que l'apprentissage soit reproductible.
        $this->pdo->exec('DROP TABLE IF EXISTS classement_choix, classement_modele, classement_expertise');
        Schema::installer($this->pdo);

        $nomenclature = new Nomenclature($this->config);
        $nomenclature->assurer();
        foreach (self::TYPES_CORPUS as $type) {
            try {
                $nomenclature->ajouter($type);
            } catch (RuntimeException) {
                // déjà livré par la graine : la nomenclature reste idempotente
            }
        }
    }

    protected function tearDown(): void
    {
        $this->tearDownClassement();
    }

    protected function tearDownClassement(): void
    {
        // La base gedv2_test est PARTAGÉE entre fichiers : ce que la classe a appris (modèle bayésien,
        // habitudes, expertise) est effacé en sortie. Sans cela, l'ordre des fichiers décide du résultat
        // d'un autre contrat (échec du 03.12 : ClasseurGedContratTest héritait d'un score de 0,81).
        foreach (['classement_modele', 'classement_choix', 'classement_expertise'] as $table) {
            $this->pdo->exec('DELETE FROM ' . $table);
        }
        $this->storageAvant === null ? putenv('STORAGE_ROOT') : putenv('STORAGE_ROOT=' . $this->storageAvant);
        Registre::oublier();
    }

    /** Un classeur branché sur la base de test, sans IA par défaut (aucun appel réseau). */
    private function classeur(?ClientIa $ia = null): ClasseurGed
    {
        return new ClasseurGed($this->config, $this->pdo, $ia ?? new ClientIaNul(), new Habitudes($this->pdo));
    }
}
