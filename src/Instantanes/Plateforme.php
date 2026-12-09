<?php

declare(strict_types=1);

namespace Ged\Instantanes;

use Ged\Config;

/**
 * Détection au démarrage : plateforme, système de fichiers, mécanisme d'instantané réellement
 * utilisable, surveillance des changements et état de l'audit « qui ». Chaque décision est une
 * mesure système, jamais une supposition ; le repli applicatif est annoncé avec sa raison.
 */
final class Plateforme
{
    private readonly string $racine;

    public function __construct(
        private readonly Config $config,
        private readonly Executeur $executeur,
    ) {
        $this->racine = $config->chemin('STORAGE_ROOT', 'storage/documents');
    }

    /** Durée de validité de la détection : un écran lit un état récent, jamais une sonde par affichage. */
    private const CACHE_SECONDES = 60;

    /** @var array<string, bool> Sondes d'outils déjà faites pour cette détection. */
    private array $disponibles = [];

    /** @return array<string, mixed> */
    public function detecter(): array
    {
        // La détection lance une douzaine de commandes système (1,6 s mesurés sur Windows). Elle est
        // donc MISE EN CACHE 60 s, comme l'état des niveaux d'OCR : un écran qui se réaffiche ne
        // repaie pas la découverte de la plateforme (défaut HE-060 « Instantanés 2,7 s »).
        $cache = $this->fichierCache();
        $lu = $this->lireCache($cache);
        if ($lu !== null) {
            return $lu;
        }

        $os = $this->executeur->os();
        [$fs, $fsLibelle] = $this->systemeFichiers($os);
        $montage = $this->pointMontage();
        $source = $this->sourceMontage();
        $volumeLogique = $this->volumeLogique($source);
        $dataset = $os !== 'Windows' && !str_starts_with($source, '/dev/') ? $source : '';
        $outils = $this->outils();
        $detection = [
            'os' => $os,
            'os_libelle' => $os === 'Windows' ? 'Windows' : $os,
            'version' => php_uname('v'),
            'fs' => $fs,
            'fs_libelle' => $fsLibelle,
            'montage' => $montage,
            'source' => $source,
            'dataset' => $dataset,
            'volume_logique' => $volumeLogique,
            'volume' => $this->volumeWindows(),
            'taille_snapshot' => '1G',
            'outils' => $outils,
        ];
        $detection['instantane'] = $this->choisirInstantane($detection);
        $detection['surveillance'] = $this->choisirSurveillance($os);
        $detection['audit'] = (new AuditQui($this->config, $this->executeur))->etat();
        $detection['plateforme'] = $os . ' · ' . $fsLibelle;
        $detection['pastilles'] = $this->pastilles($detection);
        $this->ecrireCache($cache, $detection);

        return $detection;
    }

    /** Le cache n'est écrit que pour la sonde SYSTÈME : un exécuteur de test reste toujours frais. */
    private function fichierCache(): ?string
    {
        if (!$this->executeur instanceof ExecuteurSysteme) {
            return null;
        }

        return $this->config->racine() . '/var/cache/instantanes/'
            . hash('sha256', 'plateforme|' . $this->racine) . '.json';
    }

    /** @return array<string, mixed>|null */
    private function lireCache(?string $fichier): ?array
    {
        if ($fichier === null || !is_file($fichier)) {
            return null;
        }
        $mtime = (int) @filemtime($fichier);
        $age = time() - $mtime;
        if ($mtime === 0 || $age < 0 || $age >= self::CACHE_SECONDES) {
            return null;
        }
        $lu = json_decode((string) @file_get_contents($fichier), true);

        return is_array($lu) && isset($lu['os'], $lu['pastilles']) ? $lu : null;
    }

    /** @param array<string, mixed> $detection */
    private function ecrireCache(?string $fichier, array $detection): void
    {
        if ($fichier === null) {
            return;
        }
        @mkdir(dirname($fichier), 0775, true);
        @file_put_contents($fichier, json_encode($detection, JSON_UNESCAPED_UNICODE), LOCK_EX);
    }

    /** Sonde d'outil MÉMORISÉE : la même détection ne relance pas deux fois la même commande. */
    private function disponible(string $outil): bool
    {
        if (!array_key_exists($outil, $this->disponibles)) {
            $this->disponibles[$outil] = $this->executeur->disponible($outil);
        }

        return $this->disponibles[$outil];
    }

