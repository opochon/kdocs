<?php

declare(strict_types=1);

namespace Ged\Instantanes;

use Ged\Config;

/**
 * Audit d'accès aux objets : Windows 4663/4660 (SACL + Audit File System), Linux auditd (-w … -k kged).
 * Quand il n'est pas actif, la page le dit et propose une configuration ; les événements sans auteur
 * s'affichent « compte inconnu », jamais un vide trompeur.
 */
final class AuditQui
{
    private readonly string $racine;

    public function __construct(
        private readonly Config $config,
        private readonly Executeur $executeur,
    ) {
        $this->racine = $config->chemin('STORAGE_ROOT', 'storage/documents');
    }

    /** @return array{actif:bool,mecanisme:string,libelle:string,detail:string,droits:string,regle:string,configurable:bool} */
    public function etat(): array
    {
        return $this->executeur->os() === 'Windows' ? $this->etatWindows() : $this->etatLinux();
    }

    /** @return array{actif:bool,mecanisme:string,libelle:string,detail:string,droits:string,regle:string,configurable:bool} */
    private function etatLinux(): array
    {
        $base = [
            'actif' => false,
            'mecanisme' => 'auditd',
            'libelle' => 'Audit « qui » inactif — compte inconnu',
            'detail' => 'Sans règle auditd, les changements directs s’affichent « compte inconnu ». Droits nécessaires : root (CAP_AUDIT_CONTROL) pour auditctl -w ; persistance dans /etc/audit/rules.d/kged.rules avec augenrules --load.',
            'droits' => 'root (CAP_AUDIT_CONTROL)',
            'regle' => '-w ' . $this->racine . ' -p wa -k kged',
            'configurable' => true,
        ];
        if (!$this->executeur->disponible('auditctl')) {
            return $base;
        }
        $etat = $this->executeur->executer(['auditctl', '-s']);
        if (!$etat->ok() || preg_match('/enabled\s+([12])/i', $etat->sortie, $trouve) !== 1) {
            return $base;
        }
        $regles = $this->executeur->executer(['auditctl', '-l']);
        if (!$regles->ok() || !str_contains(str_replace('\\', '/', $regles->sortie), str_replace('\\', '/', $this->racine))) {
            $base['libelle'] = 'Audit « qui » partiel — aucune règle sur la bibliothèque';
            $base['detail'] = 'auditd est actif mais aucune règle -w ne surveille ' . $this->racine . '. Les événements sans auteur s’affichent « compte inconnu ».';

            return $base;
        }

        return [
            'actif' => true,
            'mecanisme' => 'auditd',
            'libelle' => 'Audit « qui » actif (auditd)',
            'detail' => 'auditd journalise les écritures et changements d’attributs de la bibliothèque ; le rapport fusionne ses événements avec le journal applicatif.',
            'droits' => 'root (CAP_AUDIT_CONTROL) pour modifier la règle',
            'regle' => '-w ' . $this->racine . ' -p wa -k kged',
            'configurable' => false,
        ];
    }

    /** @return array{actif:bool,mecanisme:string,libelle:string,detail:string,droits:string,regle:string,configurable:bool} */
    private function etatWindows(): array
    {
        $auditpol = $this->executeur->executer(['auditpol', '/get', '/subcategory:Système de fichiers']);
        $actif = $auditpol->ok() && preg_match('/succ/i', $auditpol->sortie) === 1;

        return $actif
            ? [
                'actif' => true,
                'mecanisme' => 'audit-objet',
                'libelle' => 'Audit « qui » actif (4663/4660)',
                'detail' => 'La stratégie Audit File System est active ; les 4663/4660 du journal Sécurité nomment l’auteur des accès et suppressions directs.',
                'droits' => 'Administrateur local pour modifier la stratégie et la SACL',
                'regle' => 'SACL sur ' . $this->racine . ' + Audit File System (succès et échec)',
                'configurable' => false,
            ]
            : [
                'actif' => false,
                'mecanisme' => 'audit-objet',
                'libelle' => 'Audit « qui » inactif — compte inconnu',
                'detail' => 'Les événements 4663/4660 exigent la stratégie Audit File System ET une SACL sur le dossier. Sans elles, l’auteur s’affiche « compte inconnu ».',
                'droits' => 'Administrateur local + stratégie Audit File System',
                'regle' => 'SACL sur ' . $this->racine . ' + Audit File System (succès et échec)',
                'configurable' => true,
            ];
    }

    /**
     * @return list<array{horodatage:string,chemin:string,action:string,auteur:string,qui_complet:string}>
     */
    public function evenements(int $depuis): array
    {
        return $this->executeur->os() === 'Windows' ? $this->evenementsWindows($depuis) : $this->evenementsLinux($depuis);
    }

