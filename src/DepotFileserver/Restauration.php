<?php

declare(strict_types=1);

namespace Ged\DepotFileserver;

use Ged\Config;
use Ged\Securite\JournalAudit;

/**
 * RESTAURATION depuis le dépôt séparé.
 *
 * `DepotSepare::conserver()` (appelé par la veille) garantit chaque contenu par son empreinte
 * sha256, mais ne le rend pas. Ce service rend ce que le dépôt contient et remet un contenu en
 * place, avec les règles de sûreté du secteur :
 *
 * - **inventaire** : pour un chemin exact ou un dossier, les versions conservées et les fichiers
 *   disparus du serveur de fichiers hors GED, avec leur date et leur empreinte, chacune restaurable ;
 * - **copie préalable** du fichier vivant s'il existe (jamais d'écrasement sans copie) dans
 *   `.depot-fileserver/restaurations/<horodatage>/` ;
 * - **écriture temp + rename** dans le dossier de destination, empreinte vérifiée après écriture :
 *   une coupure ne publie jamais un fichier tronqué ;
 * - un fichier **supprimé** revient à son emplacement d'origine ; si la place est occupée, il est
 *   écrit À CÔTÉ sous un nom dédoublonné, jamais par-dessus ;
 * - **journal d'audit** : qui, quoi, quand (action `restauration_depot_separe`).
 *
 * Le dossier fait foi : aucune écriture en base, aucun état bloquant. Portable Windows/Linux.
 */
final class Restauration
{
    public const ACTION_AUDIT = 'restauration_depot_separe';

    /** Nombre d'entrées montrées par l'inventaire : l'écran ne charge jamais un fonds entier. */
    private const LIMITE_INVENTAIRE = 200;

    private const LIBELLES = [
        'supprime' => 'Disparu du serveur de fichiers',
        'modifie' => 'Modifié hors application',
        'version' => 'Version conservée',
    ];

    public function __construct(
        private readonly string $racine,
        private readonly DepotSepare $depotSepare,
        private readonly ?JournalAudit $audit = null,
        private readonly ?string $etatDir = null,
    ) {
    }

    public static function depuisConfig(Config $config, ?int $sourceId = null): self
    {
        $sourceId ??= 1;
        $source = $sourceId > 1 ? (new \Ged\Sources\Sources($config))->parId($sourceId) : null;
        $racine = $source !== null
            ? (string) $source['racine']
            : $config->chemin('STORAGE_ROOT', 'storage/documents');
        $etatDir = $sourceId > 1 ? Veille::etatSource($config, $sourceId) : null;

        return new self(
            $racine,
            new DepotSepare(Veille::depotSepareSource($config, $sourceId)),
            new JournalAudit($config->chemin('SECURITE_DOSSIER', 'var/securite') . '/audit.ndjson'),
            $etatDir,
        );
    }

    public function racine(): string
    {
        return rtrim(str_replace('\\', '/', $this->racine), '/');
    }

    private function dossierInterne(): string
    {
        return $this->etatDir !== null
            ? rtrim(str_replace('\\', '/', $this->etatDir), '/')
            : $this->racine() . '/' . Arborescence::INTERNE;
    }