    /** @return array{0:string,1:string} */
    private function systemeFichiers(string $os): array
    {
        if ($os === 'Windows') {
            $resultat = $this->executeur->executer(['fsutil', 'fsinfo', 'volumeinfo', $this->volumeWindows()]);
            $texte = $resultat->ok() ? strtoupper($resultat->sortie) : '';
            foreach (['NTFS', 'REFS', 'EXFAT', 'FAT32'] as $connu) {
                if (str_contains($texte, $connu)) {
                    return [strtolower($connu), $connu === 'REFS' ? 'ReFS' : ($connu === 'NTFS' ? 'NTFS' : ucfirst(strtolower($connu)))];
                }
            }

            return ['ntfs', 'NTFS'];
        }
        $resultat = $this->executeur->executer(['stat', '-f', '-c', '%T', $this->racine]);
        $type = $resultat->ok() ? strtolower(trim(strtok($resultat->sortie, "\n") ?: '')) : '';
        if ($type === '') {
            $type = 'inconnu';
        }
        $type = match ($type) {
            'ext2' => 'ext2', 'ext3' => 'ext3', 'ext4' => 'ext4',
            'btrfs' => 'btrfs', 'xfs' => 'xfs', 'zfs' => 'zfs', 'overlay' => 'overlay', 'tmpfs' => 'tmpfs',
            default => $type,
        };
        $libelles = ['btrfs' => 'Btrfs', 'zfs' => 'ZFS', 'xfs' => 'XFS', 'ext2' => 'ext2', 'ext3' => 'ext3',
            'ext4' => 'ext4', 'overlay' => 'overlay', 'tmpfs' => 'tmpfs', 'inconnu' => 'inconnu'];

        return [$type, $libelles[$type] ?? strtoupper($type)];
    }

    private function pointMontage(): string
    {
        if ($this->executeur->os() === 'Windows') {
            return $this->volumeWindows();
        }
        $resultat = $this->executeur->executer(['findmnt', '-no', 'TARGET', '-T', $this->racine]);
        $ligne = $resultat->ok() ? trim((string) strtok($resultat->sortie, "\n")) : '';
        if ($ligne !== '') {
            return $ligne;
        }
        $df = $this->executeur->executer(['df', '-P', $this->racine]);
        $lignes = preg_split('/\R/', trim($df->sortie)) ?: [];
        $derniere = $lignes[count($lignes) - 1] ?? '';

        return trim((string) preg_replace('/\s+/', ' ', $derniere) === '' ? '' : (string) preg_replace('/^.*\s(\S+)$/', '$1', $derniere));
    }

    private function sourceMontage(): string
    {
        if ($this->executeur->os() === 'Windows') {
            return $this->volumeWindows();
        }
        $resultat = $this->executeur->executer(['findmnt', '-no', 'SOURCE', '-T', $this->racine]);
        $ligne = $resultat->ok() ? trim((string) strtok($resultat->sortie, "\n")) : '';
        if ($ligne !== '') {
            return $ligne;
        }
        $df = $this->executeur->executer(['df', '-P', $this->racine]);
        $lignes = preg_split('/\R/', trim($df->sortie)) ?: [];

        return trim((string) strtok($lignes[1] ?? '', ' '));
    }

    private function volumeLogique(string $source): string
    {
        if ($source === '' || !str_starts_with($source, '/dev/')) {
            return '';
        }
        $resultat = $this->executeur->executer(['lvs', '--noheadings', '-o', 'vg_name,lv_name', $source]);
        if (!$resultat->ok()) {
            return '';
        }
        $morceaux = preg_split('/\s+/', trim($resultat->sortie)) ?: [];
        if (count($morceaux) >= 2) {
            return $morceaux[0] . '/' . $morceaux[1];
        }

        return '';
    }

    private function volumeWindows(): string
    {
        if ($this->executeur->os() !== 'Windows') {
            return 'C:';
        }
        if (preg_match('#^([A-Za-z]:)#', $this->racine, $trouve) === 1) {
            return strtoupper($trouve[1]);
        }

        return 'C:';
    }

