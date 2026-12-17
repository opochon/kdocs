<?php

declare(strict_types=1);

namespace Ged\MiseAJour;

/**
 * Inventaire envoyé au portail à chaque vérification : identité technique de l'instance, version
 * installée, version précédente et dernier résultat de mise à jour (ok / échec / annulée + étape).
 *
 * Aucune donnée documentaire : ni nom de document, ni utilisateur, ni chemin. Le tout est déduit
 * des fichiers du canal de mise à jour (`derniere.json`, journal, opération), jamais de la base.
 */
final class Inventaire
{
    public const RESULTAT_OK = 'ok';
    public const RESULTAT_ECHEC = 'echec';
    public const RESULTAT_ANNULEE = 'annulee';

    public function __construct(private readonly Reglages $reglages)
    {
    }

    /** @return array<string, string> paramètres de requête (valeurs vides omises à l'envoi) */
    public function construire(): array
    {
        $derniere = $this->lireJson($this->reglages->cheminDerniere());
        $precedente = is_string($derniere['version_precedente'] ?? null) ? $derniere['version_precedente'] : '';
        $issue = $this->dernierResultat($derniere);

        return [
            'libelle' => $this->reglages->libelleClient(),
            'hote' => self::nettoyer((string) gethostname()),
            'precedente' => self::nettoyer($precedente),
            'resultat' => $issue['resultat'],
            'etape' => $issue['etape'],
            'resultat_le' => $issue['date'],
        ];
    }

    /**
     * @param array<string, mixed> $derniere contenu de derniere.json
     * @return array{resultat:string,etape:string,date:string}
     */
    public function dernierResultat(array $derniere): array
    {
        $trouve = ['resultat' => '', 'etape' => '', 'date' => ''];
        foreach (array_reverse($this->dernieresLignesJournal()) as $ligne) {
            $action = $ligne['action'] ?? '';
            $res = (string) ($ligne['resultat'] ?? '');
            if (!in_array($action, ['appliquer', 'revenir', 'reprendre'], true)) {
                continue;
            }
            $resultat = match ($res) {
                'reussie', 'reussi', 'termine' => self::RESULTAT_OK,
                'annule' => self::RESULTAT_ANNULEE,
                'echec' => self::RESULTAT_ECHEC,
                default => '',
            };
            if ($resultat === '') {
                continue; // « en_cours » ou autre : pas une issue
            }
            if ($resultat === self::RESULTAT_ECHEC && $action === 'appliquer') {
                $operation = $this->reglages->lireOperation();
                if (is_array($operation) && ($operation['en_cours'] ?? false) !== true && ($operation['etat'] ?? '') === 'annule') {
                    $resultat = self::RESULTAT_ANNULEE;
                }
            }
            $trouve = [
                'resultat' => $resultat,
                'etape' => self::nettoyer((string) ($ligne['etape'] ?? '')),
                'date' => self::nettoyer((string) ($ligne['date'] ?? '')),
            ];
            break;
        }
        // Un refus avant toute modification (catalogue, espace, signature) n'est journalisé que dans derniere.json.
        $refusee = ($derniere['resultat'] ?? '') === MiseAJour::RESULTAT_REFUSEE;
        $dateRefus = is_string($derniere['date'] ?? null) ? $derniere['date'] : '';
        if ($refusee && $dateRefus !== '' && ($trouve['date'] === '' || strtotime($dateRefus) > (int) strtotime($trouve['date']))) {
            $trouve = ['resultat' => self::RESULTAT_ECHEC, 'etape' => 'refus', 'date' => self::nettoyer($dateRefus)];
        }

        return $trouve;
    }

    /** @return list<array<string, mixed>> */
    private function dernieresLignesJournal(): array
    {
        $fichier = $this->reglages->cheminJournal();
        $taille = is_file($fichier) ? (int) filesize($fichier) : 0;
        if ($taille === 0) {
            return [];
        }
        $flux = @fopen($fichier, 'rb');
        if ($flux === false) {
            return [];
        }
        $debut = max(0, $taille - 131072);
        fseek($flux, $debut);
        $contenu = (string) stream_get_contents($flux);
        fclose($flux);
        $lignes = explode("\n", $contenu);
        if ($debut > 0) {
            array_shift($lignes); // première ligne probablement tronquée
        }
        $sortie = [];
        foreach ($lignes as $ligne) {
            $decode = $ligne === '' ? null : json_decode($ligne, true);
            if (is_array($decode)) {
                $sortie[] = $decode;
            }
        }

        return $sortie;
    }

    /** @return array<string, mixed> */
    private function lireJson(string $fichier): array
    {
        if (!is_file($fichier)) {
            return [];
        }
        $decode = json_decode((string) file_get_contents($fichier), true);

        return is_array($decode) ? $decode : [];
    }

    private static function nettoyer(string $valeur): string
    {
        $propre = preg_replace('/[\x00-\x1F\x7F]+/', '', trim($valeur));

        return mb_substr($propre ?? '', 0, 80);
    }
}
