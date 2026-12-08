<?php

declare(strict_types=1);

namespace Ged\Jonctions;

use PHPMailer\PHPMailer\PHPMailer;

/**
 * Transport SMTP : paramètres dans `.env` (`GED_SMTP_*`). Aucun démon : une connexion par courriel, ce qui
 * convient à un hébergement mutualisé.
 *
 * Le délai de connexion est BORNÉ (`GED_SMTP_DELAI`, 30 s par défaut) : un serveur muet ne peut plus
 * immobiliser une requête pendant les 300 s par défaut de PHPMailer. L'échec est nommé (hôte, délai) et
 * journalisé sans le mot de passe.
 */
final class TransportSmtp implements Transport
{
    use MessagePhpMailer;

    private readonly int $delai;

    public function __construct(
        private readonly string $hote,
        private readonly int $port,
        private readonly string $utilisateur,
        private readonly string $motDePasse,
        private readonly string $chiffrement,
        private readonly string $expediteur,
        private readonly string $expediteurNom,
        int $delai = 30,
    ) {
        // 1 s est un plancher de sûreté ; le plafond n'est pas imposé (une instance peut choisir plus),
        // mais la valeur par défaut et la configuration recommandée restent 30 s.
        $this->delai = max(1, $delai);
    }

    /** Délai maximal d'une connexion et d'un dialogue SMTP, en secondes. */
    public function delai(): int
    {
        return $this->delai;
    }

    public function envoyer(string $destinataire, string $objet, string $texte, array $pieces = [], array $entetes = [], ?string $html = null): void
    {
        $mail = $this->preparer($destinataire, $objet, $texte, $pieces, $entetes, $html);
        try {
            $mail->send();
        } catch (\Throwable $e) {
            $cause = self::assainir($e->getMessage(), $this->motDePasse);
            $erreur = 'courriel non remis par le serveur SMTP ' . $this->hote . ':' . $this->port
                . ' (délai ' . $this->delai . ' s) : ' . $cause;
            error_log('[GEDv2 smtp] ' . $erreur);
            throw new \RuntimeException($erreur, 0, $e);
        }
    }

    /**
     * Message MIME prêt à partir : en-têtes et corps du trait, puis réglages SMTP. Aucun dialogue réseau
     * n'a lieu ici, ce qui rend la remise vérifiable sans serveur SMTP (`$mail->send()` seul ouvre la
     * connexion) et laisse `envoyer()` nommer l'échec d'une seule façon.
     *
     * @param list<array{nom:string, type:string, contenu:string}> $pieces
     * @param array<string, string> $entetes
     */
    private function preparer(string $destinataire, string $objet, string $texte, array $pieces, array $entetes, ?string $html): PHPMailer
    {
        if (trim($this->hote) === '') {
            throw new \RuntimeException('serveur SMTP non configuré (GED_SMTP_HOTE)');
        }
        $mail = $this->message($destinataire, $objet, $texte, $pieces, $entetes, $html);
        $mail->isSMTP();
        $mail->Host = $this->hote;
        $mail->Port = $this->port;
        $mail->Timeout = $this->delai;
        $mail->SMTPAuth = $this->utilisateur !== '';
        $mail->Username = $this->utilisateur;
        $mail->Password = $this->motDePasse;
        $chiffrement = strtolower(trim($this->chiffrement));
        if (in_array($chiffrement, ['tls', 'ssl'], true)) {
            $mail->SMTPSecure = $chiffrement === 'ssl'
                ? PHPMailer::ENCRYPTION_SMTPS
                : PHPMailer::ENCRYPTION_STARTTLS;
        }

        return $mail;
    }

    /**
     * Message d'échec publiable : le secret est masqué et le texte tient sur une ligne (journal lisible,
     * aucune injection de retour à la ligne). Partagé avec les tests, sans réseau.
     */
    public static function assainir(string $message, string $secret = ''): string
    {
        if ($secret !== '') {
            $message = str_replace($secret, '***', $message);
        }
        $message = preg_replace('/\s+/u', ' ', $message) ?? $message;
        $message = trim($message);

        return mb_substr($message === '' ? 'cause inconnue' : $message, 0, 500);
    }
}