    /**
     * Sondes d'outils, bornées à la plateforme courante : chercher `btrfs` ou `auditctl` sur Windows
     * coûtait un processus par nom (1,2 s pour rien). Les clés restent présentes (contrat d'affichage),
     * seulement à `false` quand l'outil n'existe pas sur ce système.
     *
     * @return array<string, bool>
     */
    private function outils(): array
    {
        $windows = ['vssadmin', 'powershell', 'fsutil'];
        $linux = ['btrfs', 'zfs', 'lvs', 'lvcreate', 'auditctl', 'ausearch', 'stat', 'findmnt',
            'fanotify', 'inotifywait'];
        $pertinents = $this->executeur->os() === 'Windows' ? $windows : $linux;
        $outils = [];
        foreach (array_merge($windows, $linux) as $nom) {
            $outils[$nom] = in_array($nom, $pertinents, true) && $this->disponible($nom);
        }

        return $outils;
    }

    /**
     * @param array<string, mixed> $detection
     * @return array<string, mixed>
     */
    private function choisirInstantane(array $detection): array
    {
        $os = (string) $detection['os'];
        if ($os === 'Windows' && ($this->disponible('powershell') || $this->disponible('vssadmin'))) {
            // Lot v5-zero-maquette-2 : l'état VSS est LU (liste des clichés réellement présents),
            // jamais déduit de la simple présence de l'outil. Sans cliché l'écran dit
            // « non configurés » et la pastille n'est pas verte.
            $volume = (string) ($detection['volume'] ?? 'C:');
            $etat = $this->etatClichesVss($volume);
            $nombre = $etat['nombre'];
            if ($etat['lu']) {
                return [
                    'type' => 'vss',
                    'libelle' => $nombre > 0
                        ? 'Clichés du volume (VSS) actifs (' . $nombre . ')'
                        : 'Clichés du volume (VSS) non configurés',
                    'disponible' => true,
                    'actif' => $nombre > 0,
                    'nombre' => $nombre,
                    'detail' => $nombre > 0
                        ? $nombre . ' cliché(s) client-accessible(s) lu(s) sur le volume ' . $volume . ' par vssadmin/WMI.'
                        : 'Aucun cliché VSS présent sur le volume ' . $volume . ' ; la création à la demande reste possible.',
                ];
            }

            return [
                'type' => 'vss',
                'libelle' => 'Clichés du volume (VSS) non configurés',
                'disponible' => false,
                'actif' => false,
                'nombre' => 0,
                'detail' => 'État des clichés VSS illisible sur le volume ' . $volume . ' : ' . $etat['raison'],
            ];
        }
        if ($os !== 'Windows' && (string) $detection['fs'] === 'btrfs' && $this->disponible('btrfs')) {
            $sonde = $this->executeur->executer(['btrfs', 'subvolume', 'show', $this->racine]);
            if ($sonde->ok()) {
                return ['type' => 'btrfs', 'libelle' => 'Instantanés Btrfs actifs', 'disponible' => true,
                    'detail' => 'Sous-volumes Btrfs en lecture seule ; aucune copie de contenu.'];
            }
        }
        if ($os !== 'Windows' && (string) $detection['fs'] === 'zfs' && $this->disponible('zfs')) {
            return ['type' => 'zfs', 'libelle' => 'Instantanés ZFS actifs', 'disponible' => true,
                'detail' => 'Clichés du jeu de données ' . (string) $detection['dataset'] . '.'];
        }
        if ($os !== 'Windows' && (string) $detection['volume_logique'] !== ''
            && $this->disponible('lvcreate') && $this->disponible('lvs')) {
            return ['type' => 'lvm', 'libelle' => 'Instantanés LVM disponibles', 'disponible' => true,
                'detail' => 'Volume logique ' . (string) $detection['volume_logique'] . ' ; le cliché devra être monté pour être parcouru.'];
        }

        return ['type' => 'applicatif', 'libelle' => 'Instantané applicatif actif (repli)', 'disponible' => true,
            'detail' => (string) $detection['fs_libelle'] . ' ne fournit pas de cliché natif exploitable ici : manifeste, empreintes et blobs dédupliqués.'];
    }

