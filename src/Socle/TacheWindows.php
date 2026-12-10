<?php

declare(strict_types=1);

namespace Ged\Socle;

/**
 * TÂCHE PLANIFIÉE WINDOWS : ce que `schtasks` exige vraiment, et rien de plus.
 *
 * Le défaut du 10.12.2026 : la commande était passée à `schtasks /tr` par `escapeshellarg()`. Sous
 * Windows, PHP y REMPLACE les guillemets internes par des espaces (php.net/function.escapeshellarg),
 * si bien que la tâche enregistrée ne portait plus `set "GED_ENV=…"` mais `set  GED_ENV=…  &&` :
 * GED_ENV recevait le chemin suivi d'espaces, la veille sortait en code 1 et le fonds n'était plus
 * relevé. Aucune forme de guillemet n'est sûre dans `/tr`, qui reçoit UN argument.
 *
 * La forme retenue est la définition XML de la tâche (`schtasks /create /xml`), qui sépare
 * `<Command>` et `<Arguments>` : chaque argument arrive tel quel au programme, sans shell. Le
 * fichier doit être en Unicode UTF-16 (doc Microsoft `schtasks create`, option `/xml`), donc
 * UTF-16LE avec BOM — testé sur le poste : un XML déclaré UTF-8 est refusé (« code XML de la tâche
 * est mal formé »).
 *
 * `dernierResultat()` lit le code de sortie conservé par le planificateur : sans lui, une tâche
 * posée qui échoue à chaque passage restait invisible (`veille --etat` ne montrait que la pose).
 * Windows n'expose ce code qu'en objets (PowerShell `Get-ScheduledTaskInfo`) : la sortie texte de
 * `schtasks /query /v` est traduite, donc illisible par un programme.
 */
final class TacheWindows
{
    /**
     * Sépare une ligne de commande en exécutable et arguments. La ligne est construite par le
     * produit (voir `DepotFileserver\Planification::commandeOutil`) : l'exécutable est le premier
     * jeton, entre guillemets s'il contient des espaces.
     *
     * @return array{0:string, 1:string} exécutable, arguments
     */
    public static function decouper(string $commande): array
    {
        $commande = trim($commande);
        if (str_starts_with($commande, '"')) {
            $fin = strpos($commande, '"', 1);
            if ($fin !== false) {
                return [substr($commande, 1, $fin - 1), trim(substr($commande, $fin + 1))];
            }
        }
        $espace = strpos($commande, ' ');
        if ($espace === false) {
            return [$commande, ''];
        }

        return [substr($commande, 0, $espace), trim(substr($commande, $espace + 1))];
    }

    /**
     * Définition XML d'une tâche qui répète la même commande toutes les N minutes, courant sous le
     * compte de l'utilisateur connecté (équivalent de `/it` : pas de mot de passe stocké), sans
     * exiger de droits élevés (équivalent de `/rl limited`).
     *
     * @param \DateTimeImmutable|null $debut premier déclenchement (par défaut : maintenant)
     */
    public static function xml(
        string $commande,
        int $intervalleMinutes,
        string $description,
        ?\DateTimeImmutable $debut = null,
    ): string {
        [$executable, $arguments] = self::decouper($commande);
        $pas = max(1, $intervalleMinutes);
        $debut ??= new \DateTimeImmutable();
        $echapper = static fn (string $valeur): string
            => htmlspecialchars($valeur, ENT_QUOTES | ENT_XML1, 'UTF-8');
        $argumentsXml = $arguments === '' ? '' : "      <Arguments>{$echapper($arguments)}</Arguments>\n";

        return <<<XML
<?xml version="1.0" encoding="UTF-16"?>
<Task version="1.2" xmlns="http://schemas.microsoft.com/windows/2004/02/mit/task">
  <RegistrationInfo>
    <Description>{$echapper($description)}</Description>
  </RegistrationInfo>
  <Triggers>
    <TimeTrigger>
      <StartBoundary>{$debut->format('Y-m-d\TH:i:s')}</StartBoundary>
      <Enabled>true</Enabled>
      <Repetition>
        <Interval>PT{$pas}M</Interval>
        <StopAtDurationEnd>false</StopAtDurationEnd>
      </Repetition>
    </TimeTrigger>
  </Triggers>
  <Principals>
    <Principal id="Author">
      <LogonType>InteractiveToken</LogonType>
      <RunLevel>LeastPrivilege</RunLevel>
    </Principal>
  </Principals>
  <Settings>
    <MultipleInstancesPolicy>IgnoreNew</MultipleInstancesPolicy>
    <DisallowStartIfOnBatteries>false</DisallowStartIfOnBatteries>
    <StopIfGoingOnBatteries>false</StopIfGoingOnBatteries>
    <StartWhenAvailable>true</StartWhenAvailable>
    <ExecutionTimeLimit>PT1H</ExecutionTimeLimit>
    <Enabled>true</Enabled>
  </Settings>
  <Actions Context="Author">
    <Exec>
      <Command>{$echapper($executable)}</Command>
{$argumentsXml}    </Exec>
  </Actions>
</Task>

XML;
    }