    /**
     * @return list<array{horodatage:string,chemin:string,action:string,auteur:string,qui_complet:string}>
     */
    private function evenementsLinux(int $depuis): array
    {
        if (!$this->executeur->disponible('ausearch')) {
            return [];
        }
        $resultat = $this->executeur->executer(['ausearch', '-k', 'kged', '-i', '-ts', date('m/d/Y H:i:s', $depuis)]);
        if (!$resultat->ok() || trim($resultat->sortie) === '') {
            return [];
        }

        /** @var array<string, array{auteur:string,qui:string,horodatage:int,chemins:list<array{nom:string,type:string}>}> $groupes */
        $groupes = [];
        foreach (preg_split('/\R/', $resultat->sortie) ?: [] as $ligne) {
            if (preg_match('/msg=audit\((\d+)(?:\.\d+)?:\d+\)/', $ligne, $audit) !== 1) {
                continue;
            }
            $cle = $audit[1];
            $groupes[$cle] ??= ['auteur' => '', 'qui' => 'compte inconnu', 'horodatage' => (int) $audit[1], 'chemins' => []];
            if (str_contains($ligne, 'type=SYSCALL')) {
                $auteur = $this->auteurLigne($ligne);
                $groupes[$cle]['auteur'] = $auteur;
                $groupes[$cle]['qui'] = $auteur !== '' ? $auteur : 'compte inconnu';
            }
            if (str_contains($ligne, 'type=PATH') && preg_match('/\bname="([^"]+)"/', $ligne, $nom) === 1) {
                $type = preg_match('/\bnametype=([A-Z_]+)/', $ligne, $t) === 1 ? $t[1] : 'NORMAL';
                $groupes[$cle]['chemins'][] = ['nom' => $nom[1], 'type' => $type];
            }
        }

        $evenements = [];
        foreach ($groupes as $groupe) {
            foreach ($groupe['chemins'] as $chemin) {
                $relatif = $this->relatif($chemin['nom']);
                if ($relatif === '') {
                    continue;
                }
                $evenements[] = [
                    'horodatage' => Dates::iso($groupe['horodatage'] > 0 ? $groupe['horodatage'] : time()),
                    'chemin' => $relatif,
                    'action' => $this->actionDepuisNametype($chemin['type']),
                    'auteur' => $groupe['qui'],
                    'qui_complet' => $groupe['qui'],
                ];
            }
        }

        return $evenements;
    }

    /**
     * @param list<array<string,mixed>> $lignes
     * @return list<array{horodatage:string,chemin:string,action:string,auteur:string,qui_complet:string}>
     */
    private function normaliserWindows(array $lignes): array
    {
        $evenements = [];
        foreach ($lignes as $ligne) {
            $utilisateur = trim((string) ($ligne['Utilisateur'] ?? ''));
            $domaineLigne = trim((string) ($ligne['Domaine'] ?? ''));
            if ($domaineLigne !== '' && $utilisateur !== '' && !str_contains($utilisateur, '\\')) {
                $utilisateur = $domaineLigne . '\\' . $utilisateur;
            }
            $auteur = 'compte inconnu';
            $complet = 'compte inconnu';
            if ($utilisateur !== '' && $utilisateur !== '-') {
                $morceaux = explode('\\', $utilisateur);
                $auteur = strtolower((string) end($morceaux));
                $domaine = count($morceaux) > 1 ? strtoupper((string) $morceaux[0]) : '';
                $complet = $domaine !== '' ? $auteur . ' (' . $domaine . ')' : $auteur;
            }
            $objet = (string) ($ligne['Objet'] ?? '');
            $relatif = $this->relatif($objet);
            if ($relatif === '') {
                continue;
            }
            $evenements[] = [
                'horodatage' => (string) ($ligne['Horodatage'] ?? Dates::iso(time())),
                'chemin' => $relatif,
                'action' => str_contains(strtoupper((string) ($ligne['Acces'] ?? '')), 'DELETE')
                    || (int) ($ligne['Evenement'] ?? 0) === 4660 ? 'Supprimé' : 'Modifié',
                'auteur' => $auteur,
                'qui_complet' => $complet,
            ];
        }

        return $evenements;
    }

    /** @return list<array{horodatage:string,chemin:string,action:string,auteur:string,qui_complet:string}> */
    private function evenementsWindows(int $depuis): array
    {
        $script = "\$lignes = Get-WinEvent -FilterHashtable @{LogName='Security';Id=4663,4660;StartTime=[DateTime]::FromUnixTimeSeconds($depuis)} -ErrorAction SilentlyContinue |"
            . " Select-Object @{n='Horodatage';e={\$_.TimeCreated.ToUniversalTime().ToString('o')}},@{n='Evenement';e={\$_.Id}},"
            . "@{n='Domaine';e={\$_.Properties[2].Value}},@{n='Utilisateur';e={\$_.Properties[1].Value}},@{n='Objet';e={\$_.Properties[6].Value}},@{n='Acces';e={\$_.Properties[9].Value}};"
            . ' if ($lignes) { $lignes | ConvertTo-Json -Compress }';
        $resultat = $this->executeur->executer(['powershell', '-NoProfile', '-NonInteractive', '-Command', $script]);
        if (!$resultat->ok() || trim($resultat->sortie) === '') {
            return [];
        }
        $decode = json_decode(trim($resultat->sortie), true);
        if (!is_array($decode)) {
            return [];
        }
        /** @var list<array<string,mixed>> $lignes */
        $lignes = array_is_list($decode) ? $decode : [$decode];

        return $this->normaliserWindows($lignes);
    }

