<?php

declare(strict_types=1);

namespace Ged\Ingestion;

use Ged\Classement\Nuage\FabriqueNuage;
use Ged\Config;
use Ged\Ingestion\Ocr\Cmd4;
use Ged\Ingestion\Ocr\Disponibilite;
use Ged\Ingestion\Ocr\Tesseract;
use Ged\Ingestion\Ocr\VisionCompatibleOpenAi;
use PDO;
use Throwable;

/**
 * État des niveaux de lecture pour l'utilisateur : configuré, disponible, dernier appel, file en
 * attente. Aucune commande technique n'est affichée ; un écran ne lance AUCUNE sonde réseau — il
 * lit le dernier état connu (cache de 60 s du moteur) et la file réelle.
 */
final class EtatNiveaux
{
    public function __construct(private readonly Config $config, private readonly PDO $pdo)
    {
    }

    /**
     * @return list<array{niveau:string, libelle:string, configure:bool, disponible:bool, etat:string,
     *   dernier_appel:?string, dernier_appel_lisible:string, file:int, message:string}>
     */
    public function tous(): array
    {
        return [$this->niveau0(), $this->niveau1(), $this->niveau2(), $this->decoupe()];
    }

    /** @return array<string, mixed> */
    private function niveau0(): array
    {
        $tesseract = (new Tesseract($this->config))->disponible();
        $dernier = Executant::depuisConfig($this->config)->dernierPassage();
        $message = $tesseract
            ? 'Texte du PDF, règles et habitudes ; Tesseract complète les scans.'
            : 'Texte du PDF, règles et habitudes ; Tesseract n’est pas installé, les scans restent sans texte.';

        return $this->ligne('niveau_0', 'Lecture de base', true, true, $dernier !== null ? $dernier['quand']->format(DATE_ATOM) : null,
            Executant::enAttente($this->pdo), $message);
    }

    /** @return array<string, mixed> */
    private function niveau1(): array
    {
        $vision = new VisionCompatibleOpenAi($this->config);
        $configure = $vision->configure();
        $connu = $configure ? Disponibilite::connu($vision->cleDisponibilite()) : null;
        $dernier = MarqueurNiveaux::depuisConfig($this->config)->dernier('vision');
        $message = match (true) {
            !$configure => 'Aucun moteur local configuré : la lecture de base suffit.',
            $connu === true => 'Prêt : il améliore les scans page par page, sans bloquer l’ingestion.',
            $connu === false => 'Configuré mais sans réponse pour l’instant : la lecture de base continue.',
            default => 'Configuré : la disponibilité sera vérifiée au prochain traitement.',
        };

        return $this->ligne('niveau_1', 'Moteur local', $configure, $connu === true,
            is_array($dernier) ? (string) ($dernier['dernier_appel'] ?? '') : null,
            $this->compter("SELECT COUNT(*) FROM ingestion_ocr_amelioration WHERE etat = 'attente'"), $message);
    }

    /** @return array<string, mixed> */
    private function niveau2(): array
    {
        $client = FabriqueNuage::client($this->config);
        $configure = $client !== null;
        $dernier = MarqueurNiveaux::depuisConfig($this->config)->dernier('nuage');
        $budget = max(0, (int) $this->config->get('IA_NUAGE_BUDGET_JOUR', '0'));
        $message = match (true) {
            !$configure => 'Coupé : aucun document ne part sur Internet.',
            $budget === 0 => 'Activé sans budget : aucun envoi ne sera fait.',
            default => 'Sur demande, ' . $budget . ' appel(s) par jour au maximum ; le résultat reste une proposition.',
        };

        return $this->ligne('niveau_2', 'Expertise sur demande', $configure,
            $client !== null && $client->disponible(),
            is_array($dernier) ? (string) ($dernier['dernier_appel'] ?? '') : null,
            $this->compter("SELECT COUNT(*) FROM classement_expertise WHERE etat = 'attente'"), $message);
    }

    /** @return array<string, mixed> */
    private function decoupe(): array
    {
        $cmd4 = new Cmd4($this->config);
        $configure = $cmd4->configure();
        $connu = $configure ? Disponibilite::connu($cmd4->cleDisponibilite()) : null;
        $message = match (true) {
            !$configure => 'Facultatif et absent : la découpe interne suffit.',
            $connu === true => 'Présent : il découpe les liasses selon ses propres règles.',
            $connu === false => 'Configuré mais sans réponse : la découpe interne prend le relais.',
            default => 'Configuré : la disponibilité sera vérifiée au prochain traitement.',
        };

        return $this->ligne('decoupe_cmd4', 'Découpe avancée CMD v4', $configure, $connu === true, null, 0, $message);
    }

    /**
     * @return array{niveau:string, libelle:string, configure:bool, disponible:bool, etat:string,
     *   dernier_appel:?string, dernier_appel_lisible:string, file:int, message:string}
     */
    private function ligne(string $niveau, string $libelle, bool $configure, bool $disponible,
        ?string $dernierAppel, int $file, string $message): array
    {
        $etat = !$configure ? 'non configuré' : ($disponible ? 'prêt' : 'en attente');

        return [
            'niveau' => $niveau,
            'libelle' => $libelle,
            'configure' => $configure,
            'disponible' => $disponible,
            'etat' => $etat,
            'dernier_appel' => $dernierAppel,
            'dernier_appel_lisible' => self::lisible($dernierAppel),
            'file' => $file,
            'message' => $message,
        ];
    }

    private function compter(string $requete): int
    {
        try {
            return (int) $this->pdo->query($requete)->fetchColumn();
        } catch (Throwable $e) {
            // File pas encore installée : l'écran affiche 0, le prochain traitement nommera la cause.
            error_log('état des niveaux : comptage impossible — ' . $e->getMessage());

            return 0;
        }
    }

    private static function lisible(?string $iso): string
    {
        if ($iso === null || $iso === '') {
            return 'jamais';
        }
        try {
            $quand = new \DateTimeImmutable($iso);
        } catch (\Exception) {
            return 'jamais';
        }
        $minutes = max(0, intdiv(time() - $quand->getTimestamp(), 60));
        if ($minutes < 1) {
            return 'à l’instant';
        }
        if ($minutes < 60) {
            return 'il y a ' . $minutes . ' min';
        }
        $heures = intdiv($minutes, 60);

        return $heures < 24 ? 'il y a ' . $heures . ' h' : 'il y a ' . intdiv($heures, 24) . ' jour(s)';
    }
}