    /**
     * Écrit la définition XML dans un fichier temporaire UTF-16LE avec BOM, seul format accepté par
     * `schtasks /create /xml`, et rend son chemin. L'appelant le supprime après enregistrement.
     */
    public static function fichier(string $xml): string
    {
        $chemin = rtrim(str_replace('\\', '/', sys_get_temp_dir()), '/') . '/kged-tache-'
            . bin2hex(random_bytes(6)) . '.xml';
        $unicode = mb_convert_encoding($xml, 'UTF-16LE', 'UTF-8');
        if (file_put_contents($chemin, "\xFF\xFE" . $unicode) === false) {
            throw new \RuntimeException('tâche planifiée : définition XML non écrite dans '
                . dirname($chemin));
        }

        return $chemin;
    }

    /**
     * Dernier résultat conservé par le planificateur pour la tâche nommée (`\Dossier\Nom`).
     *
     * `presente` distingue « la tâche n'existe pas » de « la tâche s'est mal terminée » : une tâche
     * déclarée posée et absente du planificateur est un échec, pas un silence.
     *
     * @return array{presente:bool, code:?int, le:?string, cause:?string}
     */
    public static function dernierResultat(string $nom): array
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            return ['presente' => false, 'code' => null, 'le' => null,
                'cause' => 'résultat d’exécution non lisible sous ' . PHP_OS_FAMILY
                    . ' : le planificateur n’expose pas le code de sortie'];
        }
        $barre = strrpos($nom, '\\');
        $tache = $barre === false ? $nom : substr($nom, $barre + 1);
        $dossier = $barre === false ? '\\' : substr($nom, 0, $barre + 1);
        // PowerShell nomme ce qu'il trouve et sort en 43 quand la tâche n'existe pas : la cause reste
        // courte et stable, sans le pavé localisé de l'exception CIM.
        $script = '$i = Get-ScheduledTaskInfo -TaskName ' . self::citerPowerShell($tache)
            . ' -TaskPath ' . self::citerPowerShell($dossier) . ' -ErrorAction SilentlyContinue;'
            . ' if ($null -eq $i) { exit 43 };'
            . ' Write-Output ($i.LastTaskResult.ToString() + "|" + $i.LastRunTime.ToString("o"))';
        [$code, $sortie, $erreur] = self::executer(['powershell', '-NoProfile', '-NonInteractive', '-Command', $script]);
        if ($code === 43) {
            return ['presente' => false, 'code' => null, 'le' => null,
                'cause' => 'tâche « ' . $nom . ' » absente du planificateur'];
        }
        $texte = trim($sortie);
        if ($code !== 0 || $texte === '') {
            $detail = trim($erreur) !== '' ? trim($erreur) : ($texte !== '' ? $texte : 'sortie vide');
            $detail = preg_split('/\R/', $detail)[0] ?? $detail;

            return ['presente' => false, 'code' => null, 'le' => null,
                'cause' => 'tâche « ' . $nom . ' » illisible par le planificateur : '
                    . mb_substr($detail, 0, 160)];
        }
        $morceaux = explode('|', $texte, 2);
        if (count($morceaux) !== 2 || preg_match('/^-?\d+$/', trim($morceaux[0])) !== 1) {
            return ['presente' => true, 'code' => null, 'le' => null,
                'cause' => 'réponse du planificateur illisible pour « ' . $nom . ' » : ' . $texte];
        }
        $le = trim($morceaux[1]);

        return ['presente' => true, 'code' => (int) trim($morceaux[0]), 'le' => $le === '' ? null : $le, 'cause' => null];
    }

    /** Chaîne littérale PowerShell : apostrophes doublées. */
    private static function citerPowerShell(string $valeur): string
    {
        return "'" . str_replace("'", "''", $valeur) . "'";
    }

    /**
     * @param list<string> $commande argv, sans shell
     * @return array{0:int, 1:string, 2:string} code de sortie, sortie standard, sortie d'erreur
     */
    private static function executer(array $commande): array
    {
        $descripteurs = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $options = PHP_OS_FAMILY === 'Windows' ? ['bypass_shell' => true] : [];
        $processus = @proc_open($commande, $descripteurs, $tuyaux, null, null, $options);
        if (!is_resource($processus)) {
            return [127, '', 'processus impossible à démarrer : ' . $commande[0]];
        }
        fclose($tuyaux[0]);
        $sortie = (string) stream_get_contents($tuyaux[1]);
        $erreur = (string) stream_get_contents($tuyaux[2]);
        fclose($tuyaux[1]);
        fclose($tuyaux[2]);

        return [proc_close($processus), $sortie, $erreur];
    }
}
