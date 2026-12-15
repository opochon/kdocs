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
    /** Message exigé quand l'audit système n'est pas armé : jamais « compte inconnu » à sa place. */
    public const AUDIT_INACTIF = 'audit du système non activé sur ce dossier';
    /** Clé auditd de la règle K-GED (la clé historique `kged` reste lue pour les instances déjà armées). */
    public const CLE = 'ged';
    public const CLE_HISTORIQUE = 'kged';

    private readonly string $racine;

    public function __construct(
        private readonly Config $config,
        private readonly Executeur $executeur,
    ) {
        $this->racine = $config->chemin('STORAGE_ROOT', 'storage/documents');
    }

    /** @return array{actif:bool,mecanisme:string,libelle:string,detail:string,droits:string,regle:string,configurable:bool,commandes:list<string>} */
    public function etat(): array
    {
        return $this->executeur->os() === 'Windows' ? $this->etatWindows() : $this->etatLinux();
    }

    /** @return array{actif:bool,mecanisme:string,libelle:string,detail:string,droits:string,regle:string,configurable:bool,commandes:list<string>} */
    private function etatLinux(): array
    {
        $regle = '-w ' . $this->racine . ' -p wa -k ' . self::CLE;
        $base = [
            'actif' => false,
            'mecanisme' => 'auditd',
            'libelle' => 'Audit du système non activé sur ce dossier',
            'detail' => 'Sans règle auditd, les changements directs ne peuvent pas être attribués : l’écran affiche « ' . self::AUDIT_INACTIF . ' ». Droits nécessaires : root (CAP_AUDIT_CONTROL) pour auditctl -w ; persistance dans /etc/audit/rules.d/kged.rules avec augenrules --load.',
            'droits' => 'root (CAP_AUDIT_CONTROL)',
            'regle' => $regle,
            'configurable' => true,
            'commandes' => $this->commandesLinux($regle),
        ];
        if (!$this->executeur->disponible('auditctl')) {
            $base['detail'] .= ' auditctl est absent de ce serveur : installez auditd (paquet audit), puis lancez la commande indiquée.';

            return $base;
        }
        $etat = $this->executeur->executer(['auditctl', '-s']);
        if (!$etat->ok() || preg_match('/enabled\s+([12])/i', $etat->sortie, $trouve) !== 1) {
            return $base;
        }
        $regles = $this->executeur->executer(['auditctl', '-l']);
        $liste = $regles->ok() ? $regles->sortie : '';
        $terminales = $this->reglesTerminales($liste);
        if ($terminales !== []) {
            // auditctl -s peut afficher « enabled 1 » alors qu'une règle terminale supprime tout
            // l'audit des appels système (livrée ainsi par certains hôtes, sous les deux écritures
            // `task,never` et `never,task`). On le dit avec le jeton RÉELLEMENT présent, sans mentir.
            $jeton = $terminales[0];
            $base['libelle'] = 'Audit du système non activé sur ce dossier — règle « -a ' . $jeton . ' »';
            $base['detail'] = self::AUDIT_INACTIF . ' : auditd est démarré mais la règle « -a ' . $jeton
                . ' » supprime l’audit des appels système ; aucun événement de fichier ne sera produit. Retirez-la avec « sudo auditctl -d '
                . $jeton . ' » avant de poser la surveillance.';
            $base['commandes'] = $this->commandesLinux($regle, $terminales);

            return $base;
        }
        if (!$regles->ok() || !str_contains(str_replace('\\', '/', $liste), str_replace('\\', '/', $this->racine))) {
            $base['libelle'] = 'Audit du système non activé sur ce dossier — aucune règle sur la bibliothèque';
            $base['detail'] = 'auditd est actif mais aucune règle -w ne surveille ' . $this->racine . '. Les changements directs s’affichent « ' . self::AUDIT_INACTIF . ' » au lieu d’un compte inventé.';

            return $base;
        }

        return [
            'actif' => true,
            'mecanisme' => 'auditd',
            'libelle' => 'Audit « qui » actif (auditd)',
            'detail' => 'auditd journalise les écritures et changements d’attributs de la bibliothèque ; le rapport fusionne ses événements avec le journal applicatif.',
            'droits' => 'root (CAP_AUDIT_CONTROL) pour modifier la règle',
            'regle' => $regle,
            'configurable' => false,
            'commandes' => [],
        ];
    }

    /** @return array{actif:bool,mecanisme:string,libelle:string,detail:string,droits:string,regle:string,configurable:bool,commandes:list<string>} */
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
                'commandes' => [],
            ]
            : [
                'actif' => false,
                'mecanisme' => 'audit-objet',
                'libelle' => 'Audit du système non activé sur ce dossier',
                'detail' => 'Les événements 4663/4660 exigent la stratégie Audit File System ET une SACL sur le dossier. Sans elles, l’écran affiche « ' . self::AUDIT_INACTIF . ' » au lieu d’un compte inventé.',
                'droits' => 'Administrateur local + stratégie Audit File System',
                'regle' => 'SACL sur ' . $this->racine . ' + Audit File System (succès et échec)',
                'configurable' => true,
                'commandes' => [
                    'auditpol /set /subcategory:Système de fichiers /success:enable /failure:enable',
                    $this->scriptWindows(),
                ],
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
        $sortie = $this->executerAusearch($depuis);
        if ($sortie === '') {
            return [];
        }

        /** @var array<string, array{auteur:string,horodatage:int,chemins:list<array{nom:string,type:string}>}> $groupes */
        $groupes = [];
        foreach (preg_split('/\R/', $sortie) ?: [] as $ligne) {
            if (preg_match('/msg=audit\((.*):(\d+)\)/', $ligne, $audit) !== 1) {
                continue;
            }
            $cle = $audit[1] . ':' . $audit[2];
            $groupes[$cle] ??= [
                'auteur' => '',
                'horodatage' => $this->horodatageAudit($audit[1], $depuis),
                'chemins' => [],
            ];
            if (str_contains($ligne, 'type=SYSCALL')) {
                $groupes[$cle]['auteur'] = $this->auteurLigne($ligne);
            }
            // `ausearch -i` imprime `name=/chemin` SANS guillemets ; certains champs restent cités.
            if (str_contains($ligne, 'type=PATH')
                && preg_match('/\bname=(?:"([^"]+)"|(\S+))/', $ligne, $nom) === 1) {
                $chemin = $nom[1] !== '' ? $nom[1] : $nom[2];
                $type = preg_match('/\bnametype=([A-Z_]+)/', $ligne, $trouve) === 1 ? $trouve[1] : 'NORMAL';
                if (!str_contains($type, 'PARENT')) {
                    $groupes[$cle]['chemins'][] = ['nom' => $chemin, 'type' => $type];
                }
            }
        }

        $evenements = [];
        foreach ($groupes as $groupe) {
            foreach ($groupe['chemins'] as $chemin) {
                $relatif = $this->relatif($chemin['nom']);
                if ($relatif === '') {
                    continue;
                }
                $auteur = $groupe['auteur'] !== '' ? $groupe['auteur'] : 'compte inconnu';
                $evenements[] = [
                    'horodatage' => Dates::iso($groupe['horodatage']),
                    'chemin' => $relatif,
                    'action' => $this->actionDepuisNametype($chemin['type']),
                    'auteur' => $auteur,
                    'qui_complet' => $auteur,
                ];
            }
        }

        return $evenements;
    }

    /** Interroge la clé demandée, puis la clé historique pour les instances déjà armées. */
    private function executerAusearch(int $depuis): string
    {
        foreach ([self::CLE, self::CLE_HISTORIQUE] as $cle) {
            // `-ts` attend DEUX arguments (date puis heure) ; une seule chaîne « date heure » est
            // refusée par ausearch (« Hour, Minute, and Second are required »).
            // `--input-logs` est indispensable ici : ausearch(8) refuse de lire les journaux quand
            // son entrée standard est un tube (tout appel capturé par proc_open) et répond alors
            // « <no matches> » sans erreur. Constaté sur M4 pendant la preuve.
            $resultat = $this->executeur->executer([
                'ausearch', '-k', $cle, '-i', '--input-logs', '-ts', date('m/d/y', $depuis), date('H:i:s', $depuis),
            ]);
            if ($resultat->ok() && trim($resultat->sortie) !== '') {
                return $resultat->sortie;
            }
        }

        return '';
    }

    /** Horodatage d'un événement ausearch : epoch ou date interprétée par `-i` (locale). */
    private function horodatageAudit(string $valeur, int $defaut): int
    {
        $valeur = trim($valeur);
        if (preg_match('/^\d{9,}$/', $valeur) === 1) {
            return (int) $valeur;
        }
        if (preg_match('/^(\d{1,2})([.\/])\s*(\d{1,2})\2\s*(\d{2,4})\s+(\d{1,2}):(\d{2}):(\d{2})/', $valeur, $trouve) === 1) {
            $jour = (int) $trouve[1];
            $mois = (int) $trouve[3];
            if ($trouve[2] === '/') {
                [$jour, $mois] = [$mois, $jour];   // mm/dd/yy (locale en_US)
            }
            $annee = (int) $trouve[4];
            if ($annee < 100) {
                $annee += 2000;
            }
            $temps = mktime((int) $trouve[5], (int) $trouve[6], (int) $trouve[7], $mois, $jour, $annee);
            if ($temps !== false) {
                return $temps;
            }
        }
        $temps = strtotime($valeur);

        return $temps === false ? $defaut : $temps;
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
        // On demande le XML RÉEL des événements (ToXml), pas une projection de propriétés : le
        // HandleId et l'AccessMask sont ainsi lus tels que Windows les écrit, et une fixture XML
        // suffit à éprouver le même analyseur hors Windows.
        $script = "\$events = Get-WinEvent -FilterHashtable @{LogName='Security';Id=4663,4660;StartTime=[DateTime]::FromUnixTimeSeconds($depuis)} -ErrorAction SilentlyContinue;"
            . " if (\$events) { '<Events>' + ((\$events | ForEach-Object { \$_.ToXml() }) -join '') + '</Events>' }";
        $resultat = $this->executeur->executer(['powershell', '-NoProfile', '-NonInteractive', '-Command', $script]);
        if (!$resultat->ok() || trim($resultat->sortie) === '') {
            return [];
        }
        $sortie = trim($resultat->sortie);
        if (str_starts_with($sortie, '<')) {
            return $this->evenementsWindowsXml($sortie);
        }

        // Repli pour un double de test qui rendrait encore du JSON : même normalisation qu'avant.
        $decode = json_decode($sortie, true);
        if (!is_array($decode)) {
            return [];
        }
        /** @var list<array<string,mixed>> $lignes */
        $lignes = array_is_list($decode) ? $decode : [$decode];

        return $this->normaliserWindows($lignes);
    }

    /**
     * Analyse une enveloppe `<Events>` de vrais événements 4663/4660. Le 4660 ne porte pas
     * `ObjectName` : le fichier supprimé est retrouvé par le couple `ProcessId` + `HandleId` du 4663
     * correspondant, conformément à la documentation Microsoft.
     *
     * @return list<array{horodatage:string,chemin:string,action:string,auteur:string,qui_complet:string}>
     */
    private function evenementsWindowsXml(string $xml): array
    {
        $racine = @simplexml_load_string($xml);
        if ($racine === false) {
            return [];
        }
        $ns = 'http://schemas.microsoft.com/win/2004/08/events/event';
        /** @var list<\SimpleXMLElement> $noeuds */
        $noeuds = $racine->xpath('//*[local-name()="Event"]') ?: [];
        $candidats = [];
        $supprimes = [];
        foreach ($noeuds as $noeud) {
            $systeme = $noeud->children($ns)->System;
            $identifiant = (int) $systeme->children($ns)->EventID;
            $donnees = [];
            foreach ($noeud->children($ns)->EventData->children($ns)->Data as $donnee) {
                $attributs = $donnee->attributes();
                $donnees[(string) ($attributs['Name'] ?? '')] = trim((string) $donnee);
            }
            $processus = strtolower(trim((string) ($donnees['ProcessId'] ?? '')));
            $handle = strtolower(trim((string) ($donnees['HandleId'] ?? '')));
            $cleHandle = $processus . '|' . $handle;
            if ($identifiant === 4660) {
                if ($handle !== '' && $handle !== '0x0') {
                    $supprimes[$cleHandle] = true;
                }
                continue;
            }
            if ($identifiant !== 4663) {
                continue;
            }
            $masque = $this->masqueWindows((string) ($donnees['AccessMask'] ?? ''));
            $acces = (string) ($donnees['AccessList'] ?? '');
            $suppression = ($masque & 0x10000) !== 0 || str_contains($acces, '%%1537');
            $ecriture = ($masque & 0x6) !== 0 || str_contains($acces, '%%4417') || str_contains($acces, '%%4418');
            if (!$suppression && !$ecriture) {
                continue;   // une lecture n'est pas un geste de modification
            }
            $objet = (string) ($donnees['ObjectName'] ?? '');
            $relatif = $this->relatif($objet);
            if ($relatif === '') {
                continue;
            }
            [$auteur, $complet] = $this->identiteWindows(
                (string) ($donnees['SubjectUserName'] ?? ''),
                (string) ($donnees['SubjectDomainName'] ?? ''),
            );
            $candidats[] = [
                'cle' => $cleHandle,
                'horodatage' => Dates::iso($this->tempsWindows($this->systemTime($systeme, $ns))),
                'chemin' => $relatif,
                'action' => $suppression ? 'Supprimé' : 'Modifié',
                'auteur' => $auteur,
                'qui_complet' => $complet,
            ];
        }

        $evenements = [];
        $vus = [];
        foreach ($candidats as $candidat) {
            $action = isset($supprimes[$candidat['cle']]) ? 'Supprimé' : $candidat['action'];
            $minute = substr($candidat['horodatage'], 0, 16);
            $dedup = $candidat['chemin'] . '|' . $action . '|' . $minute;
            if (isset($vus[$dedup])) {
                continue;
            }
            $vus[$dedup] = true;
            $evenements[] = [
                'horodatage' => $candidat['horodatage'],
                'chemin' => $candidat['chemin'],
                'action' => $action,
                'auteur' => $candidat['auteur'],
                'qui_complet' => $candidat['qui_complet'],
            ];
        }
        usort($evenements, static fn (array $a, array $b): int => strcmp($b['horodatage'], $a['horodatage']));

        return $evenements;
    }

    /** @return array{0:string,1:string} compte court, compte complet « court (DOMAINE) ». */
    private function identiteWindows(string $utilisateur, string $domaine): array
    {
        $utilisateur = trim($utilisateur);
        $domaine = trim($domaine);
        if ($utilisateur === '' || $utilisateur === '-' || $utilisateur === '(unknown)') {
            return ['compte inconnu', 'compte inconnu'];
        }
        if ($domaine !== '' && !str_contains($utilisateur, '\\')) {
            $utilisateur = $domaine . '\\' . $utilisateur;
        }
        $morceaux = explode('\\', $utilisateur);
        $auteur = strtolower((string) end($morceaux));
        $domaineTrouve = count($morceaux) > 1 ? strtoupper((string) $morceaux[0]) : '';

        return [$auteur, $domaineTrouve !== '' ? $auteur . ' (' . $domaineTrouve . ')' : $auteur];
    }

    private function systemTime(\SimpleXMLElement $systeme, string $ns): string
    {
        $attributs = $systeme->children($ns)->TimeCreated->attributes();

        return (string) ($attributs['SystemTime'] ?? '');
    }

    private function masqueWindows(string $masque): int
    {
        $masque = trim($masque);
        $masque = preg_replace('/^0x/i', '', $masque) ?? $masque;

        return (int) hexdec($masque);
    }

    private function tempsWindows(string $valeur): int
    {
        $valeur = preg_replace('/(\.\d{6})\d+/', '$1', trim($valeur)) ?? trim($valeur);
        $temps = strtotime($valeur);

        return $temps === false ? time() : $temps;
    }

    /** @return array{ok:bool,message:string,commandes:list<list<string>>} */
    public function configurer(): array
    {
        return $this->executeur->os() === 'Windows' ? $this->configurerWindows() : $this->configurerLinux();
    }

    /** @return array{ok:bool,message:string,commandes:list<list<string>>} */
    private function configurerLinux(): array
    {
        $regle = '-w ' . $this->racine . ' -p wa -k ' . self::CLE;
        $commande = ['auditctl', '-w', $this->racine, '-p', 'wa', '-k', self::CLE];
        if (!$this->executeur->disponible('auditctl')) {
            return [
                'ok' => false,
                'message' => 'Audit système non configurable ici : auditctl est absent de ce serveur. Installez auditd (paquet audit), puis lancez en root : '
                    . $this->commandeLisible($regle) . ' ; rendez la règle persistante avec '
                    . $this->persistanceLisible($regle) . '.',
                'commandes' => [$commande],
            ];
        }
        $regles = $this->executeur->executer(['auditctl', '-l']);
        $terminales = $regles->ok() ? $this->reglesTerminales($regles->sortie) : [];
        if ($terminales !== []) {
            $jeton = $terminales[0];
            $suppressions = [];
            foreach ($terminales as $terminal) {
                $suppressions[] = ['auditctl', '-d', $terminal];
            }
            $commandes = array_merge($suppressions, [$commande]);

            return [
                'ok' => false,
                'message' => 'Audit système non activé : la règle « -a ' . $jeton . ' » de ce poste supprime l’audit des appels système. '
                    . 'Lancez d’abord en root : sudo auditctl -d ' . $jeton . ' (ou cliquez sur « Vérifier l’audit » après l’avoir fait), puis relancez la configuration.',
                'commandes' => $commandes,
            ];
        }
        $resultat = $this->executeur->executer($commande);
        if (!$resultat->ok()) {
            return [
                'ok' => false,
                'message' => 'Configuration auditd refusée : ' . $resultat->message()
                    . '. Droits nécessaires : root (CAP_AUDIT_CONTROL). Commande exacte à lancer en root : '
                    . $this->commandeLisible($regle) . ' ; pour la conserver après redémarrage : '
                    . $this->persistanceLisible($regle) . '.',
                'commandes' => [$commande],
            ];
        }
        $verification = $this->executeur->executer(['auditctl', '-l']);
        if (!$verification->ok() || !str_contains(str_replace('\\', '/', $verification->sortie), str_replace('\\', '/', $this->racine))) {
            return [
                'ok' => false,
                'message' => 'La règle auditd a été acceptée mais elle n’apparaît pas dans auditctl -l : la surveillance du dossier n’est pas active. Vérifiez avec « sudo auditctl -l » puis relancez « Vérifier l’audit ».',
                'commandes' => [$commande],
            ];
        }

        return [
            'ok' => true,
            'message' => 'Règle auditd posée à chaud et vérifiée dans auditctl -l : ' . $this->commandeLisible($regle)
                . '. Pour la conserver après redémarrage : ' . $this->persistanceLisible($regle) . '.',
            'commandes' => [$commande],
        ];
    }

    /** @return array{ok:bool,message:string,commandes:list<list<string>>} */
    private function configurerWindows(): array
    {
        $auditpol = ['auditpol', '/set', '/subcategory:Système de fichiers', '/success:enable', '/failure:enable'];
        $script = $this->scriptWindows();
        $powershell = ['powershell', '-NoProfile', '-NonInteractive', '-Command', $script];
        $un = $this->executeur->executer($auditpol);
        if (!$un->ok()) {
            return [
                'ok' => false,
                'message' => 'Configuration de l’audit Windows refusée : ' . $un->message()
                    . '. Droits nécessaires : administrateur local et stratégie Audit File System. Commande exacte à lancer en administrateur : '
                    . implode(' ', $auditpol) . ' ; puis ' . implode(' ', $powershell) . '.',
                'commandes' => [$auditpol, $powershell],
            ];
        }
        $deux = $this->executeur->executer($powershell);
        if (!$deux->ok()) {
            return [
                'ok' => false,
                'message' => 'Stratégie activée mais SACL refusée : ' . $deux->message()
                    . '. Droits nécessaires : administrateur local (Set-Acl sur la bibliothèque). Commande exacte : '
                    . implode(' ', $powershell) . '.',
                'commandes' => [$auditpol, $powershell],
            ];
        }

        return [
            'ok' => true,
            'message' => 'Audit Windows configuré et vérifié : Audit File System (succès et échec) et SACL posée sur ' . $this->racine . '.',
            'commandes' => [$auditpol, $powershell],
        ];
    }

    /**
     * Jetons exacts des règles terminales qui suppriment l'audit des appels système.
     *
     * @return list<string>
     */
    private function reglesTerminales(string $regles): array
    {
        $jetons = [];
        foreach (preg_split('/\R/', $regles) ?: [] as $ligne) {
            if (preg_match('/^-a\s+(task,never|never,task)\b/i', trim($ligne), $trouve) === 1) {
                $jetons[] = strtolower($trouve[1]);
            }
        }

        return array_values(array_unique($jetons));
    }

    /**
     * @param list<string> $terminales
     * @return list<string>
     */
    private function commandesLinux(string $regle, array $terminales = []): array
    {
        $commandes = [];
        foreach ($terminales as $terminal) {
            $commandes[] = 'sudo auditctl -d ' . $terminal;
        }
        $commandes[] = $this->commandeLisible($regle);
        $commandes[] = $this->persistanceLisible($regle);

        return $commandes;
    }

    private function commandeLisible(string $regle): string
    {
        return 'sudo auditctl ' . $regle;
    }

    private function persistanceLisible(string $regle): string
    {
        return "printf '%s\\n' '" . str_replace("'", "'\\''", $regle)
            . "' | sudo tee /etc/audit/rules.d/kged.rules >/dev/null puis sudo augenrules --load";
    }

    private function scriptWindows(): string
    {
        return "\$sid = New-Object System.Security.Principal.SecurityIdentifier('S-1-1-0');"
            . " \$acl = Get-Acl -LiteralPath '" . str_replace("'", "''", $this->racine) . "';"
            . " \$regle = New-Object System.Security.AccessControl.FileSystemAuditRule(\$sid,'CreateFiles,WriteData,Delete,DeleteSubdirectoriesAndFiles','Success,Failure');"
            . ' $acl.AddAuditRule($regle);'
            . " Set-Acl -LiteralPath '" . str_replace("'", "''", $this->racine) . "' -AclObject \$acl";
    }

    /**
     * Compte réel d'un événement auditd. `ausearch -i` peut rendre `auid=root` alors que le geste a
     * été fait par `uid=ged-essai` (su depuis root) ; à l'inverse sudo fait `uid=root auid=user`.
     * On choisit donc le compte NON root parmi uid et auid, puis acct, puis le premier lisible.
     */
    private function auteurLigne(string $ligne): string
    {
        $acct = $this->compte($this->champ($ligne, 'acct'));
        $uid = $this->compte($this->champ($ligne, 'uid'));
        $auid = $this->compte($this->champ($ligne, 'auid'));
        if ($acct !== '') {
            return $acct;   // compte de connexion explicite : le plus probant
        }
        foreach ([$uid, $auid] as $candidat) {
            if ($candidat !== '' && strtolower($candidat) !== 'root') {
                return $candidat;
            }
        }

        return $uid !== '' ? $uid : $auid;
    }

    /** Valeur d'un champ `clé=valeur` ou `clé="valeur"` du format ausearch. */
    private function champ(string $ligne, string $nom): string
    {
        if (preg_match('/\b' . preg_quote($nom, '/') . '=(?:"([^"]*)"|(\S+))/', $ligne, $trouve) !== 1) {
            return '';
        }
        $valeur = $trouve[1] !== '' ? $trouve[1] : ($trouve[2] ?? '');

        return trim($valeur, "\"'");
    }

    /** Un identifiant de compte lisible, ou '' pour `unset` / `(unknown)` / 4294967295. */
    private function compte(string $valeur): string
    {
        $valeur = trim($valeur, "\"' ");
        if ($valeur === '' || in_array(strtolower($valeur), ['(unknown)', 'unknown', 'unset', '?', 'none', '4294967295', '-1'], true)) {
            return '';
        }
        if (preg_match('/^-?\d+$/', $valeur) === 1) {
            $uid = (int) $valeur;
            if ($uid < 0 || $uid === 4294967295) {
                return '';
            }
            $compte = function_exists('posix_getpwuid') ? posix_getpwuid($uid) : false;

            return is_array($compte) && (string) $compte['name'] !== '' ? (string) $compte['name'] : (string) $uid;
        }

        return $valeur;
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