    /**
     * Ce que le dépôt séparé peut RENDRE pour un chemin exact (`$chemin`) ou un dossier
     * (`$dossier`) : uniquement des états antérieurs, jamais le contenu déjà en place.
     *
     * Chaque entrée porte son empreinte, sa taille, sa date (celle du changement constaté par la
     * veille quand il y en a un, sinon celle de la conservation) et son motif : `supprime` (le
     * chemin a disparu du serveur de fichiers), `modifie` (le contenu d'avant une modification hors
     * application), `version` (contenu plus ancien). Le contenu qui est déjà en place n'est pas une
     * version à revenir : il est écarté, sinon un fonds de 2 000 fichiers remplirait l'onglet de
     * lignes inutiles et cacherait les vrais changements hors GED. Un contenu absent du dépôt
     * (`objet_present` faux) n'est pas restaurable et le dit.
     *
     * @return array{chemin:string, dossier:string, entrees:list<array<string,mixed>>, erreur:?string}
     */
    public function inventaire(string $chemin = '', string $dossier = '', int $limite = self::LIMITE_INVENTAIRE): array
    {
        $chemin = trim(str_replace('\\', '/', $chemin));
        $dossier = rtrim(trim(str_replace('\\', '/', $dossier)), '/');
        $resultat = ['chemin' => $chemin, 'dossier' => $dossier, 'entrees' => [], 'erreur' => null];
        try {
            $manifeste = (new Manifeste($this->racine(), $this->etatDir))->lire()['fichiers'];
            /** @var array<string, array<string,mixed>> $entrees */
            $entrees = [];
            foreach ($this->depotSepare->versions(
                $chemin !== '' ? $chemin : null,
                $dossier !== '' ? $dossier : null,
            ) as $version) {
                $relatif = $version['chemin_origine'];
                $ancien = $manifeste[$relatif] ?? null;
                $absent = is_array($ancien) && ($ancien['etat'] ?? 'present') === 'absent';
                $courante = is_array($ancien) ? (string) ($ancien['empreinte'] ?? '') : '';
                $motif = match (true) {
                    $absent => 'supprime',
                    $courante === $version['empreinte'] => 'actuel',
                    // Contenu plus ancien, ou chemin jamais relevé : c'est une version conservée.
                    default => 'version',
                };
                if ($motif === 'actuel') {
                    continue;   // le contenu en place n'est pas un état à retrouver
                }
                $cle = $relatif . '|' . $version['empreinte'];
                $entrees[$cle] = $this->entree($version['empreinte'], $relatif, $version['taille'],
                    $version['vu_le'], $motif, $absent, $version['objet_present']);
            }

            // Les changements faits HORS GED nomment leur version restaurable : l'ancien contenu d'un
            // fichier modifié, le contenu d'un fichier supprimé. Leur date est celle du relevé.
            $veille = new Veille($this->racine(), $this->depotSepare, new HorlogeSysteme(), false, $this->etatDir, false);
            foreach ($veille->journal(1000) as $evenement) {
                $type = (string) ($evenement['type'] ?? '');
                $relatif = (string) ($evenement['chemin'] ?? '');
                if ($relatif === '' || ($chemin !== '' && $relatif !== $chemin)) {
                    continue;
                }
                if ($dossier !== '' && $relatif !== $dossier && !str_starts_with($relatif, $dossier . '/')) {
                    continue;
                }
                $empreinte = match ($type) {
                    'supprime' => (string) ($evenement['empreinte'] ?? ''),
                    'modifie' => (string) ($evenement['ancienne_empreinte'] ?? ''),
                    default => '',
                };
                if ($empreinte === '') {
                    continue;
                }
                $cle = $relatif . '|' . $empreinte;
                $absent = $type === 'supprime';
                $existante = $entrees[$cle] ?? null;
                $entree = $this->entree(
                    $empreinte,
                    $relatif,
                    (int) ($existante['taille'] ?? 0),
                    (string) ($evenement['instant'] ?? ($existante['date'] ?? '')),
                    $type,
                    $absent,
                    (bool) ($existante['objet_present'] ?? $this->depotSepare->aCopie($empreinte)),
                );
                // Provenance lue au journal de veille : qui (avec sa certitude) et l'ancienne
                // empreinte du geste hors GED. Une suppression porte l'empreinte d'origine dans
                // `ancienne_empreinte` (et dans `empreinte` pour compatibilité de restauration).
                $entree['qui'] = trim((string) ($evenement['qui'] ?? ''));
                $entree['qui_certitude'] = trim((string) ($evenement['qui_certitude'] ?? ''));
                $entree['qui_source'] = trim((string) ($evenement['qui_source'] ?? ''));
                $entree['ancienne_empreinte'] = trim((string) ($evenement['ancienne_empreinte']
                    ?? ($type === 'supprime' ? $empreinte : '')));
                $entree['type_evenement'] = $type;
                $entrees[$cle] = $entree;
            }

            $liste = array_values($entrees);
            usort($liste, static fn (array $a, array $b): int => strcmp((string) $b['date'], (string) $a['date']));
            $resultat['entrees'] = array_slice($liste, 0, max(1, $limite));
        } catch (\Throwable $e) {
            $resultat['erreur'] = 'dépôt séparé illisible : ' . $e->getMessage();
        }

        return $resultat;
    }

    /**
     * @return array{empreinte:string, chemin:string, empreinte_courte:string, taille:int,
     *               taille_affichage:string, date:string, date_affichage:string, motif:string,
     *               libelle:string, absent:bool, objet_present:bool, restaurable:bool,
     *               qui:string, qui_certitude:string, qui_source:string, ancienne_empreinte:string,
     *               type_evenement:string}
     */
    private function entree(
        string $empreinte,
        string $chemin,
        int $taille,
        ?string $date,
        string $motif,
        bool $absent,
        bool $objetPresent,
    ): array {
        $date = (string) $date;

        return [
            'empreinte' => $empreinte,
            'chemin' => $chemin,
            'empreinte_courte' => substr($empreinte, 0, 12),
            'taille' => $taille,
            'taille_affichage' => self::tailleLisible($taille),
            'date' => $date,
            'date_affichage' => self::instantLisible($date),
            'motif' => $motif,
            'libelle' => self::LIBELLES[$motif] ?? $motif,
            'absent' => $absent,
            'objet_present' => $objetPresent,
            'restaurable' => $objetPresent,
            'qui' => '',
            'qui_certitude' => '',
            'qui_source' => '',
            'ancienne_empreinte' => '',
            'type_evenement' => $motif,
        ];
    }