    /** @return array{ok:bool,message:string,commandes:list<list<string>>} */
    public function configurer(): array
    {
        return $this->executeur->os() === 'Windows' ? $this->configurerWindows() : $this->configurerLinux();
    }

    /** @return array{ok:bool,message:string,commandes:list<list<string>>} */
    private function configurerLinux(): array
    {
        $commande = ['auditctl', '-w', $this->racine, '-p', 'wa', '-k', 'kged'];
        $resultat = $this->executeur->executer($commande);
        if (!$resultat->ok()) {
            return [
                'ok' => false,
                'message' => 'Configuration auditd refusée : ' . $resultat->message()
                    . '. Droits nécessaires : root (CAP_AUDIT_CONTROL). La règle doit être rendue persistante dans /etc/audit/rules.d/kged.rules puis augenrules --load.',
                'commandes' => [$commande],
            ];
        }

        return [
            'ok' => true,
            'message' => 'Règle auditd posée à chaud : ' . implode(' ', $commande)
                . '. Pour la conserver après redémarrage, écrivez-la dans /etc/audit/rules.d/kged.rules (root) puis augenrules --load.',
            'commandes' => [$commande],
        ];
    }

    /** @return array{ok:bool,message:string,commandes:list<list<string>>} */
    private function configurerWindows(): array
    {
        $auditpol = ['auditpol', '/set', '/subcategory:Système de fichiers', '/success:enable', '/failure:enable'];
        $script = "\$sid = New-Object System.Security.Principal.SecurityIdentifier('S-1-1-0');"
            . " \$acl = Get-Acl -LiteralPath '" . str_replace("'", "''", $this->racine) . "';"
            . " \$regle = New-Object System.Security.AccessControl.FileSystemAuditRule(\$sid,'CreateFiles,WriteData,Delete,DeleteSubdirectoriesAndFiles','Success,Failure');"
            . ' $acl.AddAuditRule($regle);'
            . " Set-Acl -LiteralPath '" . str_replace("'", "''", $this->racine) . "' -AclObject \$acl";
        $powershell = ['powershell', '-NoProfile', '-NonInteractive', '-Command', $script];
        $un = $this->executeur->executer($auditpol);
        if (!$un->ok()) {
            return [
                'ok' => false,
                'message' => 'Configuration de l’audit Windows refusée : ' . $un->message()
                    . '. Droits nécessaires : administrateur local et stratégie Audit File System.',
                'commandes' => [$auditpol, $powershell],
            ];
        }
        $deux = $this->executeur->executer($powershell);
        if (!$deux->ok()) {
            return [
                'ok' => false,
                'message' => 'Stratégie activée mais SACL refusée : ' . $deux->message()
                    . '. Droits nécessaires : administrateur local (Set-Acl sur la bibliothèque).',
                'commandes' => [$auditpol, $powershell],
            ];
        }

        return [
            'ok' => true,
            'message' => 'Audit Windows configuré : Audit File System (succès et échec) et SACL posée sur ' . $this->racine . '.',
            'commandes' => [$auditpol, $powershell],
        ];
    }

    private function auteurLigne(string $ligne): string
    {
        if (preg_match('/\bacct="([^"]*)"/', $ligne, $acct) === 1) {
            $compte = trim($acct[1]);
            if ($compte !== '' && $compte !== '(unknown)' && $compte !== 'unset' && $compte !== '?') {
                return $compte;
            }
        }
        if (preg_match('/\bauid=(-?\d+)/', $ligne, $auid) === 1) {
            $uid = (int) $auid[1];
            if ($uid >= 0 && $uid !== 4294967295) {
                $pw = function_exists('posix_getpwuid') ? posix_getpwuid($uid) : false;
                if (is_array($pw) && (string) $pw['name'] !== '') {
                    return (string) $pw['name'];
                }
            }
        }

        return '';
    }

    private function relatif(string $chemin): string
    {
        $chemin = str_replace('\\', '/', $chemin);
        $racine = rtrim(str_replace('\\', '/', $this->racine), '/');
        if (stripos($chemin, $racine) === 0) {
            $chemin = ltrim(substr($chemin, strlen($racine)), '/');
        } elseif ($this->executeur->os() === 'Windows') {
            // Événement d'un autre volume : on garde le chemin relatif au volume, jamais un chemin
            // absolu Windows (que le parcours refuserait).
            $chemin = ltrim((string) preg_replace('#^[A-Za-z]:[\\/]#', '', $chemin), '/');
        }
        try {
            return Parcours::sur($chemin);
        } catch (ErreurInstantane) {
            return '';
        }
    }

    private function actionDepuisNametype(string $type): string
    {
        return match (true) {
            str_contains($type, 'DELETE') => 'Supprimé',
            str_contains($type, 'CREATE') => 'Ajouté',
            str_contains($type, 'MOVED') => 'Renommé',
            default => 'Modifié',
        };
    }
}
