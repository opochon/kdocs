<?php

declare(strict_types=1);

/**
 * Outil en ligne de commande : crée une clé d'accès pour un client.
 *
 *   php nouvelle-cle.php <libellé>
 *
 * Imprime la clé (à transmettre UNE fois au client, fichier 0600 /etc/kged/catalogue.cle) et la
 * ligne à ajouter dans `cles` de la configuration serveur (hachage seulement). La clé n'est
 * stockée nulle part côté serveur.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$libelle = trim((string) ($argv[1] ?? ''));
if (preg_match('/^[A-Za-z0-9._-]{1,40}$/', $libelle) !== 1) {
    fwrite(STDERR, "Usage : php nouvelle-cle.php <libellé>   (lettres, chiffres, . _ - ; 40 caractères au plus)\n");
    exit(2);
}

$cle = 'kged_' . bin2hex(random_bytes(24));
$hachage = password_hash($cle, PASSWORD_DEFAULT);

echo "Libellé : $libelle\n";
echo "Clé (à remettre au client, non récupérable ensuite) :\n$cle\n\n";
echo "Ligne à ajouter dans « cles » de la configuration serveur :\n";
echo "    " . var_export($libelle, true) . ' => ' . var_export($hachage, true) . ",\n";
