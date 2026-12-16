<?php

declare(strict_types=1);

namespace Ged\Ingestion\Ocr;

use Ged\Config;
use Ged\Ingestion\TexteOcr;

/**
 * Moteur de vision compatible OpenAI (niveau 1) : llama-server local avec LightOnOCR, ou tout
 * service qui expose `/v1/chat/completions`. Une page par appel, image PNG en base64, délai borné
 * (120 s par défaut). La disponibilité se sonde par `/health` puis `/v1/models`, avec un cache de 60 s.
 *
 * La transcription est un texte fidèle, pas un raisonnement : `OCR_VISION_RAISONNEMENT` vaut `off`
 * par défaut (`chat_template_kwargs.enable_thinking=false`). Sans cela, un modèle comme LightOnOCR
 * sur llama-server écrit sa transcription dans `reasoning_content` et laisse `content` vide.
 * `OCR_VISION_MAX_TOKENS` borne la page (2048 par défaut). Si `content` reste vide, le texte est
 * relu dans `reasoning_content` plutôt que de perdre la page.
 */
final class VisionCompatibleOpenAi implements MoteurOcr
{
    public const DELAI_DEFAUT = 120;
    public const MAX_TOKENS_DEFAUT = 2048;
    public const RAISONNEMENT_DEFAUT = 'off';

    private readonly Transport $transport;

    public function __construct(
        private readonly Config $config,
        ?Transport $transport = null,
        private readonly ?string $dossierRendu = null,
    ) {
        $this->transport = $transport ?? new CurlTransport();
    }

    public function nom(): string
    {
        return 'moteur local';
    }

    public function configure(): bool
    {
        return $this->url() !== '' && $this->modele() !== '';
    }

    public function disponible(): bool
    {
        if (!$this->configure()) {
            return false;
        }

        return Disponibilite::verifier($this->cleDisponibilite(), fn (): bool => $this->sonder());
    }

    public function lireFichier(string $fichier): ?array
    {
        $pages = $this->pages($fichier);
        if ($pages === null) {
            return null;
        }
        $textes = [];
        for ($page = 1; $page <= $pages; $page++) {
            $texte = $this->lirePage($fichier, $page);
            if ($texte !== null) {
                $textes[] = $texte;
            }
        }

        return $textes === [] ? null : $textes;
    }

    public function lirePage(string $fichier, int $page): ?string
    {
        return $this->lirePageBornee($fichier, $page, $this->delai());
    }

    /** Variante bornée par le budget du tour : l'appelant ne dépasse jamais son enveloppe. */
    public function lirePageBornee(string $fichier, int $page, int $delaiS): ?string
    {
        if (!$this->disponible()) {
            return null;
        }
        $dossier = $this->dossierRendu ?? sys_get_temp_dir() . '/gedv2-vision-' . bin2hex(random_bytes(4));
        $image = RenduPage::png($fichier, $page, $dossier);
        if ($image === null) {
            return null;
        }
        $type = strtolower(pathinfo($image, PATHINFO_EXTENSION));
        $mime = in_array($type, ['jpg', 'jpeg'], true) ? 'image/jpeg' : 'image/png';
        $donnees = @file_get_contents($image);
        if (!is_string($donnees) || $donnees === '') {
            return null;
        }
        $requete = [
            'model' => $this->modele(),
            'max_tokens' => $this->maxTokens(),
            'temperature' => 0,
            'messages' => [[
                'role' => 'user',
                'content' => [
                    ['type' => 'text', 'text' => 'Transcris fidèlement tout le texte de cette page, '
                        . 'sans commentaire. Conserve les montants, dates et lignes de tableau.'],
                    ['type' => 'image_url', 'image_url' => [
                        'url' => 'data:' . $mime . ';base64,' . base64_encode($donnees),
                    ]],
                ],
            ]],
        ];
        $raisonnement = $this->raisonnement();
        if ($raisonnement !== 'auto') {
            $requete['chat_template_kwargs'] = ['enable_thinking' => $raisonnement === 'on'];
        }
        $corps = (string) json_encode($requete, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $entetes = ['Accept: application/json', 'Content-Type: application/json'];
        if ($this->cle() !== '') {
            $entetes[] = 'Authorization: Bearer ' . $this->cle();
        }
        $reponse = $this->transport->appeler('POST', $this->urlChat(), $entetes, $corps, max(1, $delaiS));
        if ($reponse['expire'] || $reponse['code'] < 200 || $reponse['code'] >= 300) {
            return null;
        }
        $json = json_decode($reponse['corps'], true);
        $message = is_array($json) ? ($json['choices'][0]['message'] ?? null) : null;
        $contenu = self::texteMessage($message);
        if ($contenu === null) {
            return null;
        }

        return TexteOcr::postTraiter($contenu) ?? '';
    }

    public function pages(string $fichier): ?int
    {
        return RenduPage::pages($fichier);
    }

    /** Clé de cache partagée avec l’écran d’état : un GET ne lance aucune sonde. */
    public function cleDisponibilite(): string
    {
        return 'vision:' . $this->url();
    }

    private function sonder(): bool
    {
        $base = (string) preg_replace('#/v1/?$#', '', $this->url());
        foreach ([rtrim($base, '/') . '/health', rtrim($this->url(), '/') . '/models'] as $sonde) {
            $r = $this->transport->appeler('GET', $sonde, ['Accept: application/json'], '', 5);
            if ($r['code'] >= 200 && $r['code'] < 300) {
                return true;
            }
        }

        return false;
    }

    private function url(): string
    {
        return trim($this->config->get('OCR_VISION_URL'));
    }

    private function urlChat(): string
    {
        $url = rtrim($this->url(), '/');

        return str_ends_with($url, '/chat/completions') ? $url : $url . '/chat/completions';
    }

    /** Nom du modèle configuré (vide s'il ne l'est pas) : tracé dans le `.meta.json` de l'ingestion. */
    public function modele(): string
    {
        return trim($this->config->get('OCR_VISION_MODELE'));
    }

    private function cle(): string
    {
        return trim($this->config->get('OCR_VISION_CLE'));
    }

    private function delai(): int
    {
        return max(5, (int) $this->config->get('OCR_VISION_DELAI_S', (string) self::DELAI_DEFAUT));
    }

    private function maxTokens(): int
    {
        $valeur = (int) $this->config->get('OCR_VISION_MAX_TOKENS', (string) self::MAX_TOKENS_DEFAUT);

        return $valeur >= 64 ? $valeur : self::MAX_TOKENS_DEFAUT;
    }

    private function raisonnement(): string
    {
        $valeur = strtolower(trim($this->config->get('OCR_VISION_RAISONNEMENT', self::RAISONNEMENT_DEFAUT)));

        return in_array($valeur, ['auto', 'on', 'off'], true) ? $valeur : self::RAISONNEMENT_DEFAUT;
    }

    /** Texte de la réponse : `content`, puis repli sur `reasoning_content` s'il est vide. */
    private static function texteMessage(mixed $message): ?string
    {
        if (!is_array($message)) {
            return null;
        }
        $contenu = $message['content'] ?? null;
        if (is_string($contenu) && trim($contenu) !== '') {
            return $contenu;
        }
        $raisonnement = $message['reasoning_content'] ?? null;
        if (is_string($raisonnement) && trim($raisonnement) !== '') {
            return $raisonnement;
        }

        return null;
    }
}