    /**
     * Remet le contenu conservé sous `$empreinte` à l'emplacement `$chemin`, sans jamais écraser sans
     * copie. Rend le chemin réellement écrit (`destination`, qui diffère de `chemin` quand la place
     * était occupée), la copie préalable s'il y en a eu une, et le message de résultat affiché.
     *
     * @return array{chemin:string, destination:string, empreinte:string, copie:?string, cote:bool,
     *               taille:int, message:string}
     */
    public function restaurer(string $empreinte, string $chemin, string $auteur): array
    {
        $empreinte = strtolower(trim($empreinte));
        if (preg_match('/^[0-9a-f]{64}$/', $empreinte) !== 1) {
            throw new \RuntimeException('empreinte sha256 invalide');
        }
        $objet = $this->depotSepare->cheminObjet($empreinte);
        if (!is_file($objet)) {
            throw new \RuntimeException('contenu absent du dépôt séparé (' . substr($empreinte, 0, 12) . ')');
        }
        $relatif = $this->cheminRelatif($chemin);
        $absolu = $this->racine() . '/' . $relatif;
        $manifeste = (new Manifeste($this->racine(), $this->etatDir))->lire()['fichiers'];
        $ancien = $manifeste[$relatif] ?? null;
        // Le contenu est ATTENDU à cet emplacement (fichier suivi, présent au dernier relevé) : la
        // restauration remplace donc le fichier vivant, APRÈS l'avoir copié. Sinon le chemin est
        // celui d'un fichier disparu : on ne recouvre jamais une place réoccupée entre-temps.
        $attendu = is_array($ancien) && ($ancien['etat'] ?? 'present') === 'present';

        $destination = $absolu;
        $copie = null;
        $cote = false;
        if (is_file($absolu) && $attendu) {
            $copie = $this->copierVivant($absolu, $relatif);
        } elseif (file_exists($absolu)) {
            $destination = $this->nomLibre($absolu);
            $cote = true;
        }

        $this->ecrireAtomique($objet, $destination, $empreinte);
        $this->journaliser($relatif, $destination, $empreinte, $copie, $auteur);
        $destinationRelatif = substr(str_replace('\\', '/', $destination), strlen($this->racine()) + 1);
        $taille = (int) (filesize($destination) ?: 0);

        $message = $cote
            ? sprintf('« %s » restauré à côté sous « %s » : l’emplacement d’origine était occupé.', $relatif, $destinationRelatif)
            : sprintf('« %s » restauré à son emplacement d’origine.', $relatif);
        $message .= ' Empreinte sha256 vérifiée : ' . substr($empreinte, 0, 12) . '.';
        if ($copie !== null) {
            $message .= ' La version qui était en place a été copiée dans '
                . substr(str_replace('\\', '/', $copie), strlen($this->racine()) + 1) . '.';
        }

        return [
            'chemin' => $relatif,
            'destination' => $destinationRelatif,
            'empreinte' => $empreinte,
            'copie' => $copie,
            'cote' => $cote,
            'taille' => $taille,
            'message' => $message,
        ];
    }

    /**
     * Chemin relatif normalisé DANS le fonds : séparateurs `/`, aucun segment vide, aucun `..`, ni
     * racine absolue, ni dossier interne. Un chemin hors du fonds est refusé AVANT toute écriture.
     */
    private function cheminRelatif(string $chemin): string
    {
        $relatif = str_replace('\\', '/', trim($chemin));
        $relatif = (string) preg_replace('#/+#', '/', $relatif);
        $relatif = (string) preg_replace('#^\./#', '', $relatif);
        $relatif = rtrim($relatif, '/');
        if ($relatif === '') {
            throw new \RuntimeException('chemin de restauration vide');
        }
        if (str_starts_with($relatif, '/') || preg_match('#^[A-Za-z]:#', $relatif) === 1) {
            throw new \RuntimeException('chemin de restauration hors du fonds : ' . $chemin);
        }
        foreach (explode('/', $relatif) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                throw new \RuntimeException('chemin de restauration hors du fonds : ' . $chemin);
            }
            if (str_starts_with($segment, '.')) {
                throw new \RuntimeException('chemin interne du dépôt, jamais un document : ' . $chemin);
            }
        }

