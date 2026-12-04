<?php

declare(strict_types=1);

namespace Ged\Instantanes;

/**
 * Clichés VSS du volume sous Windows, par WMI `Win32_ShadowCopy` (la voie documentée par Microsoft).
 * Le DeviceObject du cliché est le point de parcours ; il reste en lecture seule.
 */
final class InstantaneVss implements AdaptateurInstantane
{
    public function __construct(
        private readonly Executeur $executeur,
        private readonly string $volume = 'C:',
    ) {
    }

    public function type(): string
    {
        return 'vss';
    }

    public function libelle(): string
    {
        return 'Clichés du volume (VSS / Win32_ShadowCopy)';
    }

    /** @return array<string, mixed> */
    public function creer(string $id, string $racine, string $depot): array
    {
        unset($racine, $depot);
        $volume = rtrim($this->volume, '\\/') . '\\';
        $script = '$r = Invoke-CimMethod -ClassName Win32_ShadowCopy -MethodName Create -Arguments @{Volume='
            . self::ps($volume) . "; Context='ClientAccessible'};"
            . " if (\$r.ReturnValue -ne 0) { [pscustomobject]@{ReturnValue=\$r.ReturnValue; ShadowID=\$r.ShadowID} | ConvertTo-Json -Compress }"
            . ' else { $s = Get-CimInstance -ClassName Win32_ShadowCopy -Filter "ID=\'$($r.ShadowID)\'";'
            . ' [pscustomobject]@{ReturnValue=$r.ReturnValue; ShadowID=$r.ShadowID; DeviceObject=$s.DeviceObject} | ConvertTo-Json -Compress }';
        $commande = ['powershell', '-NoProfile', '-NonInteractive', '-Command', $script];
        $resultat = $this->executeur->executer($commande);
        if (!$resultat->ok()) {
            throw new ErreurInstantane('création du cliché VSS impossible : ' . $resultat->message());
        }
        $debut = strpos($resultat->sortie, '{');
        $fin = strrpos($resultat->sortie, '}');
        $decode = $debut !== false && $fin !== false && $fin > $debut
            ? json_decode(substr($resultat->sortie, $debut, $fin - $debut + 1), true)
            : null;
        if (!is_array($decode)) {
            throw new ErreurInstantane('création du cliché VSS : réponse illisible');
        }
        $code = (int) ($decode['ReturnValue'] ?? -1);
        if ($code !== 0) {
            throw new ErreurInstantane('création du cliché VSS impossible (ReturnValue ' . $code . ')');
        }
        $reference = (string) ($decode['DeviceObject'] ?? $decode['ShadowID'] ?? '');
        if ($reference === '') {
            throw new ErreurInstantane('création du cliché VSS : DeviceObject absent');
        }

        return [
            'id' => $id,
            'type' => 'vss',
            'libelle' => $this->libelle(),
            'reference' => $reference,
            'dossier' => $id,
            'point' => $reference,
            'fichiers' => 0,
            'octets' => 0,
            'copies' => 0,
            'detail' => 'Cliché client-accessible du volume ' . $volume,
        ];
    }

    /** @param array<string, mixed> $entree @return list<array{chemin:string,taille:int,mtime:int,empreinte:string}> */
    public function parcourir(array $entree): array
    {
        $point = (string) ($entree['point'] ?? '');
        if ($point === '' || !is_dir($point)) {
            throw new ErreurInstantane('cliché VSS non lisible : ' . $point . ' (droits administrateur ou cliché supprimé)');
        }

        return Parcours::fichiers($point, true);
    }

    /** @param array<string, mixed> $entree */
    public function chemin(array $entree, string $chemin): ?string
    {
        $chemin = Parcours::sur($chemin);
        $absolu = rtrim((string) ($entree['point'] ?? ''), '\\/') . '\\' . str_replace('/', '\\', $chemin);

        return is_file($absolu) ? $absolu : null;
    }

    /** @param array<string, mixed> $entree */
    public function contenu(array $entree, string $chemin): ?string
    {
        $absolu = $this->chemin($entree, $chemin);

        return $absolu !== null ? (string) file_get_contents($absolu) : null;
    }

    private static function ps(string $valeur): string
    {
        return "'" . str_replace("'", "''", $valeur) . "'";
    }
}
