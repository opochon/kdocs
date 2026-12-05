<?php

declare(strict_types=1);

namespace Ged\Jonctions;

use Ged\Config;

/**
 * Courriels du secteur Jonctions. Le transport est décidé par la configuration : SMTP (`GED_SMTP_*`) en
 * production, « fichier » (`var/mails`) en test — jamais d'envoi réel dans une suite de tests.
 *
 * Le courriel d'auto-configuration suit le contrat CMM v2 : objet « Relier votre GED à ClearMyMails »,
 * en-tête `X-GED-Appairage: v1`, texte humain et pièce `ged-appairage.json`
 * `{version, ged_url, ged_nom, compte, code, verification, expire_le}`.
 */
final class Mailer
{
    public const OBJET_APPAIRAGE = 'Relier votre GED à ClearMyMails';
    public const OBJET_VERIFICATION = 'Vérifiez votre adresse mail — GED';
    public const ENTETE_APPAIRAGE = 'X-GED-Appairage';

    /**
     * @param string|null $urlPublique adresse `APP_URL_PUBLIQUE` déjà validée, ou null quand elle est
     *                                 absente ou désigne un hôte non joignable (localhost, .local,
     *                                 .localhost) : un partage externe est alors refusé avant l'envoi.
     */
    public function __construct(
        private readonly Transport $transport,
        private readonly string $gedUrl,
        private readonly string $gedNom,
        private readonly ?string $urlPublique = null,
    ) {
    }

    public static function depuisConfig(Config $config): self
    {
        $nom = $config->get('GED_NOM', 'GEDv2');
        $choix = strtolower($config->get('GED_MAIL_TRANSPORT', $config->get('APP_ENV', 'dev') === 'test' ? 'fichier' : 'smtp'));
        $expediteur = $config->get('GED_MAIL_EXPEDITEUR', 'ged@exemple.ch');
        $expediteurNom = $config->get('GED_MAIL_EXPEDITEUR_NOM', $nom);
        $transport = $choix === 'fichier'
            ? new TransportFichier($config->chemin('GED_MAIL_DOSSIER', 'var/mails'), $expediteur, $expediteurNom)
            : new TransportSmtp(
                $config->get('GED_SMTP_HOTE'),
                (int) $config->get('GED_SMTP_PORT', '587'),
                $config->get('GED_SMTP_UTILISATEUR'),
                $config->get('GED_SMTP_MOT_DE_PASSE'),
                $config->get('GED_SMTP_CHIFFREMENT', 'tls'),
                $expediteur,
                $expediteurNom,
                (int) $config->get('GED_SMTP_DELAI', '30'),
            );

        return new self(
            $transport,
            rtrim($config->get('APP_URL', 'http://127.0.0.1:8870'), '/'),
            $nom,
            self::urlPubliqueDepuisConfig($config),
        );
    }

    /** Transport effectif (SMTP ou fichier) : la configuration du délai reste vérifiable sans réseau. */
    public function transport(): Transport
    {
        return $this->transport;
    }

    public function gedUrl(): string
    {
        return $this->gedUrl;
    }

    public function gedNom(): string
    {
        return $this->gedNom;
    }

    /** Adresse publique utilisable pour un lien de partage externe, ou null si absente/non joignable. */
    public function urlPublique(): ?string
    {
        return $this->urlPublique;
    }

    /** `APP_URL_PUBLIQUE`, validée ; aucune valeur de repli (un `APP_URL` local ne doit jamais servir). */
    public static function urlPubliqueDepuisConfig(Config $config): ?string
    {
        $url = trim($config->get('APP_URL_PUBLIQUE'));

        return self::urlPubliqueValide($url) ? rtrim($url, '/') : null;
    }

    /**
     * Une adresse de partage doit être joignable depuis l'extérieur : http(s), hôte public (un point,
     * jamais localhost, une boucle locale, `.local` ou `.localhost`).
     */
    public static function urlPubliqueValide(?string $url): bool
    {
        $url = trim((string) $url);
        if ($url === '') {
            return false;
        }
        $parties = parse_url($url);
        if (!is_array($parties)) {
            return false;
        }
        $schema = strtolower((string) ($parties['scheme'] ?? ''));
        $hote = strtolower(trim((string) ($parties['host'] ?? '')));
        if (!in_array($schema, ['http', 'https'], true) || $hote === '') {
            return false;
        }
        $hote = trim($hote, '[]');
        if (in_array($hote, ['localhost', '::1', '0.0.0.0'], true)
            || str_starts_with($hote, '127.')
            || str_ends_with($hote, '.local')
            || str_ends_with($hote, '.localhost')
            || !str_contains($hote, '.')) {
            return false;
        }

        return true;
    }