        return $relatif;
    }

    /**
     * Copie le fichier vivant AVANT tout écrasement, dans le dossier interne du dépôt. La copie
     * passe par un temporaire et son empreinte est vérifiée : une copie ratée arrête la restauration
     * (jamais d'écrasement sans copie).
     */
    private function copierVivant(string $absolu, string $relatif): string
    {
        $source = Arborescence::empreinte($absolu);
        $dossier = $this->dossierInterne() . '/restaurations/'
            . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(3));
        $copie = $dossier . '/' . $relatif;
        Arborescence::assurerDossier(dirname($copie));
        $temporaire = $copie . '.part';
        if (!@copy($absolu, $temporaire) || Arborescence::empreinte($temporaire) !== $source || !@rename($temporaire, $copie)) {
            @unlink($temporaire);
            throw new \RuntimeException('copie préalable impossible de ' . $relatif . ' : restauration annulée');
        }

        return $copie;
    }

    /**
     * Écrit le contenu conservé dans un temporaire du dossier de destination, vérifie son empreinte,
     * puis le renomme : le nom final n'existe qu'avec un contenu complet et conforme.
     */
    private function ecrireAtomique(string $objet, string $destination, string $empreinte): void
    {
        Arborescence::assurerDossier(dirname($destination));
        $temporaire = dirname($destination) . '/.' . basename($destination) . '.' . bin2hex(random_bytes(4)) . '.part';
        if (!@copy($objet, $temporaire)) {
            @unlink($temporaire);
            throw new \RuntimeException('écriture impossible vers ' . $destination);
        }
        $calculee = Arborescence::empreinte($temporaire);
        if ($calculee !== $empreinte) {
            @unlink($temporaire);
            throw new \RuntimeException('contenu du dépôt séparé altéré : empreinte ' . substr($calculee, 0, 12)
                . ' au lieu de ' . substr($empreinte, 0, 12) . ' — rien n’a été écrit');
        }
        if (!@rename($temporaire, $destination)) {
            @unlink($temporaire);
            throw new \RuntimeException('renommage impossible vers ' . $destination);
        }
        if (Arborescence::empreinte($destination) !== $empreinte) {
            throw new \RuntimeException('empreinte du fichier restauré différente de celle du dépôt séparé : '
                . $destination);
        }
    }

    /** Nom libre à côté du fichier occupé : `facture (restauré).txt`, puis `facture (restauré 2).txt`. */
    private function nomLibre(string $absolu): string
    {
        $dossier = dirname($absolu);
        $nom = basename($absolu);
        $extension = pathinfo($nom, PATHINFO_EXTENSION);
        $base = $extension !== '' ? substr($nom, 0, -(strlen($extension) + 1)) : $nom;
        $suffixe = $extension !== '' ? '.' . $extension : '';
        $candidat = $dossier . '/' . $base . ' (restauré)' . $suffixe;
        for ($numero = 2; file_exists($candidat); ++$numero) {
            $candidat = $dossier . '/' . $base . ' (restauré ' . $numero . ')' . $suffixe;
        }

        return $candidat;
    }

    private function journaliser(string $chemin, string $destination, string $empreinte, ?string $copie, string $auteur): void
    {
        if ($this->audit === null) {
            return;
        }
        try {
            $this->audit->ajouter(self::ACTION_AUDIT, $auteur, [
                'chemin' => $chemin,
                'destination' => substr(str_replace('\\', '/', $destination), strlen($this->racine()) + 1),
                'empreinte' => $empreinte,
                'copie' => $copie === null ? '' : substr(str_replace('\\', '/', $copie), strlen($this->racine()) + 1),
            ]);
        } catch (\Throwable $e) {
            // Le fichier est en place : le dire, avec sa destination, plutôt qu'un échec muet.
            throw new \RuntimeException('fichier restauré sous ' . $chemin . ' mais journal d’audit non écrit : '
                . $e->getMessage(), 0, $e);
        }
    }

    private static function tailleLisible(int $octets): string
    {
        if ($octets < 1024) {
            return $octets . ' o';
        }
        if ($octets < 1024 * 1024) {
            return number_format($octets / 1024, 1, ',', ' ') . ' Ko';
        }

        return number_format($octets / (1024 * 1024), 1, ',', ' ') . ' Mo';
    }

    /** Date lisible en heure locale Europe/Zurich, ou `—` quand elle n'est pas connue. */
    private static function instantLisible(string $instant): string
    {
        if ($instant === '') {
            return '—';
        }
        try {
            return (new \DateTimeImmutable($instant))
                ->setTimezone(new \DateTimeZone('Europe/Zurich'))->format('d/m/Y H:i');
        } catch (\Exception) {
            return $instant;
        }
    }
}