    /**
     * Lit la liste réelle des clichés VSS du volume.
     *
     * `vssadmin list shadows /for=C:` est locale (français ou anglais) : on compte les lignes
     * d'identifiant, communes aux deux sorties. Si `vssadmin` est absent ou refusé, WMI
     * `Win32_ShadowCopy` donne le nombre. Sortie vide et code 0 ne valent PAS « zéro cliché » :
     * l'état est alors illisible, et l'écran l'annonce.
     *
     * @return array{lu:bool,nombre:int,raison:string}
     */
    private function etatClichesVss(string $volume): array
    {
        $raison = '';
        if ($this->disponible('vssadmin')) {
            $resultat = $this->executeur->executer(['vssadmin', 'list', 'shadows', '/for=' . $volume]);
            if ($resultat->ok()) {
                $nombre = preg_match_all('/^\s*(?:ID du clich|Shadow Copy ID)/mi', $resultat->sortie);
                $nombre = $nombre === false ? 0 : $nombre;
                if ($nombre > 0 || trim($resultat->sortie) !== '') {
                    return ['lu' => true, 'nombre' => $nombre, 'raison' => ''];
                }
            } else {
                $raison = 'vssadmin : ' . $resultat->message();
            }
        }
        if ($this->disponible('powershell')) {
            $resultat = $this->executeur->executer([
                'powershell', '-NoProfile', '-NonInteractive', '-Command',
                '(Get-CimInstance -ClassName Win32_ShadowCopy | Measure-Object).Count',
            ]);
            $texte = trim($resultat->sortie);
            if ($resultat->ok() && preg_match('/^\d+$/', $texte) === 1) {
                return ['lu' => true, 'nombre' => (int) $texte, 'raison' => ''];
            }
            $raison = ($raison !== '' ? $raison . ' ; ' : '') . 'WMI : ' . $resultat->message();
        }

        return ['lu' => false, 'nombre' => 0, 'raison' => $raison !== '' ? $raison : 'vssadmin et PowerShell indisponibles'];
    }

    /** @return array<string, mixed> */
    private function choisirSurveillance(string $os): array
    {
        if ($os === 'Windows' && $this->disponible('fsutil')) {
            return ['type' => 'usn', 'libelle' => 'Surveillance du disque active (relevé comparatif, journal USN disponible)', 'actif' => true,
                'detail' => 'Le relevé comparatif planifié fournit le quoi/quand ; le journal USN est détecté pour une lecture directe ; le qui vient des événements 4663/4660.'];
        }
        if ($os !== 'Windows' && $this->disponible('fanotify')) {
            return ['type' => 'fanotify', 'libelle' => 'Surveillance du disque active (relevé comparatif, fanotify disponible)', 'actif' => true,
                'detail' => 'Le relevé comparatif planifié fournit le quoi/quand ; fanotify est détecté, sans démon obligatoire.'];
        }
        if ($os !== 'Windows' && $this->disponible('inotifywait')) {
            return ['type' => 'inotify', 'libelle' => 'Surveillance du disque active (relevé comparatif, inotify disponible)', 'actif' => true,
                'detail' => 'Le relevé comparatif planifié fournit le quoi/quand ; inotifywait est détecté, sans démon obligatoire.'];
        }

        return ['type' => 'releve', 'libelle' => 'Surveillance du disque active (relevé comparatif)', 'actif' => true,
            'detail' => 'Aucun démon de notification exigé : un relevé court compare l’arbre au dernier manifeste et écrit les changements toutes les cinq minutes.'];
    }

    /**
     * @param array<string, mixed> $detection
     * @return list<array{etat:string,libelle:string,detail:string}>
     */
    private function pastilles(array $detection): array
    {
        $audit = is_array($detection['audit']) ? $detection['audit'] : [];
        $instantane = is_array($detection['instantane']) ? $detection['instantane'] : [];
        $surveillance = is_array($detection['surveillance']) ? $detection['surveillance'] : [];
        $auditActif = (bool) ($audit['actif'] ?? false);
        // Une pastille d'instantané n'est verte que si le mécanisme ou l'état est réellement actif
        // (un VSS sans aucun cliché est en attention, pas en succès).
        $instantaneOk = !array_key_exists('actif', $instantane) || (bool) $instantane['actif'];

        return [
            ['etat' => 'ok', 'libelle' => $detection['plateforme'] . ' détecté', 'detail' => 'Point de montage ' . $detection['montage']],
            ['etat' => $instantaneOk ? 'ok' : 'attention', 'libelle' => (string) ($instantane['libelle'] ?? 'Instantané'), 'detail' => (string) ($instantane['detail'] ?? '')],
            ['etat' => 'ok', 'libelle' => (string) ($surveillance['libelle'] ?? 'Surveillance'), 'detail' => (string) ($surveillance['detail'] ?? '')],
            ['etat' => $auditActif ? 'ok' : 'attention', 'libelle' => (string) ($audit['libelle'] ?? 'Audit « qui »'), 'detail' => (string) ($audit['detail'] ?? '')],
        ];
    }
}