    /** Courriel d'auto-configuration lu par le plugin « Ged » de ClearMyMails. */
    public function envoyerAppairage(string $adresse, string $compte, string $code, string $verification, string $expireLeIso): void
    {
        $piece = json_encode([
            'version' => 1,
            'ged_url' => $this->gedUrl,
            'ged_nom' => $this->gedNom,
            'compte' => $compte,
            'code' => $code,
            'verification' => $verification,
            'expire_le' => $expireLeIso,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        $texte = "Bonjour,\n\n"
            . "Votre GED « {$this->gedNom} » ({$this->gedUrl}) a reçu une demande pour être reliée à ClearMyMails,\n"
            . "pour le compte {$compte}.\n\n"
            . "Code de vérification à comparer dans ClearMyMails : {$verification}\n"
            . "Cette demande expire le {$expireLeIso} (24 heures).\n\n"
            . "La pièce jointe ged-appairage.json n'est pas un programme : elle ne sert qu'à configurer le plugin\n"
            . "« Ged » déjà installé dans ClearMyMails. Le plugin vous demandera de confirmer que le code de\n"
            . "vérification affiché par la GED est identique à celui-ci. Si vous n'êtes pas à l'origine de cette\n"
            . "demande, ignorez ce message : sans votre validation, aucune liaison n'est créée et la GED ne lit\n"
            . "jamais votre boîte mail.\n";

        $this->transport->envoyer($adresse, self::OBJET_APPAIRAGE, $texte,
            [['nom' => 'ged-appairage.json', 'type' => 'application/json', 'contenu' => (string) $piece]],
            [self::ENTETE_APPAIRAGE => 'v1']);
    }

    /** Courriel de vérification d'une adresse de profil : il ne porte qu'un lien à usage unique. */
    public function envoyerVerification(string $adresse, string $lien, string $expireLeIso): void
    {
        $texte = "Bonjour,\n\n"
            . "Pour vérifier cette adresse dans votre GED « {$this->gedNom} », ouvrez ce lien :\n\n"
            . "{$lien}\n\n"
            . "Ce lien est à usage unique et expire le {$expireLeIso}. Si vous n'êtes pas à l'origine de cette\n"
            . "demande, ignorez ce message.\n";

        $this->transport->envoyer($adresse, self::OBJET_VERIFICATION, $texte);
    }

    /**
     * Courriel portant des documents (action `email_document` / `email_documents` de l'API). Le transport
     * est celui de la GED : « fichier » en test (jamais d'envoi réel), SMTP en production.
     *
     * @param list<array{nom:string, type:string, contenu:string}> $pieces
     */
    public function envoyerAvecPieces(string $adresse, string $objet, string $texte, array $pieces = []): void
    {
        $this->transport->envoyer(trim($adresse), $objet, $texte, $pieces);
    }

    /**
     * Courriel de partage d'un document : objet « <Nom> vous partage « <titre> » », texte ET HTML,
     * lien (public pour un destinataire externe, fiche pour un compte), expiration et message de
     * l'expéditeur. L'expéditeur technique reste celui du transport (`GED_MAIL_EXPEDITEUR`).
     */
    public function envoyerPartage(
        string $adresse,
        string $auteur,
        string $titre,
        string $lien,
        string $droit,
        string $expireLe,
        string $message = '',
    ): void {
        $date = \DateTimeImmutable::createFromFormat('Y-m-d', substr($expireLe, 0, 10));
        $echeance = $date instanceof \DateTimeImmutable ? $date->format('d.m.Y') : $expireLe;
        $objet = $auteur . ' vous partage « ' . $titre . ' »';

        $texte = "Bonjour,\n\n"
            . "{$auteur} vous partage le document « {$titre} » dans la GED « {$this->gedNom} ».\n\n"
            . "Droit : {$droit}\n"
            . "Expiration : {$echeance}\n";
        if (trim($message) !== '') {
            $texte .= "\nMessage de l’expéditeur :\n{$message}\n";
        }
        $texte .= "\nLien de partage : {$lien}\n\n"
            . "Ce lien expire le {$echeance} et peut être révoqué à tout moment par l’expéditeur.\n"
            . "Aucun mot de passe ne vous sera demandé. Si vous n’attendiez pas ce partage, ignorez ce message.\n";

        $html = '<p>Bonjour,</p>'
            . '<p><strong>' . self::echapper($auteur) . '</strong> vous partage le document « '
            . self::echapper($titre) . ' » dans la GED « ' . self::echapper($this->gedNom) . ' ».</p>'
            . '<p>Droit : ' . self::echapper($droit) . '<br>Expiration : ' . self::echapper($echeance) . '</p>'
            . (trim($message) === '' ? ''
                : '<p>Message de l’expéditeur :<br>' . nl2br(self::echapper($message), false) . '</p>')
            . '<p><a href="' . self::echapper($lien) . '">Lien de partage</a></p>'
            . '<p>Ce lien expire le ' . self::echapper($echeance)
            . ' et peut être révoqué à tout moment par l’expéditeur.<br>'
            . 'Aucun mot de passe ne vous sera demandé. Si vous n’attendiez pas ce partage, ignorez ce message.</p>';

        $this->transport->envoyer(trim($adresse), $objet, $texte, [], [], $html);
    }

    private static function echapper(string $valeur): string
    {
        return htmlspecialchars($valeur, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
